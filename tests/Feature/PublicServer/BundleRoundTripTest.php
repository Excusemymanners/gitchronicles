<?php

namespace Tests\Feature\PublicServer;

use App\Models\CodeChunk;
use App\Models\Repository;
use App\Models\User;
use App\Search\CodeSearch;
use App\Sync\BundleExporter;
use App\Sync\BundleImporter;
use App\Sync\BundleRejected;
use App\Sync\BundleSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsPublishedFixture;
use Tests\TestCase;

/**
 * The bundle of one repository: export on the worker, import on the public server with new ids, the pages
 * render the same text, the code search works, and a bad bundle is refused.
 */
class BundleRoundTripTest extends TestCase
{
    use BuildsPublishedFixture;
    use RefreshDatabase;

    private string $bundleDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bundleDirectory = storage_path('framework/testing/bundle-'.bin2hex(random_bytes(4)));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->bundleDirectory);

        parent::tearDown();
    }

    /**
     * What a page sends to the browser, with the repository's id made neutral so the same page on two ids compares equal.
     *
     * @return array<string, mixed>
     */
    private function pageProps(Repository $repository, string $path = ''): array
    {
        $response = $this->get("/repositories/{$repository->getRouteKey()}{$path}")->assertOk();
        $props = $response->viewData('page')['props'];

        $json = json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $json = preg_replace('~/repositories/'.$repository->id.'(?=[/?"#])~', '/repositories/ID', $json);
        $json = preg_replace('~media/'.$repository->id.'/~', 'media/ID/', $json);
        $json = preg_replace('~#modul-\d+~', '#modul-N', $json);

        return json_decode($json, true);
    }

    /**
     * Take the repository to a "new server": its rows are gone, other rows took the ids, the bundle is imported.
     */
    private function moveToAnotherServer(Repository $repository): Repository
    {
        app(BundleExporter::class)->export($repository, $this->bundleDirectory);

        $repository->delete();
        Repository::factory()->count(2)->create();
        $owner = User::factory()->create(['is_admin' => true]);

        $imported = app(BundleImporter::class)->import($this->bundleDirectory);

        $this->assertSame($owner->id, $imported->user_id);

        return $imported;
    }

    public function test_every_table_of_the_database_is_in_the_bundle_or_excluded_with_a_reason(): void
    {
        $tables = collect(Schema::getTables())->pluck('name')->reject(fn (string $name) => str_starts_with($name, 'code_chunks_fts') || str_starts_with($name, 'sqlite_'));

        foreach ($tables as $table) {
            $this->assertTrue(
                array_key_exists($table, BundleSchema::TABLES) || array_key_exists($table, BundleSchema::EXCLUDED),
                "The table {$table} is neither in the bundle nor excluded: add it to App\\Sync\\BundleSchema (a page may read it).",
            );
        }

        foreach (array_keys(BundleSchema::TABLES) as $table) {
            $this->assertTrue($tables->contains($table), "BundleSchema lists {$table}, which does not exist.");
        }
    }

    public function test_the_fixture_has_a_row_in_every_bundled_table(): void
    {
        $repository = $this->publishedFixture();

        app(BundleExporter::class)->export($repository, $this->bundleDirectory);
        $manifest = json_decode(file_get_contents($this->bundleDirectory.'/manifest.json'), true);

        foreach (BundleSchema::tables() as $table) {
            $this->assertGreaterThan(0, $manifest['tables'][$table]['rows'], "The fixture has no {$table} row.");
        }
    }

    public function test_export_writes_the_manifest_the_tables_and_only_the_files_the_pages_serve(): void
    {
        $repository = $this->publishedFixture();

        $manifest = app(BundleExporter::class)->export($repository, $this->bundleDirectory);

        $this->assertSame(1, $manifest['schema_version']);
        $this->assertSame('acme/shop', $manifest['repository']['full_name']);

        $paths = collect($manifest['entries'])->pluck('path');
        $this->assertTrue($paths->contains('tables/commits.jsonl.gz'));
        $this->assertTrue($paths->contains('files/video.mp4'));
        $this->assertTrue($paths->contains('files/slides.pptx'));
        $this->assertTrue($paths->contains("files/readme/{$repository->last_sha}/readme-1.png"));
        $this->assertFalse($paths->contains(fn (string $path) => str_contains($path, 'work-video') || str_contains($path, 'identity')));
        $this->assertFalse($paths->contains('manifest.json'));

        foreach ($manifest['entries'] as $entry) {
            $this->assertSame($entry['sha256'], hash_file('sha256', $this->bundleDirectory.'/'.$entry['path']));
        }
    }

    public function test_the_round_trip_keeps_every_row_remaps_the_ids_and_moves_the_files(): void
    {
        $repository = $this->publishedFixture();
        $before = collect(BundleSchema::tables())->mapWithKeys(fn (string $table) => [
            $table => $table === 'repositories' ? 1 : DB::table($table)->count(),
        ]);
        $oldId = $repository->id;

        $imported = $this->moveToAnotherServer($repository);

        $this->assertNotSame($oldId, $imported->id);
        $this->assertSame('ready', $imported->status->value);

        foreach (BundleSchema::tables() as $table) {
            $count = match (true) {
                $table === 'repositories' => DB::table($table)->where('id', $imported->id)->count(),
                BundleSchema::hasRepositoryColumn($table) => DB::table($table)->where('repository_id', $imported->id)->count(),
                default => DB::table($table)->count(),
            };

            $this->assertSame($before[$table], $count, "Rows of {$table}.");
        }

        // Foreign keys inside the bundle follow the new ids.
        $file = $imported->files()->where('path', 'app/Core/Kernel.php')->sole();
        $this->assertSame($imported->modules()->where('path', 'app/Core')->value('id'), $file->module_id);
        $this->assertSame($file->id, $imported->codeChunks()->sole()->repository_file_id);
        $this->assertSame($file->id, DB::table('file_imports')->where('repository_id', $imported->id)->value('target_file_id'));
        $this->assertSame(
            [$imported->modules()->where('path', 'app/Web')->value('id'), $imported->modules()->where('path', 'app/Core')->value('id')],
            [DB::table('module_dependencies')->value('from_module_id'), DB::table('module_dependencies')->value('to_module_id')],
        );
        $document = $imported->id ? DB::table('documents')->where('repository_id', $imported->id)->where('slug', 'overview')->first() : null;
        $this->assertSame(1, DB::table('document_versions')->where('document_id', $document->id)->count());
        $this->assertStringContainsString("/repositories/{$imported->id}/diagrams", $document->markdown);
        $this->assertSame($imported->processingRuns()->value('id'), DB::table('document_versions')->value('processing_run_id'));

        // The files are in the media folder of the NEW id, and the rows point there.
        $disk = Storage::disk('local');
        $this->assertTrue($disk->exists("media/{$imported->id}/video.mp4"));
        $this->assertTrue($disk->exists("media/{$imported->id}/readme/{$imported->last_sha}/readme-1.png"));
        $this->assertFalse($disk->exists("media/{$imported->id}/work-video-en/frame.png"));
        $video = $imported->mediaAssets()->where('kind', 'video')->sole();
        $this->assertSame("media/{$imported->id}/video.mp4", $video->path);
        $this->assertSame("media/{$imported->id}/poster.jpg", $video->meta['files']['poster']);
    }

    public function test_the_pages_render_the_same_text_after_the_import(): void
    {
        $repository = $this->publishedFixture();
        $pages = ['', '/docs', '/docs/app-core', '/diagrams', '/timeline', '/media', '/consulting', '/assistant'];

        $before = [];

        foreach ($pages as $path) {
            $before[$path] = $this->pageProps($repository, $path);
        }

        $imported = $this->moveToAnotherServer($repository);

        foreach ($pages as $path) {
            $after = $this->pageProps($imported, $path);

            $this->assertEquals($this->withoutVolatile($before[$path]), $this->withoutVolatile($after), "The page {$path} changed after the import.");
        }

        $this->get("/repositories/{$imported->getRouteKey()}/media/video")->assertOk();
        $this->get("/repositories/{$imported->getRouteKey()}/media/download/pdf")->assertOk();
    }

    /**
     * Drop what legitimately differs between two servers: the row ids and the shared once-prop keys that carry them.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private function withoutVolatile(array $props): array
    {
        $strip = function (mixed $value) use (&$strip): mixed {
            if (! is_array($value)) {
                return $value;
            }

            $clean = [];

            foreach ($value as $key => $item) {
                if (in_array($key, ['id', 'repository_id', 'module_id', 'document_id', 'processing_run_id', 'repository_file_id', 'auth', 'errors', 'flash'], true)) {
                    continue;
                }

                $clean[$key] = $strip($item);
            }

            return $clean;
        };

        return $strip($props);
    }

    public function test_the_code_search_index_is_rebuilt_on_import(): void
    {
        $repository = $this->publishedFixture();
        app(CodeSearch::class)->rebuild($repository);
        $this->assertCount(1, app(CodeSearch::class)->search($repository, ['checkout'], 5));

        $imported = $this->moveToAnotherServer($repository);

        $found = app(CodeSearch::class)->search($imported, ['checkout'], 5);
        $this->assertCount(1, $found);
        $this->assertInstanceOf(CodeChunk::class, $found->first());
        $this->assertSame($imported->id, $found->first()->repository_id);

        $this->post("/repositories/{$imported->getRouteKey()}/assistant", ['question' => 'Where is the checkout of the shop basket?'])->assertOk();
    }

    public function test_importing_again_replaces_the_previous_copy_and_keeps_its_id(): void
    {
        $repository = $this->publishedFixture();
        app(BundleExporter::class)->export($repository, $this->bundleDirectory);

        $first = app(BundleImporter::class)->import($this->bundleDirectory);
        $second = app(BundleImporter::class)->import($this->bundleDirectory);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Repository::where('url', $repository->url)->count());
        $this->assertSame(2, $second->modules()->count());
        $this->assertSame(3, DB::table('documents')->where('repository_id', $second->id)->count());
    }

    public function test_a_bundle_of_an_unknown_schema_version_is_refused_and_nothing_changes(): void
    {
        $repository = $this->publishedFixture();
        app(BundleExporter::class)->export($repository, $this->bundleDirectory);
        $manifest = json_decode(file_get_contents($this->bundleDirectory.'/manifest.json'), true);
        $manifest['schema_version'] = 99;
        file_put_contents($this->bundleDirectory.'/manifest.json', json_encode($manifest));

        $this->expectException(BundleRejected::class);
        $this->expectExceptionMessage('Unknown bundle schema version');

        try {
            app(BundleImporter::class)->import($this->bundleDirectory);
        } finally {
            $this->assertSame(2, $repository->modules()->count());
        }
    }

    public function test_a_file_that_does_not_match_its_sha256_is_refused(): void
    {
        $repository = $this->publishedFixture();
        app(BundleExporter::class)->export($repository, $this->bundleDirectory);
        file_put_contents($this->bundleDirectory.'/files/video.mp4', 'tampered');

        $this->expectException(BundleRejected::class);

        app(BundleImporter::class)->import($this->bundleDirectory);
    }

    public function test_a_failure_inside_the_import_leaves_the_old_copy_untouched(): void
    {
        $repository = $this->publishedFixture();
        app(BundleExporter::class)->export($repository, $this->bundleDirectory);

        // A table file with an unknown column makes the import fail halfway, after the old rows were deleted.
        $path = $this->bundleDirectory.'/tables/commits.jsonl.gz';
        $line = json_encode(['id' => 1, 'repository_id' => 1, 'surprise' => 'column'])."\n";
        file_put_contents($path, gzencode($line));
        $manifest = json_decode(file_get_contents($this->bundleDirectory.'/manifest.json'), true);

        foreach ($manifest['entries'] as &$entry) {
            if ($entry['path'] === 'tables/commits.jsonl.gz') {
                $entry['size'] = filesize($path);
                $entry['sha256'] = hash_file('sha256', $path);
            }
        }

        file_put_contents($this->bundleDirectory.'/manifest.json', json_encode($manifest));

        try {
            app(BundleImporter::class)->import($this->bundleDirectory);
            $this->fail('The import should have failed.');
        } catch (BundleRejected) {
            $this->assertSame(2, $repository->modules()->count());
            $this->assertSame(1, $repository->commits()->count());
            $this->assertTrue(Storage::disk('local')->exists("media/{$repository->id}/video.mp4"));
        }
    }
}
