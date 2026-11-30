<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Models\User;
use App\Support\Installer;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;
use Throwable;

/**
 * The browser installer: requirements → database → first admin → done.
 * Only reachable while the site is not installed (RedirectToInstaller).
 */
class InstallController extends Controller
{
    private const LOCALES = ['en', 'ar'];

    public function welcome(Request $request): View
    {
        if (in_array($request->query('lang'), self::LOCALES, true)) {
            $request->session()->put('install_locale', $request->query('lang'));
        }
        $this->applyLocale($request);

        return view('install', [
            'step' => 'welcome',
            'requirements' => Installer::requirements(),
            'ready' => Installer::requirementsMet(),
        ]);
    }

    public function database(Request $request): View|RedirectResponse
    {
        if (! Installer::requirementsMet()) {
            return redirect('/install');
        }
        $this->applyLocale($request);

        return view('install', [
            'step' => 'database',
            'db' => [
                'host' => config('database.connections.mysql.host', '127.0.0.1'),
                'port' => config('database.connections.mysql.port', '3306'),
                'database' => config('database.connections.mysql.database', 'masmari'),
                'username' => config('database.connections.mysql.username', 'root'),
            ],
        ]);
    }

    public function saveDatabase(Request $request): RedirectResponse
    {
        $this->applyLocale($request);

        $db = $request->validate([
            'host' => ['required', 'string', 'max:255'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'database' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_$-]+$/'],
            'username' => ['required', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
        ]);
        $db['password'] ??= '';

        if ($error = Installer::testDatabase($db)) {
            return back()->withInput($request->except('password'))
                ->withErrors(['host' => __('Could not connect to the database: :error', ['error' => $error])]);
        }

        $locale = $this->locale($request);

        Installer::writeEnv([
            'APP_NAME' => 'Masmari',
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_URL' => $request->root(),
            'APP_LOCALE' => $locale,
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => $db['host'],
            'DB_PORT' => $db['port'],
            'DB_DATABASE' => $db['database'],
            'DB_USERNAME' => $db['username'],
            'DB_PASSWORD' => $db['password'],
        ]);
        Installer::useDatabase($db);
        config(['app.locale' => $locale]);

        try {
            Artisan::call('migrate', ['--force' => true]);
            DatabaseSeeder::seedSettings($locale);
            (new RolePermissionSeeder)->run();
        } catch (Throwable $e) {
            report($e);

            return back()->withInput($request->except('password'))
                ->withErrors(['host' => __('Setting up the database tables failed: :error', ['error' => $e->getMessage()])]);
        }

        try {
            Artisan::call('storage:link');
        } catch (Throwable) {
            // Some hosts forbid symlinks; files still work through the app.
        }
        Artisan::call('config:clear');

        $request->session()->put('install_database_ready', true);

        return redirect('/install/admin');
    }

    public function admin(Request $request): View|RedirectResponse
    {
        if (! $request->session()->get('install_database_ready')) {
            return redirect('/install/database');
        }
        $this->applyLocale($request);

        return view('install', ['step' => 'admin', 'suggested' => Installer::suggestPassword()]);
    }

    public function finish(Request $request): View|RedirectResponse
    {
        if (! $request->session()->get('install_database_ready')) {
            return redirect('/install/database');
        }
        $this->applyLocale($request);

        $data = $request->validate([
            'site_name' => ['required', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'timezone' => ['required', 'timezone:all'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
        ]);

        Installer::writeEnv(['MASMARI_TIMEZONE' => $data['timezone'], 'MASMARI_CURRENCY' => $data['currency']]);

        $locale = $this->locale($request);

        User::updateOrCreate(['email' => $data['email']], [
            'name' => $data['name'],
            'password' => Hash::make($data['password']),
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

        Setting::setMany(['site_name' => $data['site_name'], 'default_locale' => $locale]);
        Installer::markInstalled();
        $request->session()->forget('install_database_ready');

        return view('install', ['step' => 'done', 'email' => $data['email']]);
    }

    private function locale(Request $request): string
    {
        $chosen = $request->session()->get('install_locale');
        if (in_array($chosen, self::LOCALES, true)) {
            return $chosen;
        }

        return $request->getPreferredLanguage(self::LOCALES) ?: 'en';
    }

    private function applyLocale(Request $request): void
    {
        App::setLocale($this->locale($request));
    }
}
