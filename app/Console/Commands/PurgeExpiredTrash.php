<?php

namespace App\Console\Commands;

use App\Models\File;
use App\Models\Folder;
use App\Models\User;
use App\Services\StorageQuotaService;
use Illuminate\Console\Command;

class PurgeExpiredTrash extends Command
{
    protected $signature = 'filenest:purge-trash';

    protected $description = 'Permanently delete files and folders that stayed in the trash longer than allowed';

    public function handle(StorageQuotaService $quota): int
    {
        $days = (int) config('filenest.trash_retention_days');
        $cutoff = now()->subDays($days);

        $files = File::onlyTrashed()->where('deleted_at', '<', $cutoff)->get();
        foreach ($files as $file) {
            $user = User::find($file->user_id);
            $file->disk()->delete($file->path);
            if ($user) {
                $quota->decrement($user, $file->size);
            }
            $file->forceDelete();
        }

        $folders = Folder::onlyTrashed()->where('deleted_at', '<', $cutoff)->get();
        foreach ($folders as $folder) {
            $folder->forceDelete();
        }

        $this->info("Permanently deleted {$files->count()} files and {$folders->count()} folders.");

        return self::SUCCESS;
    }
}
