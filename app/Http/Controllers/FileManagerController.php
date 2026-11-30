<?php

namespace App\Http\Controllers;

use App\Models\File;
use App\Models\Folder;
use App\Models\Setting;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class FileManagerController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        if (! $user->canPerform('view')) {
            throw new AuthorizationException(__('You do not have permission to view files.'));
        }

        $folderId = $request->integer('folder') ?: null;
        $globalSearchEnabled = (bool) Setting::get('global_search', true);
        $search = $globalSearchEnabled ? trim((string) $request->string('q')) : '';
        $sort = $request->string('sort', 'name')->toString();
        $direction = $request->string('direction', 'asc')->toString() === 'desc' ? 'desc' : 'asc';

        $currentFolder = $folderId ? Folder::findAccessible($user, $folderId) : null;
        $assignedIds = $user->assignedFolderIds();

        // Inside a folder everything in it is listed, whoever added it (assigned users and the
        // owner work in the same folder). At the top: the user's own folders + the folders an
        // admin assigned to them.
        $foldersQuery = Folder::query()
            ->whereNull('deleted_at')
            ->when($search === '' && $currentFolder, fn ($q) => $q->where('parent_id', $currentFolder->id))
            ->when($search === '' && ! $currentFolder, fn ($q) => $q->where(fn ($w) => $w
                ->where(fn ($own) => $own->where('user_id', $user->id)->whereNull('parent_id'))
                ->orWhereIn('id', $assignedIds)))
            ->when($search !== '', fn ($q) => $q->where('user_id', $user->id)->where('name', 'like', "%{$search}%"));

        $filesQuery = File::query()
            ->with(['qualities', 'archiveRule:id,name,color'])
            ->whereNull('deleted_at')
            ->when($search === '' && $currentFolder, fn ($q) => $q->where('folder_id', $currentFolder->id))
            ->when($search === '' && ! $currentFolder, fn ($q) => $q->where('user_id', $user->id)->whereNull('folder_id'))
            ->when($search !== '', fn ($q) => $this->applySearch($q->where('user_id', $user->id), $search));

        $sortColumn = in_array($sort, ['name', 'size', 'created_at'], true) ? $sort : 'name';

        $folders = $foldersQuery->orderBy($sortColumn === 'size' ? 'name' : $sortColumn, $direction)->get();
        $files = $filesQuery->orderBy($sortColumn, $direction)->get();

        if ($search !== '') {
            $files->each(function (File $file) use ($search) {
                if (! str_contains(mb_strtolower($file->name), mb_strtolower($search)) && $file->content_text) {
                    $file->content_snippet = $this->buildSnippet($file->content_text, $search);
                }
            });
        }

        return Inertia::render('FileManager/Index', [
            'currentFolder' => $currentFolder,
            'breadcrumbs' => $currentFolder?->breadcrumbsFor($user) ?? [],
            // Only folders the user may open lend their look (an assigned folder's parent stays private).
            'folderLook' => $currentFolder?->effectiveLook($currentFolder->breadcrumbsFor($user)),
            'archiveRules' => \App\Models\ArchiveRule::where('enabled', true)->orderByDesc('priority')->orderBy('name')->get(['id', 'name', 'color']),
            'assignedFolderIds' => $assignedIds,
            'thesisPresets' => app(\App\Services\Theses\ThesisCatalog::class)->presets(),
            'folders' => $folders,
            'files' => $files,
            'filters' => [
                'q' => $search,
                'sort' => $sortColumn,
                'direction' => $direction,
            ],
        ]);
    }

    private function applySearch(Builder $query, string $search): Builder
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            return $query->where(function (Builder $q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhereFullText(['name', 'content_text'], $search);
            });
        }

        return $query->where(function (Builder $q) use ($search) {
            $q->where('name', 'like', "%{$search}%")
                ->orWhere('content_text', 'like', "%{$search}%");
        });
    }

    /**
     * A short excerpt around the first match, similar to a library
     * catalog's "found inside this document" preview.
     */
    private function buildSnippet(string $content, string $search, int $radius = 80): ?string
    {
        $position = mb_stripos($content, $search);

        if ($position === false) {
            return mb_substr($content, 0, $radius * 2).'…';
        }

        $start = max(0, $position - $radius);
        $length = mb_strlen($search) + ($radius * 2);
        $excerpt = mb_substr($content, $start, $length);

        return ($start > 0 ? '…' : '').trim($excerpt).'…';
    }
}
