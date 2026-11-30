<?php

namespace App\Http\Controllers\Api\License;

use App\Http\Controllers\Controller;
use App\Services\License\LicenseServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The licence server's public endpoints (only where an Envato token is set). */
class LicenseServerController extends Controller
{
    public function activate(Request $request, LicenseServer $server): JsonResponse
    {
        return $this->respond($request, fn (string $code, string $domain) => $server->activate($code, $domain));
    }

    public function deactivate(Request $request, LicenseServer $server): JsonResponse
    {
        return $this->respond($request, fn (string $code, string $domain) => $server->deactivate($code, $domain));
    }

    private function respond(Request $request, \Closure $action): JsonResponse
    {
        abort_unless(LicenseServer::enabled(), 404);

        $data = $request->validate([
            'purchase_code' => ['required', 'string', 'max:64'],
            'domain' => ['required', 'string', 'max:255'],
        ]);

        $result = $action(trim($data['purchase_code']), $data['domain']);

        return response()->json([
            'ok' => $result['ok'],
            'message' => $result['message'],
            'replace' => $result['replace'] ?? [],
            'data' => $result['data'] ?? null,
        ], $result['status']);
    }
}
