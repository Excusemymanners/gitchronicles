<?php

namespace Tests\Feature\Diagrams;

use App\Enums\DiagramType;
use App\Models\ClassRelation;
use App\Models\CodeSymbol;
use App\Models\Diagram;
use App\Models\Repository;
use App\Models\RepositoryFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The Classes and Usage views on the Diagrams tab: the class diagrams arrive as a list with their question and
 * the GitHub link of every class, and a view that does not apply says why with a code the page turns into one
 * sentence (no code, no classes, classes that do not use one another, nothing that shows how it is used, or an
 * analysis older than these views).
 */
class MissingViewsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_class_diagrams_and_the_usage_view_reach_the_page_with_their_evidence(): void
    {
        $repository = Repository::factory()->ready()->create(['owner' => 'acme', 'name' => 'tasks']);
        $sha = $repository->last_sha;
        Diagram::factory()->for($repository)->create([
            'type' => DiagramType::Classes,
            'key' => 'core',
            'source_sha' => $sha,
            'mermaid' => "classDiagram\n  class c1[\"TaskService\"]\n  class c2[\"TaskItem\"]\n  c1 --> c2 : creates\n",
            'meta' => [
                'title' => 'How the classes fit together',
                'question' => 'Which classes matter most, and how do they work together?',
                'classes' => [['id' => 'c1', 'name' => 'TaskService', 'kind' => 'class', 'path' => 'src/TaskService.cs', 'line' => 5, 'module' => 'src', 'methods' => ['Create'], 'used_by' => 0]],
                'evidence' => [['from' => 'c1', 'to' => 'c2', 'from_label' => 'TaskService', 'to_label' => 'TaskItem', 'verb' => 'creates', 'examples' => [['from' => 'src/TaskService.cs', 'line' => 16, 'excerpt' => 'new TaskItem()']]]],
            ],
        ]);
        Diagram::factory()->for($repository)->create([
            'type' => DiagramType::Usage,
            'source_sha' => $sha,
            'mermaid' => "flowchart LR\n  actor_api --> a1\n",
            'meta' => ['title' => 'How it is used', 'evidence' => [['from' => 'actor_api', 'to' => 'a1', 'from_label' => 'Another program (HTTP API)', 'to_label' => 'POST /api/tasks', 'verb' => 'handled by TasksController.Create', 'examples' => [
                ['from' => 'src/TasksController.cs', 'line' => 14, 'excerpt' => '[HttpPost]'],
                ['from' => 'src/TasksController.cs', 'line' => 15, 'excerpt' => null],
            ]]]],
        ]);

        $this->get("/repositories/{$repository->getRouteKey()}/diagrams")->assertInertia(fn (Assert $page) => $page
            ->has('diagrams.classes', 1)
            ->where('diagrams.classes.0.question', 'Which classes matter most, and how do they work together?')
            ->where('diagrams.classes.0.classes.0.url', "https://github.com/acme/tasks/blob/{$sha}/src/TaskService.cs#L5")
            ->where('diagrams.classes.0.steps.0.text', 'creates')
            ->where('diagrams.usage.steps.0.code.1.url', "https://github.com/acme/tasks/blob/{$sha}/src/TasksController.cs#L15")
            ->where('diagrams.missing', ['classes' => null, 'usage' => null, 'languages' => []])
        );
    }

    public function test_a_repository_without_code_says_so_for_both_views(): void
    {
        $repository = Repository::factory()->ready()->create();
        RepositoryFile::factory()->for($repository)->create(['path' => 'README.md', 'language' => 'Markdown']);

        $this->assertSame(['classes' => 'no_code', 'usage' => 'nothing_found', 'languages' => []], $this->missing($repository));

        RepositoryFile::query()->delete();
        RepositoryFile::factory()->for($repository)->create(['path' => 'docs/logo.png', 'language' => null]);

        $this->assertSame(['classes' => 'no_code', 'usage' => 'no_code', 'languages' => []], $this->missing($repository));
    }

    public function test_code_without_classes_and_classes_that_do_not_use_each_other(): void
    {
        $repository = Repository::factory()->ready()->create();
        $script = RepositoryFile::factory()->for($repository)->create(['path' => 'install.sh', 'language' => 'Shell']);
        CodeSymbol::factory()->for($script)->create(['repository_id' => $repository->id, 'kind' => 'function', 'name' => 'install']);

        $this->assertSame(['classes' => 'no_classes', 'usage' => 'nothing_found', 'languages' => ['Shell']], $this->missing($repository));

        $file = RepositoryFile::factory()->for($repository)->create(['path' => 'src/Store.php', 'language' => 'PHP']);
        CodeSymbol::factory()->for($file)->create(['repository_id' => $repository->id, 'kind' => 'class', 'name' => 'Store']);

        // Analyzed before the class facts existed: a full run draws the views.
        $this->assertSame('not_generated', $this->missing($repository)['classes']);

        ClassRelation::factory()->for($file)->create(['repository_id' => $repository->id, 'class_name' => 'Store', 'kind' => 'method', 'name' => 'save']);

        $this->assertSame('unconnected', $this->missing($repository)['classes']);
    }

    /**
     * @return array<string, mixed>
     */
    private function missing(Repository $repository): array
    {
        $missing = null;

        $this->get("/repositories/{$repository->getRouteKey()}/diagrams")->assertInertia(function (Assert $page) use (&$missing) {
            $missing = $page->toArray()['props']['diagrams']['missing'];

            return $page;
        });

        return $missing;
    }
}
