<?php

namespace Tests\Feature\Diagrams;

use App\Diagrams\ClassDiagramBuilder;
use App\Models\ClassRelation;
use App\Models\CodeSymbol;
use App\Models\Module;
use App\Models\Repository;
use App\Models\RepositoryFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * How ClassDiagramBuilder chooses what to draw in a code with more classes than one picture holds: a helper that
 * almost every class uses is left out (and named), at most MAX_CLASSES boxes, a family picture for a base class.
 */
class ClassDiagramBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_helper_used_almost_everywhere_is_named_instead_of_drawn(): void
    {
        $repository = Repository::factory()->ready()->create();
        $module = Module::factory()->for($repository)->create(['path' => 'src', 'name' => 'src']);

        $this->addClass($repository, $module, 'Log');
        $this->addClass($repository, $module, 'Page');

        for ($number = 1; $number <= 20; $number++) {
            $file = $this->addClass($repository, $module, "Screen{$number}");
            $this->relate($file, "Screen{$number}", 'uses', 'Log');
            $this->relate($file, "Screen{$number}", 'extends', 'Page');

            if ($number > 1) {
                $this->relate($file, "Screen{$number}", 'creates', 'Screen'.($number - 1));
            }
        }

        $diagrams = app(ClassDiagramBuilder::class)->build($repository);
        $core = $diagrams[0];
        $names = array_column($core['meta']['classes'], 'name');

        $this->assertSame('core', $core['key']);
        $this->assertNotContains('Log', $names);
        $this->assertStringContainsString('Left out because almost every class uses them: Log.', $core['meta']['caption']);
        $this->assertLessThanOrEqual(ClassDiagramBuilder::MAX_CLASSES, count($names));
        $this->assertContains('Page', $names);
        $this->assertSame('family:Page', $diagrams[1]['key']);
        $this->assertSame('Built on Page', $diagrams[1]['meta']['title']);
    }

    private function addClass(Repository $repository, Module $module, string $name): RepositoryFile
    {
        $file = RepositoryFile::factory()->for($repository)->create(['module_id' => $module->id, 'path' => "src/{$name}.cs", 'language' => 'C#']);
        CodeSymbol::factory()->for($file)->create(['repository_id' => $repository->id, 'kind' => 'class', 'name' => $name, 'start_line' => 3, 'end_line' => 40]);

        return $file;
    }

    private function relate(RepositoryFile $file, string $class, string $kind, string $name): void
    {
        ClassRelation::factory()->for($file)->create(['repository_id' => $file->repository_id, 'class_name' => $class, 'kind' => $kind, 'name' => $name, 'line' => 5]);
    }
}
