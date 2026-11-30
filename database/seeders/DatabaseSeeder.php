<?php

namespace Database\Seeders;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // The installation's language (APP_LOCALE) decides the starting names.
        $locale = config('app.locale', 'en');
        $arabic = $locale === 'ar';

        self::seedSettings($locale);

        if (! User::where('email', 'admin@filenest.test')->exists()) {
            User::create([
                'name' => $arabic ? 'مدير النظام' : 'Administrator',
                'email' => 'admin@filenest.test',
                'password' => Hash::make('password'),
                'role' => 'admin',
                'is_master_admin' => true,
                'can_manage_appearance' => true,
                'can_manage_users' => true,
                'can_manage_translations' => true,
                'can_view_statistics' => true,
                'can_manage_settings' => true,
                'email_verified_at' => now(),
            ]);
        }

        $this->call(RolePermissionSeeder::class);
    }

    /**
     * The starting settings of a new installation (also used by the web
     * installer, which creates its own admin instead of the demo one).
     */
    public static function seedSettings(string $locale): void
    {
        $arabic = $locale === 'ar';

        Setting::setMany([
            'site_name' => $arabic ? 'مسماري' : 'Masmari',
            'registration_enabled' => '1',
            'registration_role' => 'user',
            'default_locale' => $locale,
            'active_skin' => 'clay',
            'custom_css' => '',
            'default_quota_mb' => (string) config('filenest.default_quota_mb'),
            'max_upload_mb' => (string) config('filenest.max_upload_mb'),
            'extension_filter_mode' => 'reject',
            'extension_list' => '',
            'max_zip_files' => '2000',
            'enable_pretty_links' => '0',
            'global_search' => '1',
            'guest_access_enabled' => '0',
            'ip_filter_mode' => 'none',
        ]);
    }
}
