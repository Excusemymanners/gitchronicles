<?php

namespace Tests\Feature\StaticSite;

use App\Models\Document;
use App\Models\MediaAsset;
use App\Models\Module;
use App\Models\Repository;
use App\StaticSite\InProcessClient;
use App\StaticSite\SiteExporter;
use App\StaticSite\StaticExport;
use App\StaticSite\VideoWebEncoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * `php artisan static:export` on a fixture repository: every page is written with its complete page object, file
 * URLs point to real files, nothing points to the Laravel app (its query-string routes, its /api, its address), and
 * the export is incremental.
 */
class StaticExportTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->withoutVite();

        $this->root = storage_path('framework/testing/static-site-'.uniqid());
        config(['gitchronicle.static_site.path' => $this->root]);

        $this->repository = Repository::factory()->complete()->create(['owner' => 'octocat', 'name' => 'spoon-knife', 'url' => 'https://github.com/octocat/spoon-knife']);
        $module = Module::query()->whereBelongsTo($this->repository)->firstOrFail();
        Document::factory()->for($this->repository)->forModule($module)->create(['slug' => 'app-http']);
        Document::factory()->for($this->repository)->readme()->create();

        $video = MediaAsset::factory()->for($this->repository)->readyVideo()->create(['language' => 'en']);
        $slides = MediaAsset::factory()->for($this->repository)->readySlides()->create();

        foreach (['mp4' => 'the video', 'poster' => 'the poster', 'vtt' => "WEBVTT\n"] as $format => $content) {
            Storage::disk('local')->put($video->file($format), $content);
        }

        foreach (['pdf', 'pptx'] as $format) {
            Storage::disk('local')->put($slides->file($format), "the {$format}");
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        StaticExport::end();

        parent::tearDown();
    }

    public function test_every_page_of_a_published_repository_is_written_with_its_complete_page_object(): void
    {
        $this->artisan('static:export', ['repository' => 'octocat/spoon-knife'])->assertSuccessful();

        $id = $this->repository->id;
        $expected = [
            '/' => 'home',
            '/request' => 'requests/track',
            "/repositories/{$id}" => 'repositories/show',
            "/repositories/{$id}/docs" => 'repositories/docs',
            "/repositories/{$id}/docs/overview" => 'repositories/docs',
            "/repositories/{$id}/docs/readme" => 'repositories/docs',
            "/repositories/{$id}/docs/app-http" => 'repositories/docs',
            "/repositories/{$id}/diagrams" => 'repositories/diagrams',
            "/repositories/{$id}/timeline" => 'repositories/timeline',
            "/repositories/{$id}/media" => 'repositories/media',
            "/repositories/{$id}/consulting" => 'repositories/consulting',
            "/repositories/{$id}/assistant" => 'repositories/assistant',
        ];

        foreach ($expected as $path => $component) {
            $page = $this->pageAt($path);

            $this->assertSame($component, $page['component'], $path);
            $this->assertArrayNotHasKey('deferredProps', $page, $path);

            if (str_starts_with($path, '/repositories/')) {
                $this->assertSame($id, $page['props']['repository']['id'], $path);
                $this->assertArrayHasKey('workspace', $page['props'], $path);
                $this->assertTrue($page['props']['request_mode'], $path);
            }
        }

        $this->assertSame('octocat/spoon-knife', $this->pageAt('/')['props']['repositories'][0]['full_name'] ?? null);
        $this->assertFileExists($this->site('404.html'));
        $this->assertStringContainsString('window.__GITCHRONICLE_STATIC__', (string) file_get_contents($this->site("repositories/{$id}/index.html")));
    }

    public function test_file_urls_are_real_files_of_the_site_and_nothing_points_to_the_laravel_app(): void
    {
        $this->artisan('static:export', ['repository' => (string) $this->repository->id])->assertSuccessful();

        $id = $this->repository->id;
        $media = $this->pageAt("/repositories/{$id}/media")['props']['media'];

        $this->assertSame("/repositories/{$id}/files/spoon-knife-en-video.mp4", $media['videos'][0]['src']);
        $this->assertSame($media['videos'][0]['src'], $media['videos'][0]['download']);
        $this->assertSame('the video', file_get_contents($this->site("repositories/{$id}/files/spoon-knife-en-video.mp4")));
        $this->assertSame('the pdf', file_get_contents($this->site("repositories/{$id}/files/spoon-knife-slides.pdf")));
        $this->assertFileExists($this->site("repositories/{$id}/files/README.md"));

        foreach (File::allFiles($this->site()) as $file) {
            if ($file->getExtension() !== 'html') {
                continue;
            }

            $html = $file->getContents();
            $where = $file->getRelativePathname();

            // A file served by a route with a query string cannot exist on a static host.
            $this->assertDoesNotMatchRegularExpression('#/repositories/\d+/(media/(video|poster|captions|download)|docs/pictures|docs/readme\.(md|zip)|consulting/report\.md)#', $html, $where);
            $this->assertStringNotContainsString('/api/sync', $html, $where);
            $this->assertStringNotContainsString(rtrim((string) config('app.url'), '/'), $html, $where);

            // Every link to a repository page or file, in the page object and in the other languages' props,
            // resolves to a file of the site.
            preg_match('#<script type="application/json" id="gitchronicle-static-locales">(.*?)</script>#s', $html, $locales);
            $links = $where === '404.html' ? [] : $this->repositoryLinksIn([InProcessClient::pageObjectIn($html), json_decode($locales[1] ?? '{}', true)]);

            foreach ($links as $link) {
                $this->assertTrue(is_file($this->site($link)) || is_file($this->site(rtrim($link, '/').'/index.html')), "{$where} links to {$link}, which the site does not have.");
            }
        }
    }

    public function test_the_pages_open_the_github_issue_form_unless_requests_go_through_the_function(): void
    {
        config(['gitchronicle.static_site.requests_repo' => 'owner/requests', 'gitchronicle.static_site.requests_via' => 'issue']);
        $this->artisan('static:export', ['repository' => (string) $this->repository->id])->assertSuccessful();

        $this->assertSame('https://github.com/owner/requests/issues/new?template=request.yml', $this->staticConfig()['issueForm']);

        config(['gitchronicle.static_site.requests_via' => 'function']);
        $this->artisan('static:export', ['repository' => (string) $this->repository->id, '--force' => true])->assertSuccessful();

        $this->assertNull($this->staticConfig()['issueForm']);
    }

    public function test_the_romanian_differences_are_written_next_to_the_english_page(): void
    {
        $this->artisan('static:export', ['repository' => (string) $this->repository->id])->assertSuccessful();

        $html = (string) file_get_contents($this->site("repositories/{$this->repository->id}/index.html"));
        preg_match('#<script type="application/json" id="gitchronicle-static-locales">(.*?)</script>#s', $html, $match);
        $locales = json_decode($match[1], true);

        $this->assertSame('en', $this->pageAt("/repositories/{$this->repository->id}")['props']['locale']);
        $this->assertSame('ro', $locales['ro']['locale']);
        $this->assertArrayNotHasKey('repositories', $locales['ro']);
    }

    public function test_the_assistant_page_holds_the_answers_to_its_starter_questions(): void
    {
        $this->artisan('static:export', ['repository' => (string) $this->repository->id])->assertSuccessful();

        $page = $this->pageAt("/repositories/{$this->repository->id}/assistant");
        $starters = $page['props']['workspace']['assistant']['starters'];

        $this->assertNotEmpty($starters);
        $this->assertSame($starters, array_column($page['props']['static_answers'], 'question'));
        $this->assertSame('retrieval', $page['props']['static_answers'][0]['reply']['mode']);
    }

    public function test_an_unchanged_repository_is_not_written_again_and_a_changed_one_is(): void
    {
        $exporter = app(SiteExporter::class);

        $first = $exporter->export([$this->repository->id]);
        $second = $exporter->export();

        $this->assertSame(['octocat/spoon-knife'], $first['built']);
        $this->assertSame(['octocat/spoon-knife'], $second['skipped']);

        $this->travel(1)->minutes();
        Document::query()->whereBelongsTo($this->repository)->first()->update(['markdown' => 'New text']);

        $third = $exporter->export();

        $this->assertSame(['octocat/spoon-knife'], $third['built']);
        $this->assertSame($third['total_bytes'], array_sum(array_map(fn ($file) => $file->getSize(), File::allFiles($this->site()))));
        $this->assertNotNull($third['largest']);
    }

    public function test_a_deleted_repository_leaves_the_site(): void
    {
        $exporter = app(SiteExporter::class);
        $exporter->export([$this->repository->id]);

        $this->repository->delete();
        $result = $exporter->export();

        $this->assertSame([$this->repository->id], $result['removed']);
        $this->assertDirectoryDoesNotExist($this->site("repositories/{$this->repository->id}"));
        $this->assertSame([], $this->pageAt('/')['props']['repositories']);
    }

    public function test_a_video_over_the_file_limit_gets_a_smaller_web_encode(): void
    {
        config(['gitchronicle.static_site.max_file_mb' => 1]);
        $video = $this->repository->mediaAssets()->where('kind', 'video')->first();
        Storage::disk('local')->put($video->file('mp4'), str_repeat('x', 2 * 1024 * 1024));

        $this->app->instance(VideoWebEncoder::class, new class extends VideoWebEncoder
        {
            public function encode(string $source, string $target, int $maxBytes): bool
            {
                file_put_contents($target, 'smaller');

                return true;
            }
        });

        app(SiteExporter::class)->export([$this->repository->id]);

        $this->assertSame('smaller', file_get_contents($this->site("repositories/{$this->repository->id}/files/spoon-knife-en-video.mp4")));
    }

    public function test_the_build_output_has_the_routing_and_the_functions(): void
    {
        app(SiteExporter::class)->export([$this->repository->id]);

        $config = json_decode((string) file_get_contents($this->root.'/.vercel/output/config.json'), true);
        $function = json_decode((string) file_get_contents($this->root.'/.vercel/output/functions/api/request.func/.vc-config.json'), true);
        $published = json_decode((string) file_get_contents($this->root.'/.vercel/output/functions/api/request.func/api/published.json'), true);

        $this->assertSame(3, $config['version']);
        $this->assertContains(['handle' => 'filesystem'], $config['routes']);
        $this->assertSame('api/request.js', $function['handler']);
        $this->assertFileExists($this->root.'/.vercel/output/functions/api/status.func/lib/requests.js');
        $this->assertSame(['octocat/spoon-knife' => "/repositories/{$this->repository->id}"], $published);
    }

    public function test_the_export_ends_export_mode_so_the_live_urls_come_back(): void
    {
        app(SiteExporter::class)->export([$this->repository->id]);

        $this->assertFalse(StaticExport::isActive());
        $this->get("/repositories/{$this->repository->id}/media")->assertInertia(
            fn ($page) => $page->where('media.videos.0.src', fn (string $src) => str_contains($src, '/media/video?lang=en')),
        );
    }

    public function test_the_public_server_refuses_to_export(): void
    {
        config(['gitchronicle.role' => 'public']);

        $this->artisan('static:export', ['--all' => true])->assertFailed();
    }

    /**
     * The page object written into an exported page.
     *
     * @return array<string, mixed>
     */
    private function pageAt(string $path): array
    {
        $file = $path === '/' ? $this->site('index.html') : $this->site(trim($path, '/').'/index.html');
        $this->assertFileExists($file);

        return InProcessClient::pageObjectIn((string) file_get_contents($file));
    }

    /**
     * Every string in the data that is a path of a repository page or file, without its query and fragment.
     *
     * @return list<string>
     */
    private function repositoryLinksIn(mixed $data): array
    {
        $links = [];

        array_walk_recursive($data, function (mixed $value) use (&$links): void {
            if (is_string($value) && preg_match('#^/repositories/\d+[^\s?\#]*#', $value, $match) === 1) {
                $links[] = $match[0];
            }
        });

        return array_values(array_unique($links));
    }

    private function site(string $path = ''): string
    {
        return $this->root.'/.vercel/output/static'.($path === '' ? '' : '/'.ltrim($path, '/'));
    }

    /**
     * The static-site settings the exported repository page gives the client (window.__GITCHRONICLE_STATIC__).
     *
     * @return array<string, mixed>
     */
    private function staticConfig(): array
    {
        $html = (string) file_get_contents($this->site("repositories/{$this->repository->id}/index.html"));
        preg_match('#window\.__GITCHRONICLE_STATIC__ = (\{.*?\});#', $html, $match);

        return json_decode($match[1], true);
    }
}
