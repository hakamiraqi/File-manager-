<?php

namespace App\Console\Commands;

use App\Jobs\ExtractFileText;
use App\Models\File;
use App\Models\Folder;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;

/**
 * Wipes the public demo and fills it again with a demo admin and a small,
 * believable archive. Runs nightly from the scheduler when MASMARI_DEMO is on;
 * refuses to run anywhere else.
 */
class DemoReset extends Command
{
    protected $signature = 'masmari:demo-reset {--force : Run without asking}';

    protected $description = 'Erase all data and rebuild the public demo (only when MASMARI_DEMO=true)';

    public function handle(): int
    {
        if (! config('filenest.demo.enabled')) {
            $this->error('MASMARI_DEMO is not enabled; refusing to erase this installation.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm('Erase ALL data and rebuild the demo?')) {
            return self::FAILURE;
        }

        Artisan::call('migrate:fresh', ['--force' => true]);
        $disk = Storage::disk(config('filenest.disk'));
        foreach ($disk->directories() as $dir) {
            $disk->deleteDirectory($dir);
        }

        $locale = config('app.locale', 'en');
        DatabaseSeeder::seedSettings($locale);
        (new RolePermissionSeeder)->run();
        Setting::setMany([
            'site_name' => 'Masmari Demo',
            'registration_enabled' => '0',
            'guest_access_enabled' => '1',
        ]);

        $admin = User::create([
            'name' => 'Demo Admin',
            'email' => config('filenest.demo.email'),
            'password' => Hash::make(config('filenest.demo.password')),
            'role' => 'admin',
            'locale' => $locale,
            'is_master_admin' => true,
            'can_manage_appearance' => true,
            'can_manage_users' => true,
            'can_manage_translations' => true,
            'can_view_statistics' => true,
            'can_manage_settings' => true,
            'email_verified_at' => now(),
        ]);

        $this->seedArchive($admin);
        $this->info('Demo rebuilt.');

        return self::SUCCESS;
    }

    private function seedArchive(User $admin): void
    {
        $tree = [
            'Contracts' => [
                'Office lease agreement 2026.docx' => ['Office Lease Agreement', 'This lease agreement is made between Northwind Properties (the landlord) and the tenant for the office on the third floor. The term is twenty-four months starting on 1 January 2026. The monthly rent is payable on the first day of each month.'],
                'Cleaning services contract.docx' => ['Cleaning Services Contract', 'The contractor provides daily cleaning of the offices, meeting rooms and kitchen. Invoices are issued at the end of every month. Either party may end the contract with thirty days written notice.'],
            ],
            'Invoices' => [
                'Invoice 1042 - printer toner.docx' => ['Invoice No. 1042', 'Supplier: Contoso Office Supplies. Items: printer toner cartridges, quantity twelve. Total amount due: 480.00 USD. Payment terms: thirty days.'],
                'Invoice 1043 - network cables.docx' => ['Invoice No. 1043', 'Supplier: Fabrikam Networks. Items: Cat6 network cables and patch panel. Total amount due: 215.50 USD.'],
            ],
            'Incoming letters' => [
                'Letter from the Ministry - accreditation visit.docx' => ['Accreditation visit', 'We are pleased to inform you that the accreditation committee will visit your institution next month. Please prepare the quality assurance files and the list of academic staff.'],
            ],
            'Theses' => [],
            'Lectures' => [],
        ];

        foreach ($tree as $folderName => $files) {
            $folder = Folder::create(['user_id' => $admin->id, 'parent_id' => null, 'name' => $folderName, 'is_public' => true]);

            foreach ($files as $name => [$title, $body]) {
                $this->addDocx($admin, $folder, $name, $title, $body);
            }
        }
    }

    private function addDocx(User $admin, Folder $folder, string $name, string $title, string $body): void
    {
        $diskName = config('filenest.disk');
        $disk = Storage::disk($diskName);
        $relative = "{$admin->id}/".Str::uuid().'.docx';
        $disk->makeDirectory((string) $admin->id);

        $word = new PhpWord;
        $section = $word->addSection();
        $section->addTitle($title, 1);
        $section->addText($body);
        IOFactory::createWriter($word, 'Word2007')->save($disk->path($relative));

        $size = (int) filesize($disk->path($relative));
        $file = File::create([
            'user_id' => $admin->id,
            'folder_id' => $folder->id,
            'name' => $name,
            'disk' => $diskName,
            'path' => $relative,
            'extension' => 'docx',
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'size' => $size,
        ]);
        $admin->increment('storage_used_bytes', $size);

        ExtractFileText::dispatch($file->id);
    }
}
