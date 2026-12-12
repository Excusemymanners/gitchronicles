<?php

namespace App\StaticSite;

use App\Ai\NullTextGenerator;
use App\Assistant\AnswerQuestion;
use App\Enums\RepositoryStatus;
use App\Http\Resources\WorkspaceVersion;
use App\Models\Document;
use App\Models\Repository;
use App\Search\CodeSearch;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Writes the static copy of GitChronicle (`php artisan static:export`) for Vercel's Build Output API:
 *
 *     <static_site.path>/.vercel/output/static/      the site: every page as <path>/index.html, the files, the assets
 *     <static_site.path>/.vercel/output/functions/   the request function (deploy/vercel)
 *     <static_site.path>/.vercel/output/config.json  the routing: a page path serves its index.html, else 404.html;
 *                                                    the old numeric addresses (/repositories/3/…) redirect
 *     <static_site.path>/export-state.json           what was published, and the fingerprint of each repository
 *
 * Every page is asked from the application itself (InProcessClient), once per interface language: the English page
 * object goes into the page, the props that differ in another language go next to it as JSON, and the client picks
 * them when the visitor chose that language (resources/js/lib/static-site.ts). While exporting, StaticExport turns
 * every file URL into the path of a real file, and those files are written next to the pages.
 *
 * A repository's pages live under /repositories/{owner}/{name} (Repository::getRouteKey()), as on the live app.
 *
 * Incremental: a repository's folder is written again only when its fingerprint changed (its data, its media, the
 * built assets); the home page, the request page and the 404 page are written every time.
 */
final class SiteExporter
{
    /**
     * Bumped when the export itself changes, so every repository is written again once.
     */
    private const FORMAT = 2;

    /**
     * The function source (plain Node, no dependencies) copied into the Build Output.
     */
    private const FUNCTIONS = ['request', 'status'];

    /**
     * @var list<string>
     */
    private array $warnings = [];

    private ?Closure $log = null;

    public function __construct(
        private readonly InProcessClient $client,
        private readonly VideoWebEncoder $encoder,
        private readonly CodeSearch $search,
    ) {}

    /**
     * Export the site.
     *
     * @param  list<int>  $add  repositories to publish from now on (with the ones already published)
     * @param  bool  $all  publish every ready repository
     * @param  bool  $force  write every repository again, changed or not
     * @param  (Closure(string): void)|null  $log
     * @return array{built: list<string>, skipped: list<string>, removed: list<string>, warnings: list<string>, total_bytes: int, file_count: int, largest: array{path: string, bytes: int}|null}
     */
    public function export(array $add = [], bool $all = false, bool $force = false, ?Closure $log = null): array
    {
        $this->log = $log;
        $this->warnings = [];

        $state = $this->readState();
        $published = $this->publishedRepositories($state, $add, $all);
        $buildHash = (string) @hash_file('xxh128', public_path('build/manifest.json'));

        $restore = $this->enterExportMode($published->modelKeys());

        try {
            $this->copyAssets($buildHash !== ($state['build'] ?? null) || $force);

            $built = [];
            $skipped = [];
            $fingerprints = [];

            foreach ($published as $repository) {
                $fullName = "{$repository->owner}/{$repository->name}";
                $fingerprint = $this->fingerprint($repository, $buildHash);
                $folder = $this->staticPath(self::pagePath($repository));
                $fingerprints[$repository->id] = $state['repositories'][$repository->id]['fingerprint'] ?? null;

                if ($repository->status !== RepositoryStatus::Ready) {
                    $this->warn("{$fullName} is {$repository->status->value}: its last export stays as it is.");
                    $skipped[] = $fullName;

                    continue;
                }

                if (! $force && $fingerprints[$repository->id] === $fingerprint && is_dir($folder)) {
                    $skipped[] = $fullName;

                    continue;
                }

                $this->say("Writing {$fullName}");
                File::deleteDirectory($folder);
                $this->exportRepository($repository);
                $fingerprints[$repository->id] = $fingerprint;
                $built[] = $fullName;
            }

            $this->exportSitePages();

            foreach (StaticExport::current()?->takeFiles() ?? [] as $path => $url) {
                $this->writeFile($path, $url);
            }

            $removed = $this->removeUnpublished($published);
            $this->writeBuildOutput($published);
        } finally {
            $restore();
        }

        $this->writeState([
            'format' => self::FORMAT,
            'build' => $buildHash,
            'repositories' => $published->mapWithKeys(fn (Repository $repository): array => [$repository->id => [
                'full_name' => "{$repository->owner}/{$repository->name}",
                'fingerprint' => $fingerprints[$repository->id] ?? null,
            ]])->all(),
        ]);

        return [
            'built' => $built,
            'skipped' => $skipped,
            'removed' => $removed,
            'warnings' => $this->warnings,
            ...$this->sizeReport(),
        ];
    }

    /**
     * The repositories the site publishes: the ones published before (that still exist), the ones added now, and
     * with $all every ready repository.
     *
     * @param  array<string, mixed>  $state
     * @param  list<int>  $add
     * @return Collection<int, Repository>
     */
    public function publishedRepositories(array $state, array $add = [], bool $all = false): Collection
    {
        $ids = [...array_map('intval', array_keys($state['repositories'] ?? [])), ...$add];

        return Repository::query()
            ->where(fn ($query) => $query->whereKey($ids)->when($all, fn ($query) => $query->orWhere('status', RepositoryStatus::Ready)))
            ->orderBy('id')
            ->get();
    }

    /**
     * The address of a repository's page on the site, also the folder of its pages: "/repositories/owner/name".
     */
    public static function pagePath(Repository $repository): string
    {
        return '/repositories/'.$repository->getRouteKey();
    }

    /**
     * The folder of the site (what Vercel serves), or a path inside it.
     */
    public function staticPath(string $path = ''): string
    {
        return rtrim($this->root(), '/').'/.vercel/output/static'.($path === '' ? '' : '/'.ltrim($path, '/'));
    }

    /**
     * What was published, as written by the last export.
     *
     * @return array<string, mixed>
     */
    public function readState(): array
    {
        $file = $this->root().'/export-state.json';
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($state) ? $state : [];
    }

    /**
     * The total size of the site, its number of files and its largest file.
     *
     * @return array{total_bytes: int, file_count: int, largest: array{path: string, bytes: int}|null}
     */
    public function sizeReport(): array
    {
        $total = 0;
        $count = 0;
        $largest = null;

        foreach (is_dir($this->staticPath()) ? File::allFiles($this->staticPath(), true) : [] as $file) {
            $bytes = $file->getSize();
            $total += $bytes;
            $count++;

            if ($largest === null || $bytes > $largest['bytes']) {
                $largest = ['path' => '/'.str_replace('\\', '/', $file->getRelativePathname()), 'bytes' => $bytes];
            }
        }

        return ['total_bytes' => $total, 'file_count' => $count, 'largest' => $largest];
    }

    /**
     * Switch the application into export mode and return the function that switches it back: file URLs become
     * static paths (StaticExport), sessions and the cache live in memory only (the export must neither fill the
     * sessions table nor reuse cached props built with the live URLs), and @vite never points to a dev server.
     *
     * @param  list<int>  $repositoryIds
     * @return Closure(): void
     */
    private function enterExportMode(array $repositoryIds): Closure
    {
        $saved = ['session.driver' => config('session.driver'), 'cache.default' => config('cache.default')];
        $locale = App::getLocale();
        $vite = app(Vite::class);

        config(['session.driver' => 'array', 'cache.default' => 'array']);
        Cache::setDefaultDriver('array');
        $vite->useHotFile($this->root().'/no-dev-server');
        // Root-relative asset paths: the site is served from its own domain, never from this computer's APP_URL.
        $vite->createAssetPathsUsing(fn (string $path): string => '/'.ltrim($path, '/'));
        StaticExport::begin($repositoryIds);

        return function () use ($saved, $locale, $vite): void {
            StaticExport::end();
            config($saved);
            Cache::setDefaultDriver((string) $saved['cache.default']);
            $vite->useHotFile(public_path('hot'));
            $vite->createAssetPathsUsing(null);
            App::setLocale($locale);
        };
    }

    /**
     * A repository's pages, then the files they point to.
     */
    private function exportRepository(Repository $repository): void
    {
        $pages = $this->pagesOf($repository);
        $objects = $this->pageObjects($pages);
        $assistant = self::pagePath($repository).'/assistant';

        if (isset($objects[$assistant])) {
            $answers = $this->starterAnswers($repository, $objects[$assistant]['en']);

            foreach ($objects[$assistant] as $locale => $page) {
                $objects[$assistant][$locale]['props']['static_answers'] = $answers;
            }
        }

        foreach ($objects as $path => $byLocale) {
            $this->writePage($path, $byLocale);
        }

        foreach (StaticExport::current()?->takeFiles() ?? [] as $path => $url) {
            $this->writeFile($path, $url);
        }
    }

    /**
     * Every page of a repository: Overview, Documentation (its first page and every page by slug), Diagrams,
     * History, Video & slides, Report and the Assistant.
     *
     * @return list<string>
     */
    private function pagesOf(Repository $repository): array
    {
        $base = self::pagePath($repository);
        $pages = [$base, "{$base}/docs", "{$base}/diagrams", "{$base}/timeline", "{$base}/media", "{$base}/consulting", "{$base}/assistant"];

        foreach (Document::whereBelongsTo($repository)->orderBy('id')->pluck('slug') as $slug) {
            $pages[] = "{$base}/docs/{$slug}";
        }

        return array_values(array_unique($pages));
    }

    /**
     * The page objects of the given paths, in every interface language. The cache is emptied before each language:
     * some cached props (the workspace, the pictures around a page) hold translated words.
     *
     * @param  list<string>  $paths
     * @return array<string, array<string, array<string, mixed>>> path => locale => page object
     */
    private function pageObjects(array $paths): array
    {
        $objects = [];

        foreach ($this->locales() as $locale) {
            Cache::store('array')->flush();

            foreach ($paths as $path) {
                if ($locale !== 'en' && ! isset($objects[$path])) {
                    continue;
                }

                try {
                    $objects[$path][$locale] = $this->client->page($path, $locale);
                } catch (Throwable $exception) {
                    $this->warn("{$path} was left out: {$exception->getMessage()}");
                    unset($objects[$path]);
                }
            }
        }

        return $objects;
    }

    /**
     * The answers to the assistant's starter questions, written now by the retrieval-only assistant (the code
     * fragments that answer, no AI call: the static site cannot ask Claude), so the static Assistant page can
     * show them. Free questions are answered only by the live app.
     *
     * @param  array<string, mixed>  $page
     * @return list<array{question: string, reply: array<string, mixed>}>
     */
    private function starterAnswers(Repository $repository, array $page): array
    {
        $assistant = $page['props']['workspace']['assistant'] ?? [];

        if (! ($assistant['is_indexed'] ?? false)) {
            return [];
        }

        $answerer = new AnswerQuestion($this->search, new NullTextGenerator);
        $answers = [];

        foreach ($assistant['starters'] ?? [] as $question) {
            try {
                $answers[] = ['question' => $question, 'reply' => $answerer->handle($repository, $question)];
            } catch (Throwable $exception) {
                $this->warn("The answer to \"{$question}\" was left out: {$exception->getMessage()}");
            }
        }

        return $answers;
    }

    /**
     * The home page, the request status page and the 404 page.
     */
    private function exportSitePages(): void
    {
        $home = $this->pageObjects(['/']);

        if (! isset($home['/'])) {
            return;
        }

        $this->writePage('/', $home['/']);

        // The status page of a request: the client reads ?id=&token= and asks the function (requests/track).
        $track = array_map(fn (array $page): array => [
            ...$page,
            'component' => 'requests/track',
            'url' => '/request',
            'props' => Arr::only($page['props'], $page['sharedProps'] ?? []),
        ], $home['/']);
        $this->writePage('/request', $track);

        $notFound = $this->client->get('/__static-export-not-found__', 'en');
        File::put($this->staticPath('404.html'), (string) $notFound->getContent());
    }

    /**
     * Write one page: the English page object in the page, and for every other language only the props that differ.
     *
     * @param  array<string, array<string, mixed>>  $byLocale
     */
    private function writePage(string $path, array $byLocale): void
    {
        $base = $byLocale['en'];
        $differences = [];

        foreach (Arr::except($byLocale, ['en']) as $locale => $page) {
            $differences[$locale] = array_filter(
                $page['props'],
                fn (mixed $value, string $key): bool => json_encode($value) !== json_encode($base['props'][$key] ?? null),
                ARRAY_FILTER_USE_BOTH,
            );
        }

        App::setLocale('en');
        $html = view('app', [
            'page' => $base,
            'staticSite' => [
                'config' => ['locales' => $this->locales(), 'requestApi' => '/api/request', 'statusApi' => '/api/status', 'issueForm' => $this->issueForm()],
                'locales' => (object) $differences,
            ],
        ])->render();

        File::ensureDirectoryExists($this->staticPath($path));
        File::put(rtrim($this->staticPath($path), '/').'/index.html', $html);
    }

    /**
     * Write a file a page points to, asked from the application. A video over the size limit gets its smaller web
     * encode; any other file over it is left out (its link then answers 404).
     */
    private function writeFile(string $path, string $url): void
    {
        $target = $this->staticPath($path);
        $file = $this->client->file($url);

        if ($file['status'] !== 200) {
            $this->warn("{$path} was left out: {$url} answered HTTP {$file['status']}.");

            return;
        }

        File::ensureDirectoryExists(dirname($target));
        $maxBytes = max(1, (int) config('gitchronicle.static_site.max_file_mb')) * 1024 * 1024;

        if ($file['path'] === null) {
            if (strlen((string) $file['content']) > $maxBytes) {
                $this->warn("{$path} was left out: it is bigger than the limit of one file.");

                return;
            }

            File::put($target, (string) $file['content']);

            return;
        }

        if (filesize($file['path']) <= $maxBytes) {
            File::copy($file['path'], $target);

            return;
        }

        if (! str_ends_with($path, '.mp4') || ! $this->smallerVideo($file['path'], $target, $maxBytes)) {
            $this->warn("{$path} was left out: it is bigger than the limit of one file.");
        }
    }

    /**
     * The smaller web encode of a big video, kept between exports (keyed by the source file) so it is made once.
     */
    private function smallerVideo(string $source, string $target, int $maxBytes): bool
    {
        $cached = $this->root().'/encodes/'.sha1($source.'|'.filesize($source).'|'.filemtime($source).'|'.$maxBytes).'.mp4';

        if (! is_file($cached)) {
            $this->say('Making a smaller web encode of '.basename($source));
            File::ensureDirectoryExists(dirname($cached));

            if (! $this->encoder->encode($source, $cached, $maxBytes)) {
                File::delete($cached);

                return false;
            }
        }

        return File::copy($cached, $target);
    }

    /**
     * The built JavaScript and CSS (public/build) and the other public files (icons, logo, robots.txt). Only when
     * the build changed: a new build also rewrites every page, whose HTML names the hashed files.
     */
    private function copyAssets(bool $buildChanged): void
    {
        File::ensureDirectoryExists($this->staticPath());

        foreach (File::files(public_path()) as $file) {
            if (! in_array($file->getFilename(), ['index.php', '.htaccess', 'hot'], true)) {
                File::copy($file->getPathname(), $this->staticPath($file->getFilename()));
            }
        }

        foreach (File::directories(public_path()) as $directory) {
            $name = basename($directory);

            if ($name === 'storage' || ($name === 'build' && ! $buildChanged && is_dir($this->staticPath('build')))) {
                continue;
            }

            File::deleteDirectory($this->staticPath($name));
            File::copyDirectory($directory, $this->staticPath($name));
        }
    }

    /**
     * Delete the folders of repositories the site no longer publishes (deleted on this computer), and the folders of
     * the old numeric addresses (/repositories/3, written before the pages moved to "owner/name").
     *
     * @param  Collection<int, Repository>  $published
     * @return list<string> the deleted folders, as site paths ("/repositories/owner/name")
     */
    private function removeUnpublished(Collection $published): array
    {
        $keep = $published->map(fn (Repository $repository): string => self::pagePath($repository))->all();
        $owners = $published->map(fn (Repository $repository): string => "/repositories/{$repository->owner}")->all();
        $removed = [];

        foreach (is_dir($this->staticPath('repositories')) ? File::directories($this->staticPath('repositories')) : [] as $ownerFolder) {
            $ownerPath = '/repositories/'.basename($ownerFolder);

            if (! in_array($ownerPath, $owners, true)) {
                File::deleteDirectory($ownerFolder);
                $removed[] = $ownerPath;

                continue;
            }

            foreach (File::directories($ownerFolder) as $folder) {
                $path = $ownerPath.'/'.basename($folder);

                if (! in_array($path, $keep, true)) {
                    File::deleteDirectory($folder);
                    $removed[] = $path;
                }
            }
        }

        return $removed;
    }

    /**
     * Vercel's Build Output API around the site: config.json (routing, headers) and the two functions.
     *
     * @param  Collection<int, Repository>  $repositories
     */
    private function writeBuildOutput(Collection $repositories): void
    {
        $output = $this->root().'/.vercel/output';
        $exported = $repositories->filter(fn (Repository $repository): bool => is_dir($this->staticPath(self::pagePath($repository))));
        $published = $exported
            ->mapWithKeys(fn (Repository $repository): array => [strtolower("{$repository->owner}/{$repository->name}") => self::pagePath($repository)])
            ->all();

        File::put($output.'/config.json', json_encode([
            'version' => 3,
            'routes' => [
                ['src' => '^/build/(.*)$', 'headers' => ['Cache-Control' => 'public, max-age=31536000, immutable'], 'continue' => true],
                ['src' => '^/(.*)$', 'headers' => ['X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'strict-origin-when-cross-origin'], 'continue' => true],
                ...$this->numericRedirects($exported),
                ['handle' => 'filesystem'],
                ['src' => '^/(.+?)/?$', 'dest' => '/$1/index.html', 'check' => true],
                ['handle' => 'error'],
                ['src' => '^(?!/api/).*$', 'dest' => '/404.html', 'status' => 404],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        foreach (self::FUNCTIONS as $name) {
            $folder = "{$output}/functions/api/{$name}.func";
            File::deleteDirectory($folder);
            File::ensureDirectoryExists($folder.'/api');
            File::ensureDirectoryExists($folder.'/lib');
            File::copy(base_path("deploy/vercel/api/{$name}.js"), "{$folder}/api/{$name}.js");
            File::copy(base_path('deploy/vercel/lib/requests.js'), "{$folder}/lib/requests.js");
            File::copy(base_path('deploy/vercel/package.json'), "{$folder}/package.json");
            // The repositories this site publishes, so a request for one of them opens its pages instead.
            File::put("{$folder}/api/published.json", json_encode($published, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
            File::put("{$folder}/.vc-config.json", json_encode([
                'runtime' => 'nodejs22.x',
                'handler' => "api/{$name}.js",
                'launcherType' => 'Nodejs',
                'maxDuration' => 10,
            ], JSON_PRETTY_PRINT)."\n");
        }
    }

    /**
     * The old numeric addresses (/repositories/3/timeline), kept in mails, bookmarks and pages written before, redirect
     * permanently to the same page by "owner/name", as on the live app (RedirectNumericRepositoryUrls). An id that is
     * also the owner of a published repository (a GitHub account may be named "3") is left alone: its pages win.
     *
     * @param  Collection<int, Repository>  $repositories
     * @return list<array<string, mixed>>
     */
    private function numericRedirects(Collection $repositories): array
    {
        $owners = $repositories->map(fn (Repository $repository): string => strtolower($repository->owner))->all();

        return $repositories
            ->reject(fn (Repository $repository): bool => in_array((string) $repository->id, $owners, true))
            ->map(fn (Repository $repository): array => [
                'src' => '^/repositories/'.$repository->id.'(/.*)?$',
                'status' => 301,
                'headers' => ['Location' => self::pagePath($repository).'$1'],
            ])
            ->values()
            ->all();
    }

    /**
     * What identifies the exported state of a repository: its data and media (WorkspaceVersion counts and dates every
     * table a page reads), the built assets and the export format.
     */
    private function fingerprint(Repository $repository, string $buildHash): string
    {
        $locale = App::getLocale();
        App::setLocale('en');
        $version = WorkspaceVersion::of($repository);
        App::setLocale($locale);

        return sha1(implode('|', [self::FORMAT, $buildHash, $repository->last_sha, $version]));
    }

    /**
     * The address of the GitHub issue form the request form opens (STATIC_REQUESTS_VIA=issue, the default): the
     * template .github/ISSUE_TEMPLATE/request.yml of the requests repository. Null when requests go through the
     * Vercel function, or when no requests repository is set.
     */
    private function issueForm(): ?string
    {
        $repository = trim((string) config('gitchronicle.static_site.requests_repo'), '/');

        if (config('gitchronicle.static_site.requests_via') !== 'issue' || preg_match('#^[\w.-]+/[\w.-]+$#', $repository) !== 1) {
            return null;
        }

        return "https://github.com/{$repository}/issues/new?template=request.yml";
    }

    /**
     * The interface languages, English first (the base of every page).
     *
     * @return list<string>
     */
    private function locales(): array
    {
        return array_values(array_unique(['en', ...array_keys((array) config('app.supported_locales'))]));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function writeState(array $state): void
    {
        File::ensureDirectoryExists($this->root());
        File::put($this->root().'/export-state.json', json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    private function root(): string
    {
        return (string) config('gitchronicle.static_site.path');
    }

    private function say(string $line): void
    {
        if ($this->log !== null) {
            ($this->log)($line);
        }
    }

    private function warn(string $line): void
    {
        $this->warnings[] = $line;
        $this->say("Warning: {$line}");
    }
}
