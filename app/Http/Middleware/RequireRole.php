<?php

namespace App\Http\Middleware;

use App\Support\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 404 unless this installation plays the role the route needs:
 *
 * - "role:public": only the public server has the route (requests, sync API);
 * - "role:processing": every role except the public server has it (adding, retrying, regenerating, webhooks).
 *
 * A 404, not a 403: on the wrong installation the page simply does not exist.
 */
class RequireRole
{
    public function handle(Request $request, Closure $next, string $needed): Response
    {
        $allowed = $needed === 'processing' ? Role::canProcess() : Role::current() === $needed;

        abort_unless($allowed, 404);

        return $next($request);
    }
}
