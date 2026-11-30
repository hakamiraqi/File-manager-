<?php

namespace App\Http\Middleware;

use App\Support\Installer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Before installation every page leads to /install; afterwards /install
 * is gone. While installing, sessions and the cache live in files, since
 * the database they normally use does not exist yet.
 */
class RedirectToInstaller
{
    public function handle(Request $request, Closure $next): Response
    {
        $installing = $request->is('install', 'install/*');

        if (Installer::isInstalled()) {
            abort_if($installing, 404);

            return $next($request);
        }

        if ($request->is('up', 'build/*', 'favicon.*')) {
            return $next($request);
        }

        if (! $installing) {
            return $request->expectsJson() || $request->is('api/*')
                ? response()->json(['message' => 'The application is not installed yet.'], 503)
                : redirect('/install');
        }

        Installer::ensureEnvironment();
        config(['session.driver' => 'file', 'cache.default' => 'file']);

        return $next($request);
    }
}
