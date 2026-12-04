<?php

namespace App\Analysis;

use App\Models\ClassRelation;
use App\Models\CodeSymbol;
use App\Models\FileImport;
use App\Models\Repository;

/**
 * How the classes of a repository fit together: the class_relations rows written by the analyzer
 * ("TaskService creates TaskItem" at a line) with every name resolved to a class of the repository.
 *
 * A name is resolved like a reader of the code would: among the classes of the same language family with that
 * name, the one in the same file, then one in a file the source file imports, then one in the same module, then
 * one in the same folder; a name that stays ambiguous, or that no class of the repository has (a library type,
 * a variable), is not resolved, so nothing is guessed. Bases that are not in the repository (`extends Controller`,
 * `: Form`) are kept apart as "external bases": they say what kind of class it is.
 *
 * "inherits" (C#, Kotlin, Swift: `class A : B, C`) becomes "implements" when the base is an interface or a trait
 * (or, outside the repository, a C#-style name like IDisposable), and "extends" otherwise.
 */
final class ClassGraph
{
    /**
     * The kinds of symbols that are classes or play their part.
     */
    public const CLASS_KINDS = ['class', 'interface', 'trait', 'enum', 'struct', 'record', 'module'];

    /**
     * The strongest connection wins when one class names another several times.
     */
    public const STRENGTH = ['extends' => 5, 'implements' => 4, 'includes' => 3, 'creates' => 2, 'uses' => 1];

    /**
     * Languages whose classes can see each other.
     */
    private const FAMILIES = [
        'TypeScript' => 'js', 'JavaScript' => 'js', 'Kotlin' => 'jvm', 'Java' => 'jvm', 'C' => 'c', 'C++' => 'c',
    ];

    /**
     * The graph of one repository.
     *
     * @return array{
     *     classes: array<int, array{id: int, name: string, kind: string, file_id: int, path: string, language: string|null, module_id: int|null, start_line: int, end_line: int}>,
     *     relations: list<array{from: int, to: int, kind: string, file_id: int, path: string, line: int}>,
     *     methods: array<int, list<array{name: string, path: string, line: int}>>,
     *     external_bases: array<int, list<array{kind: string, name: string, path: string, line: int}>>
     * }
     */
    public function build(Repository $repository): array
    {
        // Plain rows rather than models: a big repository has thousands of classes and files.
        $classes = CodeSymbol::query()
            ->join('repository_files', 'repository_files.id', '=', 'code_symbols.repository_file_id')
            ->where('code_symbols.repository_id', $repository->id)
            ->whereIn('code_symbols.kind', self::CLASS_KINDS)
            ->orderBy('code_symbols.id')
            ->toBase()
            ->get(['code_symbols.id', 'code_symbols.name', 'code_symbols.kind', 'code_symbols.repository_file_id', 'code_symbols.start_line', 'code_symbols.end_line', 'repository_files.path', 'repository_files.language', 'repository_files.module_id'])
            ->mapWithKeys(fn (object $symbol): array => [(int) $symbol->id => [
                'id' => (int) $symbol->id,
                'name' => $symbol->name,
                'kind' => $symbol->kind,
                'file_id' => (int) $symbol->repository_file_id,
                'path' => $symbol->path,
                'language' => $symbol->language,
                'module_id' => $symbol->module_id === null ? null : (int) $symbol->module_id,
                'start_line' => (int) $symbol->start_line,
                'end_line' => (int) $symbol->end_line,
            ]])
            ->all();

        $graph = ['classes' => $classes, 'relations' => [], 'methods' => [], 'external_bases' => []];

        if ($classes === []) {
            return $graph;
        }

        $byName = [];
        foreach ($classes as $class) {
            $byName[$class['name']][] = $class['id'];
        }

        $files = $repository->files()->toBase()->get(['id', 'path', 'language', 'module_id'])->keyBy('id');
        $imported = [];
        foreach (FileImport::whereBelongsTo($repository)->whereNotNull('target_file_id')->toBase()->lazyById(2000, 'id') as $import) {
            $imported[$import->repository_file_id][$import->target_file_id] = true;
        }

        $strongest = [];

        foreach (ClassRelation::whereBelongsTo($repository)->toBase()->lazyById(2000, 'id') as $fact) {
            $file = $files->get($fact->repository_file_id);

            if ($file === null) {
                continue;
            }

            $context = ['file_id' => (int) $file->id, 'path' => $file->path, 'family' => self::family($file->language), 'module_id' => $file->module_id === null ? null : (int) $file->module_id, 'imports' => $imported[$file->id] ?? []];
            $owner = $this->resolve($fact->class_name, $context, $byName, $classes);

            if ($owner === null) {
                continue;
            }

            if ($fact->kind === 'method') {
                $graph['methods'][$owner][$fact->name] ??= ['name' => $fact->name, 'path' => $file->path, 'line' => (int) $fact->line];

                continue;
            }

            $target = $this->resolve($fact->name, $context, $byName, $classes);
            $isBase = in_array($fact->kind, ['extends', 'implements', 'inherits', 'includes'], true);

            if ($target === null || $target === $owner) {
                $isKnownHere = array_filter($byName[$fact->name] ?? [], fn (int $id): bool => self::family($classes[$id]['language']) === $context['family']) !== [];

                if ($target === null && $isBase && ! $isKnownHere) {
                    $kind = $fact->kind === 'inherits' ? (preg_match('/\AI[A-Z]/', $fact->name) === 1 ? 'implements' : 'extends') : $fact->kind;
                    $graph['external_bases'][$owner][] = ['kind' => $kind, 'name' => $fact->name, 'path' => $file->path, 'line' => (int) $fact->line];
                }

                continue;
            }

            $kind = $fact->kind === 'inherits'
                ? (in_array($classes[$target]['kind'], ['interface', 'trait'], true) ? 'implements' : 'extends')
                : $fact->kind;
            $known = $strongest[$owner][$target] ?? null;

            if ($known === null || self::STRENGTH[$kind] > self::STRENGTH[$known['kind']]) {
                $strongest[$owner][$target] = ['from' => $owner, 'to' => $target, 'kind' => $kind, 'file_id' => (int) $file->id, 'path' => $file->path, 'line' => (int) $fact->line];
            }
        }

        foreach ($strongest as $targets) {
            array_push($graph['relations'], ...array_values($targets));
        }

        $graph['methods'] = array_map(array_values(...), $graph['methods']);

        return $graph;
    }

    /**
     * The class a name points to, seen from a file; null when no class of the repository has it, or when the
     * choice stays ambiguous.
     *
     * @param  array{file_id: int, path: string, family: string, module_id: int|null, imports: array<int, true>}  $context
     * @param  array<string, list<int>>  $byName
     * @param  array<int, array<string, mixed>>  $classes
     */
    private function resolve(string $name, array $context, array $byName, array $classes): ?int
    {
        $candidates = array_values(array_filter(
            $byName[$name] ?? [],
            fn (int $id): bool => self::family($classes[$id]['language']) === $context['family'],
        ));

        if (count($candidates) <= 1) {
            return $candidates[0] ?? null;
        }

        $folder = dirname($context['path']);
        $preferences = [
            fn (array $class): bool => $class['file_id'] === $context['file_id'],
            fn (array $class): bool => isset($context['imports'][$class['file_id']]),
            fn (array $class): bool => $context['module_id'] !== null && $class['module_id'] === $context['module_id'],
            fn (array $class): bool => dirname($class['path']) === $folder,
        ];

        foreach ($preferences as $prefers) {
            $preferred = array_values(array_filter($candidates, fn (int $id): bool => $prefers($classes[$id])));

            if (count($preferred) === 1) {
                return $preferred[0];
            }

            if (count($preferred) > 1) {
                $candidates = $preferred;
            }
        }

        // One class declared in several pieces next to each other (a C# partial class in Form.cs and Form.Designer.cs,
        // a Swift extension): its biggest piece. Classes of the same name in different folders stay ambiguous.
        $folders = array_unique(array_map(fn (int $id): string => dirname($classes[$id]['path']), $candidates));

        if (count($folders) > 1) {
            return null;
        }

        usort($candidates, fn (int $a, int $b): int => ($classes[$b]['end_line'] - $classes[$b]['start_line']) <=> ($classes[$a]['end_line'] - $classes[$a]['start_line']));

        return $candidates[0];
    }

    /**
     * The family of a language: classes of the same family can use each other.
     */
    private static function family(?string $language): string
    {
        return self::FAMILIES[$language] ?? (string) $language;
    }
}
