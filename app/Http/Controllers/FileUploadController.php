<?php

namespace App\Http\Controllers;

use App\Jobs\ExtractFileText;
use App\Jobs\GenerateThumbnail;
use App\Jobs\TranscodeVideoQualities;
use App\Models\ActivityLog;
use App\Models\File;
use App\Models\FileUploadSession;
use App\Models\Folder;
use App\Services\ExtensionFilter;
use App\Services\NotificationDispatcher;
use App\Services\StorageQuotaService;
use App\Services\UniqueNamer;
use App\Services\ZipExtractor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FileUploadController extends Controller
{
    public function __construct(private readonly StorageQuotaService $quota) {}

    /**
     * Start a new (possibly chunked) upload. Returns an identifier the
     * client will attach every subsequent chunk request to.
     */
    public function init(Request $request, ExtensionFilter $extensionFilter): JsonResponse
    {
        if (! $request->user()->canPerform('upload')) {
            throw new AuthorizationException(__('You do not have permission to upload files.'));
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:1'],
            'folder_id' => ['nullable', 'integer', 'exists:folders,id'],
        ]);

        $user = $request->user();
        $extension = strtolower(pathinfo($data['name'], PATHINFO_EXTENSION));

        if (in_array($extension, config('filenest.forbidden_extensions'), true) || ! $extensionFilter->isAllowed($extension)) {
            throw ValidationException::withMessages(['name' => __('This file type is not allowed.')]);
        }

        $maxUploadBytes = config('filenest.max_upload_mb') * 1024 * 1024;
        if ($data['size'] > $maxUploadBytes) {
            throw ValidationException::withMessages(['size' => __('The file is larger than allowed.')]);
        }

        if ($data['folder_id'] ?? null) {
            Folder::findAccessible($user, $data['folder_id']);
        }

        $this->quota->assertHasSpace($user, $data['size']);

        // Resuming: a client that reloaded the page (or retried after a
        // dropped connection) re-selects the same file and calls init()
        // again from scratch. Rather than starting over, hand back the
        // still-uploading session for the identical (name, size, folder)
        // combination so the client can skip whatever chunks already made
        // it to the server instead of re-transferring the whole file.
        $existing = FileUploadSession::where('user_id', $user->id)
            ->where('folder_id', $data['folder_id'] ?? null)
            ->where('original_name', $data['name'])
            ->where('total_size', $data['size'])
            ->where('status', 'uploading')
            ->first();

        if ($existing) {
            return response()->json([
                'identifier' => $existing->identifier,
                'chunk_size' => $existing->chunk_size,
                'total_chunks' => $existing->total_chunks,
                'received_chunks' => $existing->received_chunks ?? [],
                'resumed' => true,
            ]);
        }

        $chunkSize = config('filenest.chunk_size_mb') * 1024 * 1024;
        $totalChunks = (int) ceil($data['size'] / $chunkSize);

        $session = FileUploadSession::create([
            'user_id' => $user->id,
            'folder_id' => $data['folder_id'] ?? null,
            'identifier' => (string) Str::uuid(),
            'original_name' => $data['name'],
            'total_size' => $data['size'],
            'total_chunks' => max(1, $totalChunks),
            'chunk_size' => $chunkSize,
            'received_chunks' => [],
        ]);

        return response()->json([
            'identifier' => $session->identifier,
            'chunk_size' => $chunkSize,
            'total_chunks' => $session->total_chunks,
            'received_chunks' => [],
            'resumed' => false,
        ]);
    }

    public function chunk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'uuid'],
            'index' => ['required', 'integer', 'min:0'],
            'chunk' => ['required', 'file'],
        ]);

        $session = FileUploadSession::where('user_id', $request->user()->id)
            ->where('identifier', $data['identifier'])
            ->where('status', 'uploading')
            ->firstOrFail();

        $chunkDir = storage_path('app/filemanager/'.$session->chunkDir());
        if (! is_dir($chunkDir)) {
            mkdir($chunkDir, 0755, true);
        }

        $request->file('chunk')->move($chunkDir, (string) $data['index']);

        $received = $session->received_chunks ?? [];
        if (! in_array($data['index'], $received, true)) {
            $received[] = $data['index'];
        }
        $session->update(['received_chunks' => $received]);

        return response()->json([
            'received' => count($received),
            'total_chunks' => $session->total_chunks,
        ]);
    }

    public function finalize(Request $request, NotificationDispatcher $notifier, ZipExtractor $extractor): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'uuid'],
            // A .zip the user chose to unpack on upload ("رفع واستخراج").
            'extract' => ['sometimes', 'boolean'],
        ]);

        $session = FileUploadSession::where('user_id', $request->user()->id)
            ->where('identifier', $data['identifier'])
            ->where('status', 'uploading')
            ->firstOrFail();

        if (! $session->isComplete()) {
            throw ValidationException::withMessages(['identifier' => __('Not all parts of the file have arrived yet.')]);
        }

        $user = $request->user();
        $disk = Storage::disk(config('filenest.disk'));
        $chunkDir = storage_path('app/filemanager/'.$session->chunkDir());

        $extension = pathinfo($session->original_name, PATHINFO_EXTENSION);
        $storedName = Str::uuid().($extension ? ".{$extension}" : '');
        $relativePath = "{$user->id}/{$storedName}";
        $disk->makeDirectory((string) $user->id);
        $destination = $disk->path($relativePath);

        $out = fopen($destination, 'wb');
        for ($i = 0; $i < $session->total_chunks; $i++) {
            $chunkPath = "{$chunkDir}/{$i}";
            if (! is_file($chunkPath)) {
                fclose($out);
                @unlink($destination);
                throw ValidationException::withMessages(['identifier' => __('A part of the file is missing; please upload it again.')]);
            }
            fwrite($out, file_get_contents($chunkPath));
        }
        fclose($out);

        $actualSize = filesize($destination);

        // Unpack straight from the joined upload: on success the archive
        // itself is not kept (and never counts against the quota). If it
        // cannot be unpacked, it is saved as an ordinary file instead and
        // the reason is returned, so nothing the user sent is lost.
        $extractError = null;
        if (($data['extract'] ?? false) && ZipExtractor::isZip($session->original_name)) {
            try {
                $result = $extractor->extract($destination, $session->original_name, $user, $session->folder_id);
                @unlink($destination);
                $this->cleanupSession($session);

                ActivityLog::record('file.extracted', __('Uploaded and extracted zip file ":original_name"', ['original_name' => $session->original_name]), $result['folder']);
                $notifier->uploadOccurred($user, $result['folder']->name);

                return response()->json(['file' => null, 'extracted' => $this->summary($result)]);
            } catch (ValidationException $e) {
                $extractError = collect($e->errors())->flatten()->first();
            }
        }

        try {
            $this->quota->assertHasSpace($user, $actualSize);
        } catch (ValidationException $e) {
            @unlink($destination);
            $this->cleanupSession($session);
            throw $e;
        }

        $file = File::create([
            'user_id' => $user->id,
            'folder_id' => $session->folder_id,
            'name' => UniqueNamer::forFile($user->id, $session->folder_id, $session->original_name),
            'disk' => config('filenest.disk'),
            'path' => $relativePath,
            'extension' => $extension ?: null,
            'mime_type' => mime_content_type($destination) ?: 'application/octet-stream',
            'size' => $actualSize,
        ]);

        $this->quota->increment($user, $actualSize);

        $this->cleanupSession($session);

        ActivityLog::record('file.uploaded', __('Uploaded file ":name"', ['name' => $file->name]), $file);
        $notifier->uploadOccurred($user, $file->name);
        ExtractFileText::dispatch($file->id);
        GenerateThumbnail::dispatch($file->id);
        if ($file->isVideo()) {
            TranscodeVideoQualities::dispatch($file->id);
        }

        return response()->json(['file' => $file, 'extract_error' => $extractError]);
    }

    /**
     * @param  array{folder: Folder, files: int, folders: int, skipped: array<int, string>}  $result
     * @return array<string, mixed>
     */
    public static function summary(array $result): array
    {
        return [
            'folder' => ['id' => $result['folder']->id, 'name' => $result['folder']->name],
            'files' => $result['files'],
            'folders' => $result['folders'],
            'skipped' => array_slice($result['skipped'], 0, 20),
            'skipped_count' => count($result['skipped']),
        ];
    }

    public function cancel(Request $request): JsonResponse
    {
        $data = $request->validate(['identifier' => ['required', 'uuid']]);

        $session = FileUploadSession::where('user_id', $request->user()->id)
            ->where('identifier', $data['identifier'])
            ->first();

        if ($session) {
            $this->cleanupSession($session);
        }

        return response()->json(['status' => 'ok']);
    }

    private function cleanupSession(FileUploadSession $session): void
    {
        $dir = storage_path('app/filemanager/'.$session->chunkDir());
        if (is_dir($dir)) {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
        $session->delete();
    }
}
