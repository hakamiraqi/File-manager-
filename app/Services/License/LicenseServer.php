<?php

namespace App\Services\License;

use App\Models\LicenseActivation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The licence server (runs on the author's own site): checks an Envato
 * purchase code with the Envato API and ties it to one live domain.
 * Local and test addresses never use up the code's one live domain.
 */
class LicenseServer
{
    public static function enabled(): bool
    {
        return filled(config('filenest.license.envato_token'));
    }

    /** @return array{ok: bool, status: int, message: string, data?: array} */
    public function activate(string $code, string $domain): array
    {
        $domain = self::normalizeDomain($domain);
        if ($domain === '') {
            return $this->fail(422, 'The site address is not valid.');
        }

        $sale = $this->lookup($code);
        if (isset($sale['error'])) {
            return $sale['error'];
        }

        $data = [
            'buyer' => $sale['buyer'] ?? null,
            'license_type' => $sale['license'] ?? null,
            'supported_until' => isset($sale['supported_until']) ? Carbon::parse($sale['supported_until'])->toIso8601String() : null,
            'domain' => $domain,
        ];

        if (self::isLocal($domain)) {
            return ['ok' => true, 'status' => 200, 'message' => 'Activated for local use.', 'data' => $data];
        }

        $row = LicenseActivation::where('purchase_code', $code)->first();
        if ($row && $row->domain !== $domain) {
            return $this->fail(409, 'This purchase code is already active on :domain. Deactivate it there first.', ['domain' => $row->domain]);
        }

        LicenseActivation::updateOrCreate(['purchase_code' => $code], [
            'domain' => $domain,
            'buyer' => $data['buyer'],
            'license_type' => $data['license_type'],
            'supported_until' => $data['supported_until'],
            'activated_at' => $row?->activated_at ?? now(),
        ]);

        return ['ok' => true, 'status' => 200, 'message' => 'Activated.', 'data' => $data];
    }

    /** Frees the code from its domain (only the same domain may do this). */
    public function deactivate(string $code, string $domain): array
    {
        $domain = self::normalizeDomain($domain);
        $row = LicenseActivation::where('purchase_code', $code)->first();

        if ($row && $row->domain === $domain) {
            $row->delete();
        }

        return ['ok' => true, 'status' => 200, 'message' => 'Deactivated.'];
    }

    /** The Envato sale for this code, or ['error' => failure]. */
    private function lookup(string $code): array
    {
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $code)) {
            return ['error' => $this->fail(422, 'This is not a valid purchase code.')];
        }

        try {
            $response = Http::withToken((string) config('filenest.license.envato_token'))
                ->acceptJson()->timeout(15)
                ->get('https://api.envato.com/v3/market/author/sale', ['code' => $code]);
        } catch (Throwable) {
            return ['error' => $this->fail(503, 'The licence check is unavailable right now. Try again later.')];
        }

        if ($response->status() === 404) {
            return ['error' => $this->fail(404, 'This purchase code was not found.')];
        }
        if (! $response->successful()) {
            return ['error' => $this->fail(503, 'The licence check is unavailable right now. Try again later.')];
        }

        $sale = $response->json();
        $item = (string) config('filenest.license.envato_item_id');
        if ($item !== '' && (string) ($sale['item']['id'] ?? '') !== $item) {
            return ['error' => $this->fail(404, 'This purchase code is for another item.')];
        }

        return $sale;
    }

    public static function normalizeDomain(string $value): string
    {
        $value = trim(strtolower($value));
        $host = parse_url(str_contains($value, '://') ? $value : 'http://'.$value, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return '';
        }

        return preg_replace('/^www\./', '', $host);
    }

    public static function isLocal(string $host): bool
    {
        if ($host === 'localhost' || preg_match('/\.(test|local|localhost|lan|internal)$/', $host)) {
            return true;
        }

        return filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private function fail(int $status, string $message, array $replace = []): array
    {
        return ['ok' => false, 'status' => $status, 'message' => $message, 'replace' => $replace];
    }
}
