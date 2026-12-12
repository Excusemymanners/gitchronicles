<?php

namespace App\Http\Middleware;

use App\Models\Repository;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The old addresses of a repository's pages, by id (/repositories/3/timeline?x=1), redirect permanently to the same
 * page by "owner/name" (/repositories/heygen-com/hyperframes/timeline?x=1), so links in old mails, bookmarks and
 * saved documents keep working.
 *
 * It runs globally, before routing: "/repositories/3" matches no route any more, and "/repositories/3/timeline" would
 * match the page of a repository "3/timeline". When such a repository really exists (a GitHub account may be named
 * "3"), its page wins and nothing is redirected. GET and HEAD get 301; other methods 308, which keeps the method.
 */
class RedirectNumericRepositoryUrls
{
    public function handle(Request $request, Closure $next): Response
    {
        if (preg_match('~\A/repositories/(\d+)(/[^?#]*)?\z~', $request->getPathInfo(), $match) !== 1) {
            return $next($request);
        }

        $rest = $match[2] ?? '';

        if (preg_match('~\A/([^/]+)~', $rest, $second) === 1 && Repository::findBySlug("{$match[1]}/{$second[1]}") !== null) {
            return $next($request);
        }

        $repository = Repository::find((int) $match[1]);

        if ($repository === null) {
            return $next($request);
        }

        // The query string exactly as it came (getQueryString() would reorder it).
        $query = strstr($request->getRequestUri(), '?');
        $target = '/repositories/'.$repository->getRouteKey().$rest.($query === false ? '' : $query);

        return redirect($target, $request->isMethod('GET') || $request->isMethod('HEAD') ? 301 : 308);
    }
}
