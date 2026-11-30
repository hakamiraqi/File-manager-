<?php

namespace App\Services;

use App\Mail\EventNotificationMail;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * Sends the admin-facing event e-mails governed by the "notify_*" settings
 * (notify_upload, notify_download, notify_login, notify_newfolder,
 * notify_registration), mirroring VFM's per-event notification toggles.
 * Every admin with an active account receives these; there is no per-user
 * subscription concept, matching the original product.
 */
class NotificationDispatcher
{
    public function uploadOccurred(User $owner, string $fileName): void
    {
        $this->maybeNotify('notify_upload', __(':name uploaded the file ":fileName"', ['name' => $owner->name, 'fileName' => $fileName]), __('File upload notice'));
    }

    public function downloadOccurred(User $owner, string $fileName): void
    {
        $this->maybeNotify('notify_download', __('The file ":fileName" of :name was downloaded', ['fileName' => $fileName, 'name' => $owner->name]), __('File download notice'));
    }

    public function newFolderOccurred(User $owner, string $folderName): void
    {
        $this->maybeNotify('notify_newfolder', __(':name created a new folder ":folderName"', ['name' => $owner->name, 'folderName' => $folderName]), __('New folder notice'));
    }

    public function loginOccurred(User $user): void
    {
        $this->maybeNotify('notify_login', __(':name (:email) signed in', ['name' => $user->name, 'email' => $user->email]), __('Sign-in notice'));
    }

    public function registrationOccurred(User $user): void
    {
        $this->maybeNotify('notify_registration', __('A new user joined: :name (:email)', ['name' => $user->name, 'email' => $user->email]), __('New user notice'));
    }

    private function maybeNotify(string $settingKey, string $message, string $subject): void
    {
        if (! Setting::get($settingKey, false)) {
            return;
        }

        $admins = User::where('role', 'admin')->where('is_active', true)->get(['id', 'email']);

        foreach ($admins as $admin) {
            Mail::to($admin->email)->queue(new EventNotificationMail($subject, $message));
        }
    }
}
