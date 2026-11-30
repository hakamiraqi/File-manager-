<?php

namespace App\Console\Commands;

use App\Models\FileUploadSession;
use Illuminate\Console\Command;

class PurgeStaleUploads extends Command
{
    protected $signature = 'filenest:purge-stale-uploads';

    protected $description = 'Clean up abandoned chunked-upload sessions and their temporary parts';

    public function handle(): int
    {
        $sessions = FileUploadSession::where('created_at', '<', now()->subDay())->get();

        foreach ($sessions as $session) {
            $dir = storage_path('app/filemanager/'.$session->chunkDir());
            if (is_dir($dir)) {
                array_map('unlink', glob("{$dir}/*") ?: []);
                @rmdir($dir);
            }
            $session->delete();
        }

        $this->info("Cleaned up {$sessions->count()} abandoned upload sessions.");

        return self::SUCCESS;
    }
}
