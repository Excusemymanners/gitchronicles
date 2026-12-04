<?php

namespace App\Diagrams;

use App\Analysis\ClassGraph;
use App\Analysis\ModuleGrouper;
use App\Enums\DiagramType;
use App\Models\Module;
use App\Models\Repository;

/**
 * The "Classes" view: the classes that matter most and how they fit together, as Mermaid class diagrams, from
 * the resolved class graph (ClassGraph) of the application's code (no tests, configuration or examples).
 *
 * A class matters by how central it is: how many other classes it is connected with, in either direction. A class
 * many others use (a model, a base class) and one that puts many together (a main window, a controller, the
 * program's entry) both come first; a helper almost every class uses is named, not drawn (usedEverywhere()).
 * Instead of one picture with every class, a few focused ones:
 *
 * 1. "core": the most central classes of the whole code (at most MAX_CLASSES);
 * 2. one per important module (the modules with the most central classes): its classes and the classes of other
 *    modules they work with;
 * 3. one per family: an interface or base class of the repository with at least FAMILY_SIZE classes built on it.
 *
 * A picture whose classes are all in an earlier one is not drawn again. Every class box and every arrow has its
 * place in the code (file and line) in meta["classes"] and meta["evidence"], shown under the diagram.
 */
final class ClassDiagramBuilder
{
    /**
     * At most this many classes in one picture (more is a hairball).
     */
    public const MAX_CLASSES = 15;

    /**
     * At most this many arrows in one picture: the strongest ones (extends, implements, creates, then uses).
     */
    public const MAX_ARROWS = 24;

    /**
     * At most this many pictures in all.
     */
    public const MAX_DIAGRAMS = 5;

    /**
     * A module gets its own picture with at least this many connected classes.
     */
    public const MODULE_SIZE = 3;

    /**
     * A base class or interface gets its own picture with at least this many classes built on it.
     */
    public const FAMILY_SIZE = 3;

    /**
     * At most this many public methods are written in a class box.
     */
    public const MAX_METHODS = 4;

    /**
     * At most this many framework base classes (not in the repository) are drawn in one picture.
     */
    public const MAX_EXTERNAL_BASES = 4;

    /**
     * A class used by at least this share of the connected classes (and by at least EVERYWHERE_MIN_USERS) is a
     * helper used almost everywhere (usedEverywhere()).
     */
    public const EVERYWHERE_SHARE = 0.25;

    public const EVERYWHERE_MIN_USERS = 6;

    /**
     * Data-shape interfaces are left out only when at least this many other classes are connected.
     */
    public const MIN_REAL_CLASSES = 6;

    /**
     * The stereotype written above the class name, by kind (a plain class has none).
     */
    private const STEREOTYPES = [
        'interface' => 'interface', 'trait' => 'trait', 'enum' => 'enumeration', 'struct' => 'struct',
        'record' => 'record', 'module' => 'module',
    ];

    /**
     * Create the builder.
     */
    public function __construct(
        private ClassGraph $classGraph,
        private CodeOverview $overview,
    ) {}

    /**
     * The class diagrams of a repository (none when its code has no two connected classes).
     *
     * @return list<array{type: DiagramType, key: string, mermaid: string, meta: array<string, mixed>}>
     */
    public function build(Repository $repository): array
    {
        $graph = $this->classGraph->build($repository);
        $modules = $this->codeModules($repository);
        $classes = array_filter($graph['classes'], fn (array $class): bool => isset($modules[$class['module_id']]));
        $relations = array_values(array_filter($graph['relations'], fn (array $relation): bool => isset($classes[$relation['from']], $classes[$relation['to']])));

        if ($relations === []) {
            return [];
        }

        $everywhere = $this->usedEverywhere($this->centrality($classes, $relations), $relations);
        $relations = array_values(array_filter($relations, fn (array $relation): bool => ! in_array($relation['from'], $everywhere, true) && ! in_array($relation['to'], $everywhere, true)));
        $score = $this->centrality($classes, $relations);
        $connected = $this->withoutDataShapes(array_keys($score), $classes, $relations);
        $plans = [];

        $core = $this->connectedSelection($connected, $relations, self::MAX_CLASSES);
        $plans[] = [
            'key' => 'core',
            'classes' => $core,
            'title' => count($connected) <= self::MAX_CLASSES ? 'How the classes fit together' : 'The core classes',
            'question' => 'Which classes matter most, and how do they work together?',
            'caption' => (count($connected) <= self::MAX_CLASSES
                ? 'All '.count($connected).' classes that work with another class, and how they are connected.'
                : 'The '.count($core).' most connected of the '.count($connected).' classes that work with another class: the ones many others use come first.')
                .($everywhere === [] ? '' : ' Left out because almost every class uses them: '.implode(', ', array_map(fn (int $id): string => $classes[$id]['name'], $everywhere)).'.'),
        ];

        foreach ($this->importantModules($classes, array_intersect_key($score, array_flip($connected)), $modules) as $moduleId => $moduleClasses) {
            $chosen = $this->connectedSelection($moduleClasses, $relations, self::MAX_CLASSES - 4);
            $neighbours = $this->neighbours($chosen, array_values(array_filter($relations, fn (array $relation): bool => isset($score[$relation['from']], $score[$relation['to']]))), $score, 4);
            $plans[] = [
                'key' => 'module:'.$modules[$moduleId],
                'classes' => [...$chosen, ...$neighbours],
                'title' => 'Classes in '.$modules[$moduleId],
                'question' => 'How do the classes of '.$modules[$moduleId].' fit together, and what do they work with?',
                'caption' => count($moduleClasses) > count($chosen)
                    ? 'The '.count($chosen).' most connected of the '.count($moduleClasses).' classes of this module, with the classes of other modules they work with.'
                    : 'The classes of this module, with the classes of other modules they work with.',
            ];
        }

        foreach ($this->families($classes, $relations, $score) as $baseId => $members) {
            $plans[] = [
                'key' => 'family:'.$classes[$baseId]['name'],
                'classes' => [$baseId, ...array_slice($members, 0, self::MAX_CLASSES - 1)],
                'title' => 'Built on '.$classes[$baseId]['name'],
                'question' => 'Which classes are built on '.$classes[$baseId]['name'].', and what do they share?',
                'caption' => count($members).' classes extend or implement '.$classes[$baseId]['name'].': they can be used in its place.',
            ];
        }

        $diagrams = [];
        $drawnSets = [];

        foreach ($plans as $plan) {
            $set = array_unique($plan['classes']);
            sort($set);

            if (count($diagrams) >= self::MAX_DIAGRAMS || $this->isInside($set, $drawnSets)) {
                continue;
            }

            $diagram = $this->diagram($repository, $plan, $graph, $classes, $relations, $modules, $score);

            if ($diagram !== null) {
                $diagrams[] = $diagram;
                $drawnSets[] = $set;
            }
        }

        return $diagrams;
    }

    /**
     * The modules whose classes are drawn: the application's modules, or the root folder when all the code is
     * there (a small tool or library).
     *
     * @return array<int, string> module id => path
     */
    private function codeModules(Repository $repository): array
    {
        [$modules] = $this->overview->applicationModules($repository);

        if ($modules->isEmpty()) {
            $modules = $repository->modules()->where('path', ModuleGrouper::ROOT_MODULE)->get();
        }

        return $modules->mapWithKeys(fn (Module $module): array => [$module->id => $module->path])->all();
    }

    /**
     * How central each connected class is (the number of classes it is connected with), the most central first
     * (then the bigger, then by name).
     *
     * @param  array<int, array<string, mixed>>  $classes
     * @param  list<array{from: int, to: int, kind: string}>  $relations
     * @return array<int, int> class id => score
     */
    private function centrality(array $classes, array $relations): array
    {
        $score = [];

        $neighbours = [];

        foreach ($relations as $relation) {
            $neighbours[$relation['to']][$relation['from']] = true;
            $neighbours[$relation['from']][$relation['to']] = true;
        }

        $score = array_map(count(...), $neighbours);

        uksort($score, fn (int $a, int $b): int => [$score[$b], $classes[$b]['end_line'] - $classes[$b]['start_line'], $classes[$a]['name']]
            <=> [$score[$a], $classes[$a]['end_line'] - $classes[$a]['start_line'], $classes[$b]['name']]);

        return $score;
    }

    /**
     * Without the interfaces no class implements, when the code has enough real classes: in TypeScript most
     * interfaces only describe the shape of some data (the props of a component, a state), and a picture of them
     * says less about how the code is built than its classes and the contracts they implement.
     *
     * @param  list<int>  $ranked
     * @param  array<int, array<string, mixed>>  $classes
     * @param  list<array{from: int, to: int, kind: string}>  $relations
     * @return list<int>
     */
    private function withoutDataShapes(array $ranked, array $classes, array $relations): array
    {
        $implemented = [];

        foreach ($relations as $relation) {
            if (in_array($relation['kind'], ['extends', 'implements'], true)) {
                $implemented[$relation['to']] = true;
            }
        }

        $isShape = fn (int $id): bool => $classes[$id]['kind'] === 'interface' && ! isset($implemented[$id]);
        $others = array_values(array_filter($ranked, fn (int $id): bool => ! $isShape($id)));

        return count($others) >= self::MIN_REAL_CLASSES ? $others : $ranked;
    }

    /**
     * The most central classes that make one connected picture: start from the most central class, then keep adding
     * the most central class connected to the ones chosen; only when nothing more is connected, start again from the
     * most central class left. (The 15 most central classes of a big code are often not connected to each other.)
     *
     * @param  list<int>  $candidates  the most central first
     * @param  list<array{from: int, to: int}>  $relations
     * @return list<int>
     */
    private function connectedSelection(array $candidates, array $relations, int $limit): array
    {
        $rank = array_flip($candidates);
        $neighbours = [];

        foreach ($relations as $relation) {
            $neighbours[$relation['from']][$relation['to']] = true;
            $neighbours[$relation['to']][$relation['from']] = true;
        }

        $chosen = [];
        $frontier = [];

        while (count($chosen) < $limit) {
            $next = null;

            foreach (array_keys($frontier) as $id) {
                if (! isset($chosen[$id]) && isset($rank[$id]) && ($next === null || $rank[$id] < $rank[$next])) {
                    $next = $id;
                }
            }

            $next ??= collect($candidates)->first(fn (int $id): bool => ! isset($chosen[$id]));

            if ($next === null) {
                break;
            }

            $chosen[$next] = true;
            $frontier += $neighbours[$next] ?? [];
        }

        return array_keys($chosen);
    }

    /**
     * The helpers almost every class uses (a logger, the theme, the translations, the app's settings): drawn in
     * every picture they would pull an arrow from every box, so they are left out and named in the caption. Only in
     * a code with more classes than one picture holds; a base class or interface is never one of them.
     *
     * @param  array<int, int>  $score
     * @param  list<array{from: int, to: int, kind: string}>  $relations
     * @return list<int>
     */
    private function usedEverywhere(array $score, array $relations): array
    {
        if (count($score) <= self::MAX_CLASSES) {
            return [];
        }

        $users = [];
        $isBase = [];

        foreach ($relations as $relation) {
            $users[$relation['to']][$relation['from']] = true;
            $isBase[$relation['to']] = ($isBase[$relation['to']] ?? false) || in_array($relation['kind'], ['extends', 'implements', 'includes'], true);
        }

        $threshold = max(self::EVERYWHERE_MIN_USERS, (int) ceil(count($score) * self::EVERYWHERE_SHARE));

        return array_values(array_filter(array_keys($score), fn (int $id): bool => count($users[$id] ?? []) >= $threshold && ! ($isBase[$id] ?? false)));
    }

    /**
     * The modules worth a picture of their own: at least MODULE_SIZE connected classes, the most central first.
     * Only when the code has more than one such module (otherwise the core picture already shows it).
     *
     * @param  array<int, array<string, mixed>>  $classes
     * @param  array<int, int>  $score
     * @param  array<int, string>  $modules
     * @return array<int, list<int>> module id => its connected classes, most central first
     */
    private function importantModules(array $classes, array $score, array $modules): array
    {
        $byModule = [];

        foreach (array_keys($score) as $id) {
            $byModule[$classes[$id]['module_id']][] = $id;
        }

        $byModule = array_filter($byModule, fn (array $ids): bool => count($ids) >= self::MODULE_SIZE);

        if (count($byModule) < 2) {
            return [];
        }

        uksort($byModule, fn (int $a, int $b): int => [array_sum(array_map(fn (int $id): int => $score[$id], $byModule[$b])), $modules[$a]]
            <=> [array_sum(array_map(fn (int $id): int => $score[$id], $byModule[$a])), $modules[$b]]);

        return array_slice($byModule, 0, self::MAX_DIAGRAMS - 1, true);
    }

    /**
     * The classes outside a set that work most with it (most arrows to or from the set).
     *
     * @param  list<int>  $chosen
     * @param  list<array{from: int, to: int}>  $relations
     * @param  array<int, int>  $score
     * @return list<int>
     */
    private function neighbours(array $chosen, array $relations, array $score, int $limit): array
    {
        $inside = array_flip($chosen);
        $count = [];

        foreach ($relations as $relation) {
            if (isset($inside[$relation['from']]) && ! isset($inside[$relation['to']])) {
                $count[$relation['to']] = ($count[$relation['to']] ?? 0) + 1;
            } elseif (isset($inside[$relation['to']]) && ! isset($inside[$relation['from']])) {
                $count[$relation['from']] = ($count[$relation['from']] ?? 0) + 1;
            }
        }

        uksort($count, fn (int $a, int $b): int => [$count[$b], $score[$b] ?? 0, $a] <=> [$count[$a], $score[$a] ?? 0, $b]);

        return array_slice(array_keys($count), 0, $limit);
    }

    /**
     * The base classes and interfaces of the repository with at least FAMILY_SIZE classes built on them.
     *
     * @param  array<int, array<string, mixed>>  $classes
     * @param  list<array{from: int, to: int, kind: string}>  $relations
     * @param  array<int, int>  $score
     * @return array<int, list<int>> base id => the classes that extend or implement it
     */
    private function families(array $classes, array $relations, array $score): array
    {
        $members = [];

        foreach ($relations as $relation) {
            if (in_array($relation['kind'], ['extends', 'implements', 'includes'], true)) {
                $members[$relation['to']][] = $relation['from'];
            }
        }

        $members = array_filter($members, fn (array $ids): bool => count($ids) >= self::FAMILY_SIZE);
        uksort($members, fn (int $a, int $b): int => [count($members[$b]), $classes[$a]['name']] <=> [count($members[$a]), $classes[$b]['name']]);

        return array_map(function (array $ids) use ($score): array {
            usort($ids, fn (int $a, int $b): int => ($score[$b] ?? 0) <=> ($score[$a] ?? 0));

            return $ids;
        }, $members);
    }

    /**
     * Whether a set of classes is already drawn whole in one of the pictures before.
     *
     * @param  list<int>  $set
     * @param  list<list<int>>  $drawnSets
     */
    private function isInside(array $set, array $drawnSets): bool
    {
        foreach ($drawnSets as $drawn) {
            if (array_diff($set, $drawn) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * One picture: the classes of the plan that are connected to another one of them, at most MAX_ARROWS arrows
     * (the strongest), the framework base classes they extend, and the evidence of every box and arrow.
     *
     * @param  array{key: string, classes: list<int>, title: string, question: string, caption: string}  $plan
     * @param  array<string, mixed>  $graph
     * @param  array<int, array<string, mixed>>  $classes
     * @param  list<array{from: int, to: int, kind: string, path: string, line: int}>  $relations
     * @param  array<int, string>  $modules
     * @param  array<int, int>  $score
     * @return array{type: DiagramType, key: string, mermaid: string, meta: array<string, mixed>}|null
     */
    private function diagram(Repository $repository, array $plan, array $graph, array $classes, array $relations, array $modules, array $score): ?array
    {
        $inside = array_flip($plan['classes']);
        $arrows = array_values(array_filter($relations, fn (array $relation): bool => isset($inside[$relation['from']], $inside[$relation['to']])));
        usort($arrows, fn (array $a, array $b): int => [ClassGraph::STRENGTH[$b['kind']], ($score[$a['to']] ?? 0) * -1, $a['path'], $a['line']]
            <=> [ClassGraph::STRENGTH[$a['kind']], ($score[$b['to']] ?? 0) * -1, $b['path'], $b['line']]);
        $arrows = array_slice($arrows, 0, self::MAX_ARROWS);

        $drawn = [];
        foreach ($arrows as $arrow) {
            $drawn[$arrow['from']] = true;
            $drawn[$arrow['to']] = true;
        }

        if (count($drawn) < 2) {
            return null;
        }

        $order = array_values(array_filter($plan['classes'], fn (int $id): bool => isset($drawn[$id])));
        $ids = array_combine($order, array_map(fn (int $index): string => 'c'.($index + 1), array_keys($order)));
        $chart = new ClassChart;
        $lines = new SourceLines($repository);
        $classList = [];

        // Two classes of one name in the picture (a database model and an API schema both called Chat) get their file.
        $names = array_count_values(array_map(fn (int $id): string => $classes[$id]['name'], $order));
        $labels = [];

        foreach ($order as $id) {
            $class = $classes[$id];
            $methods = array_slice(array_column($graph['methods'][$id] ?? [], 'name'), 0, self::MAX_METHODS);
            $label = $labels[$id] = $names[$class['name']] > 1 ? $class['name'].' · '.basename($class['path']) : $class['name'];
            $chart->addClass($ids[$id], $label, self::STEREOTYPES[$class['kind']] ?? null, $methods, $modules[$class['module_id']] ?? null);
            $classList[] = [
                'id' => $ids[$id],
                'name' => $class['name'],
                'kind' => $class['kind'],
                'path' => $class['path'],
                'line' => $class['start_line'],
                'module' => $modules[$class['module_id']] ?? null,
                'methods' => array_column($graph['methods'][$id] ?? [], 'name'),
                'used_by' => count(array_filter($relations, fn (array $relation): bool => $relation['to'] === $id)),
            ];
        }

        $evidence = array_map(fn (array $arrow): array => [
            'from' => $ids[$arrow['from']],
            'to' => $ids[$arrow['to']],
            'from_label' => $labels[$arrow['from']],
            'to_label' => $labels[$arrow['to']],
            'verb' => $arrow['kind'],
            'examples' => [['from' => $arrow['path'], 'line' => $arrow['line'], 'excerpt' => $lines->line($arrow['path'], $arrow['line'])]],
        ], $arrows);

        foreach ($arrows as $arrow) {
            $chart->relation($ids[$arrow['from']], $ids[$arrow['to']], $arrow['kind']);
        }

        array_push($evidence, ...$this->externalBases($chart, $order, $ids, $graph, $classes, $lines));

        return [
            'type' => DiagramType::Classes,
            'key' => $plan['key'],
            'mermaid' => $chart->toMermaid(),
            'meta' => [
                'title' => $plan['title'],
                'question' => $plan['question'],
                'caption' => $plan['caption'],
                'reading' => 'Each box is a class with a few of its public methods; a dashed box is a class from a library or framework. '
                    .'A hollow triangle means "extends" (solid line) or "implements" (dotted); a plain arrow means "creates" and a dotted arrow "uses".',
                'classes' => $classList,
                'evidence' => $evidence,
            ],
        ];
    }

    /**
     * The framework classes the drawn classes extend (Controller, Form, Model, ...), most used first: one dashed
     * box each, so a reader sees at once which classes are controllers, windows or database models.
     *
     * @param  list<int>  $order
     * @param  array<int, string>  $ids
     * @param  array<string, mixed>  $graph
     * @param  array<int, array<string, mixed>>  $classes
     * @return list<array<string, mixed>>
     */
    private function externalBases(ClassChart $chart, array $order, array $ids, array $graph, array $classes, SourceLines $lines): array
    {
        $bases = [];

        foreach ($order as $id) {
            foreach ($graph['external_bases'][$id] ?? [] as $base) {
                if ($base['kind'] === 'extends') {
                    $bases[$base['name']][] = [$id, $base];
                }
            }
        }

        uasort($bases, fn (array $a, array $b): int => count($b) <=> count($a));
        $evidence = [];
        $number = 0;

        foreach (array_slice($bases, 0, self::MAX_EXTERNAL_BASES, true) as $name => $users) {
            $externalId = 'x'.(++$number);
            $chart->addExternal($externalId, (string) $name);

            foreach ($users as [$id, $base]) {
                $chart->relation($ids[$id], $externalId, 'extends');
                $evidence[] = [
                    'from' => $ids[$id],
                    'to' => $externalId,
                    'from_label' => $classes[$id]['name'],
                    'to_label' => (string) $name,
                    'verb' => 'extends',
                    'examples' => [['from' => $base['path'], 'line' => $base['line'], 'excerpt' => $lines->line($base['path'], $base['line'])]],
                ];
            }
        }

        return $evidence;
    }
}
