<?php

namespace Tests\Feature\Analysis;

use App\Analysis\ClassGraph;
use App\Analysis\RepositoryAnalyzer;
use App\Models\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\RunsGit;
use Tests\TestCase;

/**
 * The real analysis of the languages added for the class and usage diagrams (C#, C, C++, Ruby, Kotlin, Dart,
 * Swift): their symbols, their imports resolved to files, and how their classes fit together (class_relations,
 * resolved by ClassGraph). Every test is skipped when the analyzer is not installed (analyzer/.venv).
 */
class ClassRelationsAnalysisTest extends TestCase
{
    use RefreshDatabase;
    use RunsGit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessAnalyzerIsInstalled();
    }

    public function test_csharp_symbols_and_namespace_imports_point_to_the_files_that_declare_the_used_types(): void
    {
        $repository = $this->analyzeFixture('analyzer-csharp-project');

        $this->assertSame([['class', 'TaskService', 5, 22], ['method', 'TaskService', 9, 12], ['method', 'Create', 14, 19], ['method', 'Forget', 21, 21]], $this->symbolsOf($repository, 'src/Services/TaskService.cs'));
        $this->assertSame([['interface', 'ITaskRepository', 3, 7], ['method', 'Find', 5, 5], ['method', 'Add', 6, 6]], $this->symbolsOf($repository, 'src/Models/ITaskRepository.cs'));
        $this->assertSame([
            ['Microsoft.AspNetCore.Mvc', null, true],
            ['TaskBoard.Services', 'src/Services/TaskService.cs', false],
        ], $this->importsOf($repository, 'src/Controllers/TasksController.cs'));
        // One `using` line, two files of that namespace that the service really uses.
        $this->assertSame([
            ['TaskBoard.Models', 'src/Models/ITaskRepository.cs', false],
            ['TaskBoard.Models', 'src/Models/TaskItem.cs', false],
        ], $this->importsOf($repository, 'src/Services/TaskService.cs'));
    }

    public function test_csharp_classes_are_connected_with_the_right_verbs(): void
    {
        $repository = $this->analyzeFixture('analyzer-csharp-project');

        $this->assertEqualsCanonicalizing([
            'TasksController uses TaskService',
            'TaskRepository implements ITaskRepository',
            'TaskRepository uses TaskItem',
            'ITaskRepository uses TaskItem',
            'TaskService creates TaskItem',
            'TaskService uses ITaskRepository',
        ], $this->relationsOf($repository));

        $graph = app(ClassGraph::class)->build($repository);
        $controller = collect($graph['classes'])->firstWhere('name', 'TasksController')['id'];
        $service = collect($graph['classes'])->firstWhere('name', 'TaskService')['id'];

        $this->assertSame([['kind' => 'extends', 'name' => 'ControllerBase', 'path' => 'src/Controllers/TasksController.cs', 'line' => 8]], $graph['external_bases'][$controller]);
        // Public methods only: the constructor and the private Forget() are left out.
        $this->assertSame(['Create'], array_column($graph['methods'][$service], 'name'));
    }

    public function test_c_cpp_ruby_kotlin_dart_and_swift_symbols_and_imports(): void
    {
        $repository = $this->analyzeFixture('analyzer-polyglot-project');

        $this->assertSame([['struct', 'node', 4, 7], ['function', 'length', 9, 11]], $this->symbolsOf($repository, 'c/list.c'));
        $this->assertSame([['struct', 'point_t', 1, 4]], $this->symbolsOf($repository, 'c/include/geo/point.h'));
        $this->assertSame([['geo/point.h', 'c/include/geo/point.h', false], ['stdio.h', null, true]], $this->importsOf($repository, 'c/list.c'));
        $this->assertSame([['method', 'load', 3, 5]], $this->symbolsOf($repository, 'cpp/src/store.cpp'));
        $this->assertSame([['store.h', 'cpp/src/store.h', false]], $this->importsOf($repository, 'cpp/src/store.cpp'));
        $this->assertSame([['module', 'Shop', 4, 16], ['class', 'Cart', 5, 15], ['method', 'add', 8, 10], ['method', 'forget', 14, 14]], $this->symbolsOf($repository, 'ruby/lib/shop/cart.rb'));
        $this->assertSame([['item', 'ruby/lib/shop/item.rb', false], ['json', null, true]], $this->importsOf($repository, 'ruby/lib/shop/cart.rb'));
        $this->assertSame([['class', 'User', 3, 3], ['interface', 'UserStore', 5, 7], ['method', 'find', 6, 6]], $this->symbolsOf($repository, 'kotlin/src/com/acme/model/User.kt'));
        $this->assertSame([
            ['com.acme.model.User', 'kotlin/src/com/acme/model/User.kt', false],
            ['com.acme.model.*', 'kotlin/src/com/acme/model/User.kt', false],
        ], $this->importsOf($repository, 'kotlin/src/com/acme/app/UserService.kt'));
        $this->assertSame([['package:shelf_app/src/model.dart', 'dart/lib/src/model.dart', false], ['dart:io', null, true]], $this->importsOf($repository, 'dart/lib/app.dart'));
        $this->assertSame([['interface', 'Loading', 3, 5], ['struct', 'Item', 7, 9], ['class', 'Store', 11, 14], ['method', 'load', 12, 12], ['method', 'forget', 13, 13]], $this->symbolsOf($repository, 'swift/Sources/Store/Store.swift'));

        $languages = $repository->files()->pluck('language', 'path');
        $this->assertSame(['C++', 'Dart', 'Kotlin', 'Ruby', 'Swift'], $languages->only(['cpp/src/store.cpp', 'dart/lib/app.dart', 'kotlin/src/com/acme/app/UserService.kt', 'ruby/lib/shop/cart.rb', 'swift/Sources/Store/Store.swift'])->sort()->values()->all());
    }

    public function test_class_relations_of_every_new_language_and_of_code_outside_the_class_body(): void
    {
        $repository = $this->analyzeFixture('analyzer-polyglot-project');

        $this->assertEqualsCanonicalizing([
            'node uses point_t',
            'Store extends Base',
            'Store uses Item',
            'Cart creates Item',
            'UserService implements UserStore',
            'UserService creates User',
            'UserStore uses User',
            'Repo uses Item',
            'MemoryRepo implements Repo',
            'MemoryRepo creates Item',
            'Loading uses Item',
            'Store implements Loading',
            'Store creates Item',
        ], $this->relationsOf($repository));

        $graph = app(ClassGraph::class)->build($repository);
        $cppStore = collect($graph['classes'])->first(fn (array $class): bool => $class['name'] === 'Store' && $class['language'] !== 'Swift')['id'];
        $cart = collect($graph['classes'])->firstWhere('name', 'Cart')['id'];

        // The C++ method is defined in store.cpp, its class in store.h: the private forget() is left out.
        $this->assertSame(['load'], array_column($graph['methods'][$cppStore], 'name'));
        $this->assertSame(['add'], array_column($graph['methods'][$cart], 'name'));
        $this->assertSame(['extends Base', 'includes Enumerable'], array_map(fn (array $base): string => "{$base['kind']} {$base['name']}", $graph['external_bases'][$cart]));
    }

    public function test_php_classes_get_relations_too_and_a_class_used_without_an_import_links_the_files(): void
    {
        $repository = $this->analyzeFixture('analyzer-project');

        $this->assertContains('ProductController creates Product', $this->relationsOf($repository));
        $this->assertContains('ProductController creates Category', $this->relationsOf($repository));
        $this->assertContains('ProductController uses Money', $this->relationsOf($repository));

        $polyglot = $this->analyzeFixture('analyzer-polyglot-project');
        $files = $polyglot->files()->pluck('id', 'path');

        // store.cpp includes only store.h, but its Store::load() names Item, declared in item.h: the files are linked.
        $this->assertSame(
            [[$files['cpp/src/item.h'], 4]],
            $polyglot->codeLinks()->where('kind', 'reference')->where('repository_file_id', $files['cpp/src/store.cpp'])->get()
                ->map(fn ($link) => [$link->target_file_id, $link->line])->all(),
        );
    }

    private function analyzeFixture(string $fixture): Repository
    {
        $repository = Repository::factory()->ready()->create();
        File::copyDirectory(base_path("tests/Fixtures/{$fixture}"), $repository->clonePath());
        $this->commitEverything($repository->clonePath());

        app(RepositoryAnalyzer::class)->analyze($repository);

        return $repository;
    }

    /**
     * The resolved relations between classes of the repository, as sentences.
     *
     * @return list<string>
     */
    private function relationsOf(Repository $repository): array
    {
        $graph = app(ClassGraph::class)->build($repository);

        return array_map(
            fn (array $relation): string => "{$graph['classes'][$relation['from']]['name']} {$relation['kind']} {$graph['classes'][$relation['to']]['name']}",
            $graph['relations'],
        );
    }

    /**
     * @return list<array{string, string, int, int}>
     */
    private function symbolsOf(Repository $repository, string $path): array
    {
        return $repository->files()->firstWhere('path', $path)->symbols()->orderBy('id')->get()
            ->map(fn ($symbol) => [$symbol->kind, $symbol->name, $symbol->start_line, $symbol->end_line])
            ->all();
    }

    /**
     * @return list<array{string, string|null, bool}>
     */
    private function importsOf(Repository $repository, string $path): array
    {
        return $repository->files()->firstWhere('path', $path)->imports()->with('targetFile')->orderBy('id')->get()
            ->map(fn ($import) => [$import->target, $import->targetFile?->path, $import->is_external])
            ->all();
    }
}
