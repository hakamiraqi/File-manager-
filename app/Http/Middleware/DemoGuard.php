<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On the public demo, visitors may try everything except what would lock
 * the next visitor out or reach outside the demo (passwords, mail, security,
 * licence, users and languages).
 */
class DemoGuard
{
    private const BLOCKED = [
        'admin.users.*', 'admin.settings.update', 'admin.permissions.update', 'admin.security.*',
        'admin.mail.*', 'admin.license.*', 'admin.translations.*', 'admin.languages.*',
        'password.update', 'profile.update', 'profile.destroy', 'two-factor.*',
        'api.v1.admin.*', 'api.v1.password.update', 'api.v1.profile.update', 'api.v1.profile.destroy', 'api.v1.two-factor.*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('filenest.demo.enabled') || $request->isMethodSafe() || ! $request->route()?->named(...self::BLOCKED)) {
            return $next($request);
        }

        $message = __('This is disabled in the demo.');

        return $request->expectsJson() || $request->is('api/*')
            ? response()->json(['message' => $message], 403)
            : back()->with('error', $message);
    }
}
