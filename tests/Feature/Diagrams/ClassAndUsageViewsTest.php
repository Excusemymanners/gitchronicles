<?php

namespace Tests\Feature\Diagrams;

use App\Analysis\RepositoryAnalyzer;
use App\Diagrams\ClassDiagramBuilder;
use App\Diagrams\UsageDiagramBuilder;
use App\Enums\DiagramType;
use App\Models\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\RunsGit;
use Tests\TestCase;

/**
 * The "Classes" and "Usage" views on small fixture repositories analyzed for real: a C# web API, a Laravel app,
 * a TypeScript library and a shell tool. Every test is skipped when the analyzer is not installed.
 */
class ClassAndUsageViewsTest extends TestCase
{
    use RefreshDatabase;
    use RunsGit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessAnalyzerIsInstalled();
    }

    public function test_a_csharp_app_gets_a_class_diagram_with_the_evidence_of_every_box_and_arrow(): void
    {
        $repository = $this->analyzeFixture('analyzer-csharp-project', 'taskboard');

        [$diagram] = app(ClassDiagramBuilder::class)->build($repository);

        $this->assertSame(DiagramType::Classes, $diagram['type']);
        $this->assertSame('core', $diagram['key']);
        $this->assertSame(['TaskService', 'ITaskRepository', 'TaskItem', 'TaskRepository', 'TasksController'], array_column($diagram['meta']['classes'], 'name'));
        $this->assertStringContainsString("namespace `src/Models` {\n    class c2[\"ITaskRepository\"]\n    class c3[\"TaskItem\"]\n  }", $diagram['mermaid']);
        $this->assertStringContainsString('<<interface>> c2', $diagram['mermaid']);
        $this->assertStringContainsString('c4 ..|> c2 : implements', $diagram['mermaid']);
        $this->assertStringContainsString('c1 --> c3 : creates', $diagram['mermaid']);
        // The framework base class is a dashed box of its own.
        $this->assertStringContainsString('class x1["ControllerBase"]', $diagram['mermaid']);
        $this->assertStringContainsString('c5 --|> x1 : extends', $diagram['mermaid']);
        $this->assertStringContainsString('c1 : +Create()', $diagram['mermaid']);

        $creates = collect($diagram['meta']['evidence'])->firstWhere('verb', 'creates');
        $this->assertSame(['from' => 'src/Services/TaskService.cs', 'line' => 16, 'excerpt' => 'var item = new TaskItem { Title = title };'], $creates['examples'][0]);
        $this->assertSame(['path' => 'src/Services/TaskService.cs', 'line' => 5], array_intersect_key($diagram['meta']['classes'][0], ['path' => 0, 'line' => 0]));
        $this->assertNotEmpty($diagram['meta']['question']);
        $this->assertNotEmpty($diagram['meta']['reading']);
    }

    public function test_a_csharp_app_usage_links_its_routes_to_the_controller_methods(): void
    {
        $repository = $this->analyzeFixture('analyzer-csharp-project', 'taskboard');

        $usage = app(UsageDiagramBuilder::class)->build($repository);

        $this->assertSame([
            'Visitor (browser) | GET /health | handled by Program.cs',
            'Another program (HTTP API) | POST /api/tasks | handled by TasksController.Create',
            'Another program (HTTP API) | GET /api/tasks/{id} | handled by TasksController.Show',
            'Developer (sets it up) | dotnet run --project src | documented in the README',
        ], $this->usageRows($usage));
        $this->assertStringContainsString('h2["<b>TasksController.Create</b><br>src/Controllers/TasksController.cs:14"]', $usage['mermaid']);
    }

    public function test_a_laravel_app_shows_its_visitors_admin_api_scheduler_and_commands(): void
    {
        $repository = $this->analyzeFixture('usage-laravel-app', 'tasks');

        $this->assertSame([
            'Visitor (browser) | GET / | handled by HomeController.index',
            'Visitor (browser) | POST /tasks | handled by TaskController.store',
            'Command-line user | php artisan tasks:prune | handled by PruneTasks.handle',
            'Another program (HTTP API) | GET /tasks | handled by TaskController.index',
            'Administrator | GET /admin/users | handled by AdminController.__invoke',
            'Scheduler (runs on its own) | runs tasks:prune (daily) | handled by console.php',
            'Developer (sets it up) | composer install | handled by composer.json',
            'Developer (sets it up) | php artisan migrate | documented in the README',
        ], $this->usageRows(app(UsageDiagramBuilder::class)->build($repository)));
    }

    public function test_a_laravel_app_class_diagram_shows_its_controllers_built_on_one_base(): void
    {
        $repository = $this->analyzeFixture('usage-laravel-app', 'tasks');

        $diagrams = app(ClassDiagramBuilder::class)->build($repository);
        $keys = array_column($diagrams, 'key');

        $this->assertContains('core', $keys);
        $this->assertStringContainsString('class x1["Model"]', $diagrams[0]['mermaid']);
        $this->assertContains('TaskList', array_column($diagrams[0]['meta']['classes'], 'name'));
    }

    public function test_a_library_shows_the_api_its_entry_file_exports(): void
    {
        $repository = $this->analyzeFixture('usage-js-library', 'tiny-dates');

        $usage = app(UsageDiagramBuilder::class)->build($repository);

        $this->assertSame([
            'Another program (uses the library) | calls format() | handled by format',
            'Another program (uses the library) | calls parse() | handled by parse',
            'Another program (uses the library) | uses Calendar | handled by Calendar',
            'Developer (sets it up) | npm install tiny-dates | handled by package.json',
        ], $this->usageRows($usage));
        // format() is defined in its own file, not in the entry that re-exports it.
        $this->assertSame('src/format.ts', collect($usage['meta']['evidence'])->firstWhere('to_label', 'calls format()')['examples'][1]['from']);
    }

    public function test_a_shell_tool_shows_its_documented_subcommands_and_has_no_class_diagram(): void
    {
        $repository = $this->analyzeFixture('usage-shell-cli', 'tool');

        $this->assertSame([
            'Command-line user | tool install 16 | handled by tool',
            'Command-line user | tool use 16 | handled by tool',
            'Command-line user | tool help | handled by tool',
        ], $this->usageRows(app(UsageDiagramBuilder::class)->build($repository)));
        $this->assertSame([], app(ClassDiagramBuilder::class)->build($repository));
    }

    private function analyzeFixture(string $fixture, string $name): Repository
    {
        $repository = Repository::factory()->ready()->create(['name' => $name]);
        File::copyDirectory(base_path("tests/Fixtures/{$fixture}"), $repository->clonePath());
        $this->commitEverything($repository->clonePath());
        app(RepositoryAnalyzer::class)->analyze($repository);

        return $repository->fresh();
    }

    /**
     * Each action of a usage diagram as "actor | action | verb".
     *
     * @param  array<string, mixed>|null  $usage
     * @return list<string>
     */
    private function usageRows(?array $usage): array
    {
        $this->assertNotNull($usage);

        return array_map(fn (array $row): string => "{$row['from_label']} | {$row['to_label']} | {$row['verb']}", $usage['meta']['evidence']);
    }
}
