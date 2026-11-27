<?php

namespace App\Http\Middleware;

use App\Support\Role;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * The gate of the sync API on the public server (route middleware "sync"): the caller must send the shared secret
 * (SYNC_TOKEN) as a bearer token.
 *
 * - only the public role has the API (404 elsewhere);
 * - while SYNC_TOKEN is empty every call is rejected: an unconfigured server never accepts uploads;
 * - HTTPS only (config gitchronicle.sync.require_https; on by default in production);
 * - the token is compared in constant time (both sides hashed, then hash_equals);
 * - a rejected call is logged with the address and the path, never with a token.
 */
class AuthenticateSync
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Role::isPublic(), 404);

        if (config('gitchronicle.sync.require_https') && ! $request->isSecure()) {
            return response()->json(['message' => 'The sync API needs HTTPS.'], 403);
        }

        $secret = (string) config('gitchronicle.sync.token');
        $given = (string) $request->bearerToken();

        if ($secret === '' || ! hash_equals(hash('sha256', $secret), hash('sha256', $given))) {
            Log::warning('Sync API call rejected.', ['ip' => $request->ip(), 'path' => $request->path(), 'configured' => $secret !== '']);

            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        return $next($request);
    }
}
