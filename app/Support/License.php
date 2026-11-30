<?php

namespace App\Support;

use App\Models\Setting;
use App\Services\License\LicenseServer;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * This installation's Envato licence: the admin enters the purchase code
 * once, the licence server ties it to this site's domain, and the details
 * are kept in settings. Nothing is locked without it; admins only see a
 * reminder until it is done.
 */
class License
{
    public static function serverUrl(): string
    {
        return rtrim((string) config('filenest.license.server'), '/');
    }

    /** Whether activation applies here at all (a licence server is configured). */
    public static function applies(): bool
    {
        return self::serverUrl() !== '' && ! config('offline.edition');
    }

    public static function currentDomain(): string
    {
        return LicenseServer::normalizeDomain(request()?->getHost() ?: (string) config('app.url'));
    }

    public static function status(): array
    {
        $s = Setting::all_settings();
        $code = (string) ($s['license_code'] ?? '');

        return [
            'applies' => self::applies(),
            'activated' => $code !== '' && ($s['license_domain'] ?? '') === self::currentDomain(),
            'code' => $code !== '' ? substr($code, 0, 8).'-****-****-****-'.substr($code, -4) : null,
            'buyer' => $s['license_buyer'] ?? null,
            'type' => $s['license_type'] ?? null,
            'supported_until' => $s['license_supported_until'] ?? null,
            'domain' => $s['license_domain'] ?? null,
            'current_domain' => self::currentDomain(),
        ];
    }

    /** @return array{ok: bool, message: string} the message is already translated. */
    public static function activate(string $code): array
    {
        $result = self::call('activate', $code);
        if ($result['ok']) {
            $data = $result['data'] ?? [];
            Setting::setMany([
                'license_code' => $code,
                'license_domain' => $data['domain'] ?? self::currentDomain(),
                'license_buyer' => (string) ($data['buyer'] ?? ''),
                'license_type' => (string) ($data['license_type'] ?? ''),
                'license_supported_until' => (string) ($data['supported_until'] ?? ''),
            ]);
        }

        return $result;
    }

    public static function deactivate(): array
    {
        $code = (string) Setting::get('license_code', '');
        $result = $code !== '' ? self::call('deactivate', $code) : ['ok' => true, 'message' => ''];

        if ($result['ok']) {
            Setting::setMany(array_fill_keys(['license_code', 'license_domain', 'license_buyer', 'license_type', 'license_supported_until'], ''));
        }

        return $result;
    }

    private static function call(string $action, string $code): array
    {
        if (! self::applies()) {
            return ['ok' => false, 'message' => __('No licence server is configured.')];
        }

        try {
            $response = Http::acceptJson()->timeout(20)->post(self::serverUrl()."/api/license/{$action}", [
                'purchase_code' => $code,
                'domain' => self::currentDomain(),
            ]);
        } catch (Throwable) {
            return ['ok' => false, 'message' => __('Could not reach the licence server. Check the internet connection and try again.')];
        }

        $body = $response->json() ?? [];
        $message = is_string($body['message'] ?? null) ? $body['message'] : 'The licence check is unavailable right now. Try again later.';

        return [
            'ok' => $response->successful() && ($body['ok'] ?? false),
            'message' => __($message, is_array($body['replace'] ?? null) ? $body['replace'] : []),
            'data' => $body['data'] ?? null,
        ];
    }
}
