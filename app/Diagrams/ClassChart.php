<?php

namespace App\Diagrams;

/**
 * Writes a Mermaid class diagram: boxes for classes (with a stereotype like «interface» and a few public
 * methods), grouped by module, and the arrows between them with their verb. Like Flowchart, it only writes
 * text: what to draw is decided by ClassDiagramBuilder.
 *
 * Every id is ours ("c1", "x1"), so a class name from the repository only ever appears inside a quoted label.
 */
final class ClassChart
{
    /**
     * How each kind of relation is drawn (UML): a hollow triangle for inheritance, dotted for a contract,
     * a plain arrow for "creates" and a dotted one for "uses".
     */
    public const ARROWS = [
        'extends' => '--|>',
        'implements' => '..|>',
        'includes' => '..|>',
        'creates' => '-->',
        'uses' => '..>',
    ];

    /**
     * The look of a class that is not in the repository (a framework base class).
     */
    private const EXTERNAL_STYLE = 'fill:none,stroke-dasharray:4 3';

    /**
     * id => [label, stereotype, methods, group].
     *
     * @var array<string, array{string, string|null, list<string>, string|null}>
     */
    private array $classes = [];

    /**
     * @var list<array{string, string, string}>
     */
    private array $relations = [];

    /**
     * The ids of the classes outside the repository.
     *
     * @var list<string>
     */
    private array $external = [];

    /**
     * A class box. $group is the module it is drawn in (null: outside every group).
     *
     * @param  list<string>  $methods
     */
    public function addClass(string $id, string $label, ?string $stereotype = null, array $methods = [], ?string $group = null): self
    {
        $this->classes[$id] = [$label, $stereotype, $methods, $group];

        return $this;
    }

    /**
     * A class that is not part of the repository, drawn dashed (for example the framework's Controller).
     */
    public function addExternal(string $id, string $label): self
    {
        $this->classes[$id] = [$label, null, [], null];
        $this->external[] = $id;

        return $this;
    }

    /**
     * An arrow "from kind to", for example c1 creates c2.
     */
    public function relation(string $from, string $to, string $kind): self
    {
        $this->relations[] = [$from, $to, $kind];

        return $this;
    }

    /**
     * Whether the diagram says something: two classes and an arrow between them.
     */
    public function saysSomething(): bool
    {
        return count($this->classes) >= 2 && $this->relations !== [];
    }

    /**
     * The Mermaid code.
     */
    public function toMermaid(): string
    {
        $lines = ['---', 'config:', '  layout: elk', '  class:', '    hideEmptyMembersBox: true', '---', 'classDiagram', '  direction LR'];
        $groups = [];

        foreach ($this->classes as $id => [$label, , , $group]) {
            $groups[$group ?? ''][] = "class {$id}[\"".MermaidText::escape($label).'"]';
        }

        // Groups only help when there are at least two of them.
        $isGrouped = count(array_filter(array_keys($groups), fn (string|int $group): bool => $group !== '')) >= 2;

        foreach ($groups as $group => $statements) {
            if ($isGrouped && $group !== '') {
                $lines[] = '  namespace `'.self::groupName((string) $group).'` {';
                array_push($lines, ...array_map(fn (string $statement): string => "    {$statement}", $statements));
                $lines[] = '  }';
            } else {
                array_push($lines, ...array_map(fn (string $statement): string => "  {$statement}", $statements));
            }
        }

        foreach ($this->classes as $id => [, $stereotype, $methods]) {
            if ($stereotype !== null) {
                $lines[] = "  <<{$stereotype}>> {$id}";
            }

            // Only plain names: a Ruby `empty?` or an operator would break the line.
            foreach (array_filter($methods, fn (string $method): bool => preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $method) === 1) as $method) {
                $lines[] = "  {$id} : +{$method}()";
            }
        }

        foreach ($this->relations as [$from, $to, $kind]) {
            $lines[] = "  {$from} ".self::ARROWS[$kind]." {$to} : {$kind}";
        }

        foreach ($this->external as $id) {
            $lines[] = "  style {$id} ".self::EXTERNAL_STYLE;
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * A module path as a group title: Mermaid reads it between backticks, so those are removed.
     */
    private static function groupName(string $group): string
    {
        return trim(str_replace(['`', '{', '}', "\n"], '', $group)) ?: '/';
    }
}
