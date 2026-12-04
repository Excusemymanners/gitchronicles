<?php

namespace Tests\Concerns;

use App\Models\ClassRelation;
use App\Models\CodeChunk;
use App\Models\CodeLink;
use App\Models\CodeSymbol;
use App\Models\Commit;
use App\Models\CommitFile;
use App\Models\ConsultingFinding;
use App\Models\ConsultingReport;
use App\Models\Diagram;
use App\Models\DiagramVersion;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\FileImport;
use App\Models\MediaAsset;
use App\Models\Module;
use App\Models\ModuleDependency;
use App\Models\ProcessingRun;
use App\Models\Repository;
use App\Models\RepositoryFile;
use Illuminate\Support\Facades\Storage;

/**
 * A ready repository with a row in EVERY table of the repository bundle (BundleSchema::TABLES) and its media files
 * (video, poster, captions, slides and a README picture), the way the worker has it after processing.
 */
trait BuildsPublishedFixture
{
    protected function publishedFixture(string $owner = 'acme', string $name = 'shop'): Repository
    {
        $repository = Repository::factory()->ready()->analyzed()->create([
            'owner' => $owner,
            'name' => $name,
            'url' => "https://github.com/{$owner}/{$name}",
            'description' => 'A small shop used as a fixture',
            'last_sha' => str_repeat('b', 40),
        ]);

        $run = ProcessingRun::factory()->for($repository)->create();
        $core = Module::factory()->for($repository)->create(['path' => 'app/Core', 'name' => 'app/Core']);
        $web = Module::factory()->for($repository)->create(['path' => 'app/Web', 'name' => 'app/Web']);
        $kernel = RepositoryFile::factory()->for($repository)->create(['module_id' => $core->id, 'path' => 'app/Core/Kernel.php']);
        $controller = RepositoryFile::factory()->for($repository)->create(['module_id' => $web->id, 'path' => 'app/Web/Controller.php']);

        CodeSymbol::factory()->create(['repository_id' => $repository->id, 'repository_file_id' => $kernel->id, 'kind' => 'class', 'name' => 'Kernel']);
        FileImport::factory()->create(['repository_id' => $repository->id, 'repository_file_id' => $controller->id, 'target' => 'app/Core/Kernel.php', 'target_file_id' => $kernel->id, 'is_external' => false]);
        ModuleDependency::factory()->create(['repository_id' => $repository->id, 'from_module_id' => $web->id, 'to_module_id' => $core->id, 'weight' => 3]);
        CodeLink::factory()->create(['repository_id' => $repository->id, 'repository_file_id' => $controller->id, 'target_file_id' => $kernel->id, 'kind' => 'route', 'line' => 12, 'target' => 'Kernel', 'excerpt' => 'Route::get(Kernel)']);
        ClassRelation::factory()->create(['repository_id' => $repository->id, 'repository_file_id' => $controller->id, 'class_name' => 'HomeController', 'kind' => 'uses', 'name' => 'Kernel', 'line' => 12]);
        CodeChunk::factory()->create(['repository_id' => $repository->id, 'repository_file_id' => $kernel->id, 'start_line' => 1, 'end_line' => 20, 'symbol_name' => 'Kernel', 'content' => 'class Kernel handles the checkout of the shop basket']);

        $commit = Commit::factory()->for($repository)->create(['sha' => str_repeat('b', 40), 'subject' => 'Add the checkout', 'authored_at' => now()->subDay()]);
        CommitFile::factory()->create(['commit_id' => $commit->id, 'path' => 'app/Core/Kernel.php']);

        $overview = Document::factory()->for($repository)->overview()->create(['source_sha' => $repository->last_sha, 'markdown' => "# Shop\n\nSee [the diagrams](/repositories/{$repository->id}/diagrams) and the checkout."]);
        Document::factory()->for($repository)->readme()->create(['source_sha' => $repository->last_sha]);
        Document::factory()->for($repository)->create(['module_id' => $core->id, 'slug' => 'app-core', 'title' => 'app/Core', 'markdown' => 'The core module of the shop.', 'source_sha' => $repository->last_sha]);
        DocumentVersion::factory()->create(['document_id' => $overview->id, 'processing_run_id' => $run->id, 'sha' => $repository->last_sha, 'markdown' => "# Shop\n\nFirst version, see /repositories/{$repository->id}/docs."]);

        Diagram::factory()->for($repository)->create(['source_sha' => $repository->last_sha]);
        Diagram::factory()->for($repository)->flow()->create(['source_sha' => $repository->last_sha]);
        DiagramVersion::factory()->create(['repository_id' => $repository->id, 'processing_run_id' => $run->id, 'sha' => $repository->last_sha]);

        MediaAsset::factory()->for($repository)->readyVideo()->create(['source_sha' => $repository->last_sha]);
        MediaAsset::factory()->for($repository)->readySlides()->create(['source_sha' => $repository->last_sha]);

        $report = ConsultingReport::factory()->for($repository)->ready()->create(['source_sha' => $repository->last_sha]);
        ConsultingFinding::factory()->create(['consulting_report_id' => $report->id, 'title' => 'Shop finding for the fixture']);

        $disk = Storage::disk('local');
        $directory = $repository->mediaDirectory();
        $disk->put("{$directory}/video.mp4", str_repeat('video-bytes ', 500));
        $disk->put("{$directory}/poster.jpg", 'poster-bytes');
        $disk->put("{$directory}/captions.vtt", "WEBVTT\n\n00:00.000 --> 00:02.000\nHello\n");
        $disk->put("{$directory}/slides.pdf", '%PDF-fixture');
        $disk->put("{$directory}/slides.pptx", 'pptx-bytes');
        $disk->put("{$directory}/readme/{$repository->last_sha}/readme-1.png", 'png-bytes');
        $disk->put("{$directory}/readme/{$repository->last_sha}/manifest.json", json_encode(['sha' => $repository->last_sha, 'pictures' => [['id' => 'readme-1', 'file' => 'readme-1.png', 'mime' => 'image/png', 'width' => 400, 'height' => 200, 'alt' => 'logo', 'section' => null]], 'sections' => []]));
        // Working files that must NOT travel.
        $disk->put("{$directory}/work-video-en/frame.png", 'x');
        $disk->put("{$directory}/identity/avatar.bin", 'x');

        return $repository->fresh();
    }
}
