<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use Throwable;

/**
 * The web installer (/install): a buyer uploads the files, opens the site,
 * and is walked through the requirements, the database and the first admin
 * account without touching a terminal.
 *
 * An installation counts as installed once storage/app/installed exists.
 * Servers that were set up by hand (or by the Docker/offline packages)
 * have no such file yet, so a database that already has users writes it on
 * the first request and the installer never shows there.
 */
class Installer
{
    public const MIN_PHP = '8.4.0';

    public const EXTENSIONS = ['pdo_mysql', 'mbstring', 'openssl', 'tokenizer', 'xml', 'ctype', 'json', 'fileinfo', 'zip', 'bcmath', 'curl'];

    private static ?bool $installed = null;

    public static function markerPath(): string
    {
        return storage_path('app/installed');
    }

    public static function isInstalled(): bool
    {
        if (self::$installed !== null) {
            return self::$installed;
        }

        // Tests and artisan keep working exactly as before.
        if (app()->runningUnitTests() || app()->runningInConsole() || is_file(self::markerPath())) {
            return self::$installed = true;
        }

        try {
            if (Schema::hasTable('users') && DB::table('users')->exists()) {
                self::markInstalled();

                return self::$installed = true;
            }
        } catch (Throwable) {
            // No database yet: that is what the installer is for.
        }

        return self::$installed = false;
    }

    public static function markInstalled(): void
    {
        @file_put_contents(self::markerPath(), now()->toIso8601String()."\n");
        self::$installed = true;
    }

    /** Forget the cached answer (after the installer finishes, and in tests). */
    public static function flush(?bool $installed = null): void
    {
        self::$installed = $installed;
    }

    /** @return array<int, array{label: string, ok: bool, value: string}> */
    public static function requirements(): array
    {
        $rows = [[
            'label' => 'PHP '.self::MIN_PHP.'+',
            'ok' => version_compare(PHP_VERSION, self::MIN_PHP, '>='),
            'value' => PHP_VERSION,
        ]];

        foreach (self::EXTENSIONS as $ext) {
            $rows[] = ['label' => "PHP: {$ext}", 'ok' => extension_loaded($ext), 'value' => extension_loaded($ext) ? 'OK' : '-'];
        }

        $gd = extension_loaded('gd') || extension_loaded('imagick');
        $rows[] = ['label' => 'PHP: gd / imagick', 'ok' => $gd, 'value' => $gd ? 'OK' : '-'];

        foreach (['storage', 'storage/app', 'storage/framework', 'storage/logs', 'bootstrap/cache'] as $dir) {
            $ok = is_writable(base_path($dir));
            $rows[] = ['label' => $dir.'/', 'ok' => $ok, 'value' => $ok ? 'writable' : 'not writable'];
        }

        $env = base_path('.env');
        $ok = is_file($env) ? is_writable($env) : is_writable(base_path());
        $rows[] = ['label' => '.env', 'ok' => $ok, 'value' => $ok ? 'writable' : 'not writable'];

        return $rows;
    }

    public static function requirementsMet(): bool
    {
        return collect(self::requirements())->every('ok');
    }

    /**
     * Makes sure .env exists and has an APP_KEY, so sessions and cookies
     * work on the very first page.
     */
    public static function ensureEnvironment(): void
    {
        $env = base_path('.env');

        if (! is_file($env) && is_file(base_path('.env.example'))) {
            @copy(base_path('.env.example'), $env);
        }

        if (! config('app.key')) {
            $key = 'base64:'.base64_encode(random_bytes(32));
            self::writeEnv(['APP_KEY' => $key]);
            config(['app.key' => $key]);
        }
    }

    /** Tries the connection; returns null on success or the error message. */
    public static function testDatabase(array $db): ?string
    {
        try {
            $dsn = "mysql:host={$db['host']};port={$db['port']};dbname={$db['database']};charset=utf8mb4";
            new PDO($dsn, $db['username'], $db['password'] ?? '', [PDO::ATTR_TIMEOUT => 5, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

            return null;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    /** Points this request's database connection at the given details. */
    public static function useDatabase(array $db): void
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.host' => $db['host'],
            'database.connections.mysql.port' => $db['port'],
            'database.connections.mysql.database' => $db['database'],
            'database.connections.mysql.username' => $db['username'],
            'database.connections.mysql.password' => $db['password'] ?? '',
        ]);
        DB::purge('mysql');
    }

    /** Sets (or adds) keys in .env, quoting values that need it. */
    public static function writeEnv(array $values): void
    {
        $path = base_path('.env');
        $content = is_file($path) ? (string) file_get_contents($path) : '';

        foreach ($values as $key => $value) {
            $line = $key.'='.self::envValue((string) $value);
            $pattern = '/^'.preg_quote($key, '/').'=.*$/m';
            $content = preg_match($pattern, $content)
                ? preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $content)
                : rtrim($content)."\n".$line."\n";
        }

        file_put_contents($path, $content);
    }

    private static function envValue(string $value): string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_.:\/@+=-]+$/', $value)) {
            return $value;
        }

        return '"'.str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value).'"';
    }

    /**
     * Before installation there is no database, so sessions and the cache
     * that normally live there use files instead.
     */
    public static function avoidDatabaseStores(): void
    {
        if (config('session.driver') === 'database') {
            config(['session.driver' => 'file']);
        }
        if (config('cache.default') === 'database') {
            config(['cache.default' => 'file']);
        }
    }

    /** A strong random password suggestion for the admin form. */
    public static function suggestPassword(): string
    {
        return Str::password(16, symbols: false);
    }
}
