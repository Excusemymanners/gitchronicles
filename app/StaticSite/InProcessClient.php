<?php

namespace App\StaticSite;

use App\Http\Middleware\SetLocale;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Asks the application for its own pages and files inside this process, through the HTTP kernel, exactly like a
 * browser would (as a guest, in a chosen interface language): the static export uses the same controllers,
 * resources and middleware as the live app, so the static pages cannot drift from it.
 */
final class InProcessClient
{
    /**
     * The most pages of an infinite-scroll list a static page holds (History: 30 commits a page, so 600 commits).
     */
    public const MAX_SCROLL_PAGES = 20;

    public function __construct(private readonly Kernel $kernel) {}

    /**
     * One GET request handled by the application.
     *
     * @param  array<string, string>  $headers
     */
    public function get(string $path, string $locale, array $headers = []): Response
    {
        $server = ['HTTP_ACCEPT_LANGUAGE' => $locale];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $request = Request::create(rtrim((string) config('app.url'), '/').$path, 'GET', cookies: [SetLocale::COOKIE => $locale], server: $server);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    /**
     * The Inertia page object of a page, complete: the first request returns the page with its deferred props
     * missing (the browser would ask for them right after); each group is asked for with Inertia's partial-reload
     * headers and merged in, so the static page needs no second request.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException when the page does not answer 200
     */
    public function page(string $path, string $locale): array
    {
        $response = $this->get($path, $locale);

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException("{$path} answered HTTP {$response->getStatusCode()}.");
        }

        $page = self::pageObjectIn((string) $response->getContent());

        foreach ($page['deferredProps'] ?? [] as $props) {
            $partial = $this->get($path, $locale, [
                'X-Inertia' => 'true',
                'X-Inertia-Version' => (string) ($page['version'] ?? ''),
                'X-Inertia-Partial-Component' => (string) $page['component'],
                'X-Inertia-Partial-Data' => implode(',', $props),
            ]);

            $page['props'] = array_replace($page['props'], (array) (json_decode((string) $partial->getContent(), true)['props'] ?? []));
        }

        unset($page['deferredProps']);

        return $this->withAllScrollPages($path, $locale, $page);
    }

    /**
     * An infinite-scroll prop (the commits of History) holds one page and adds the next one when the reader asks.
     * The static page cannot ask, so the next pages are fetched now and added, up to MAX_SCROLL_PAGES pages; the list
     * then says it has no more. Its pagination links (absolute URLs of this computer) are dropped.
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private function withAllScrollPages(string $path, string $locale, array $page): array
    {
        foreach ($page['scrollProps'] ?? [] as $prop => $scroll) {
            $next = $scroll['nextPage'] ?? null;

            for ($fetched = 1; $next !== null && $fetched < self::MAX_SCROLL_PAGES; $fetched++) {
                $partial = json_decode((string) $this->get($path.'?'.http_build_query([$scroll['pageName'] => $next]), $locale, [
                    'X-Inertia' => 'true',
                    'X-Inertia-Version' => (string) ($page['version'] ?? ''),
                    'X-Inertia-Partial-Component' => (string) $page['component'],
                    'X-Inertia-Partial-Data' => $prop,
                ])->getContent(), true);

                $page['props'][$prop]['data'] = [...$page['props'][$prop]['data'], ...($partial['props'][$prop]['data'] ?? [])];
                $next = $partial['scrollProps'][$prop]['nextPage'] ?? null;
            }

            $page['scrollProps'][$prop]['nextPage'] = null;
            unset($page['props'][$prop]['links'], $page['props'][$prop]['meta']);
        }

        return $page;
    }

    /**
     * The body of a file response. A file on disk (a video) is not read into memory: its path is returned instead.
     *
     * @return array{status: int, path: ?string, content: ?string}
     */
    public function file(string $url): array
    {
        $response = $this->get($url, 'en');

        if ($response instanceof BinaryFileResponse) {
            return ['status' => $response->getStatusCode(), 'path' => $response->getFile()->getPathname(), 'content' => null];
        }

        if ($response instanceof StreamedResponse) {
            ob_start();
            $response->sendContent();

            return ['status' => $response->getStatusCode(), 'path' => null, 'content' => (string) ob_get_clean()];
        }

        return ['status' => $response->getStatusCode(), 'path' => null, 'content' => (string) $response->getContent()];
    }

    /**
     * The page object Inertia writes into the root view (<script data-page="app" type="application/json">).
     *
     * @return array<string, mixed>
     */
    public static function pageObjectIn(string $html): array
    {
        if (preg_match('#<script data-page="app" type="application/json">(.*?)</script>#s', $html, $match) !== 1) {
            throw new RuntimeException('The response has no Inertia page object.');
        }

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }
}
