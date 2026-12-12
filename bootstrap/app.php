<?php

use App\Http\Middleware\AuthenticateSync;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectNumericRepositoryUrls;
use App\Http\Middleware\RequireRole;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // SetLocale runs first, so the shared props, the validation messages and the page all use the chosen language.
        $middleware->web(append: [
            SetLocale::class,
            HandleInertiaRequests::class,
        ]);

        $middleware->alias(['role' => RequireRole::class, 'sync' => AuthenticateSync::class]);

        // The sync API checks its secret BEFORE a route parameter is turned into a model: a caller without the secret
        // must not learn whether an upload exists (401, never 404).
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: AuthenticateSync::class);

        // The security headers go on every response, error pages of URLs without a route included.
        $middleware->append(SecurityHeaders::class);

        // The old numeric addresses of the repository pages (/repositories/3/…) redirect to "owner/name". Before
        // routing, because "/repositories/3" matches no route any more.
        $middleware->append(RedirectNumericRepositoryUrls::class);

        // Hosts: the list comes from config/gitchronicle.php ("http"), which is read when a request arrives (the
        // configuration is not loaded yet here). An empty list means no restriction. Trusted proxies are set in
        // AppServiceProvider::register() for the same reason.
        $middleware->trustHosts(at: fn (): array => config('gitchronicle.http.trusted_hosts'), subdomains: false);

        // A URL that matches no route skips the "web" group, so the 404 page would use the server's default language:
        // SetLocale also runs globally, which makes every error page follow the visitor's language too.
        $middleware->append(SetLocale::class);

        // The language cookie is plain text: it is not a secret and SetLocale checks its value on every request.
        $middleware->encryptCookies(except: [SetLocale::COOKIE]);

        // Guests on "auth" routes go to route('login') (Laravel's default once that route exists).
        // Logged-in users on "guest" routes (/login, /register) go to the home page.
        $middleware->redirectUsersTo(fn () => route('home'));

        // GitHub's webhook cannot send a CSRF token; GitHubWebhookController checks its signature instead.
        $middleware->preventRequestForgery(except: ['webhooks/github']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
