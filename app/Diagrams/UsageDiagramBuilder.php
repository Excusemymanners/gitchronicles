<?php

namespace App\Diagrams;

use App\Enums\DiagramType;
use App\Models\Repository;

/**
 * The "Usage" view: who uses the project, what they can do, and the code that answers, as a use-case style
 * flowchart drawn from left to right: the actors (UsageFacts::ACTORS), at most MAX_ACTIONS of their actions,
 * and the handlers (a controller method, a command class, a screen, a function, a script).
 *
 * The actions are taken in turn from every actor (a web app with 40 routes still shows its commands and its
 * schedule), in the order they are written in the code. Each action keeps its evidence: the line that declares
 * it (a route, a command signature, a README line) and the line of its handler.
 */
final class UsageDiagramBuilder
{
    /**
     * At most this many actions in the picture.
     */
    public const MAX_ACTIONS = 15;

    /**
     * The look of each kind of box (the same blues as the C4 views).
     */
    private const STYLES = [
        'actor' => 'fill:#08427b,stroke:#073b6f,color:#ffffff',
        'action' => 'fill:#e8f1fb,stroke:#2563eb,color:#0b1f44',
        'code' => 'fill:none,stroke:#59636e,stroke-dasharray:5 4',
    ];

    /**
     * Create the builder.
     */
    public function __construct(private UsageFacts $facts) {}

    /**
     * The usage diagram, or null when nothing in the repository shows how it is used.
     *
     * @return array{type: DiagramType, key: string, mermaid: string, meta: array<string, mixed>}|null
     */
    public function build(Repository $repository): ?array
    {
        $actions = $this->facts->collect($repository);

        if ($actions === []) {
            return null;
        }

        $chosen = $this->choose($actions);
        // ELK keeps the order in which the boxes are written, so each action stays level with its actor and its code.
        $chart = new Flowchart('LR', ['considerModelOrder' => 'NODES_AND_EDGES', 'forceNodeModelOrder' => 'true']);
        $handlerIds = [];
        $evidence = [];

        foreach (array_keys(UsageFacts::ACTORS) as $actor) {
            $ofActor = array_filter($chosen, fn (array $action): bool => $action['actor'] === $actor);

            if ($ofActor === []) {
                continue;
            }

            $chart->node("actor_{$actor}", MermaidText::escape(UsageFacts::ACTORS[$actor]), 'actor', 'person');

            foreach ($ofActor as $index => $action) {
                $actionId = 'a'.($index + 1);
                $chart->node($actionId, MermaidText::label($action['action'], array_filter([$action['detail']])), 'action', 'rounded');
                $chart->edge("actor_{$actor}", $actionId);
                $examples = [['from' => $action['evidence']['path'], 'line' => $action['evidence']['line'], 'excerpt' => $action['evidence']['excerpt']]];

                if ($action['handler'] !== null) {
                    $handler = $action['handler'];
                    $key = "{$handler['label']}|{$handler['path']}";

                    // Several actions answered by the same code (the routes of one controller) share its box.
                    if (! isset($handlerIds[$key])) {
                        $handlerIds[$key] = 'h'.(count($handlerIds) + 1);
                        // A whole file answering several actions (Program.cs for every --flag) is named without one line.
                        $where = $handler['label'] === basename($handler['path']) ? $handler['path'] : $handler['path'].':'.$handler['line'];
                        $chart->node($handlerIds[$key], MermaidText::label($handler['label'], [$where]), 'code');
                    }

                    $handlerId = $handlerIds[$key];

                    $chart->edge($actionId, $handlerId);

                    if ($handler['path'] !== $action['evidence']['path'] || $handler['line'] !== $action['evidence']['line']) {
                        $examples[] = ['from' => $handler['path'], 'line' => $handler['line'], 'excerpt' => null];
                    }
                }

                $evidence[] = [
                    'from' => "actor_{$actor}",
                    'to' => $actionId,
                    'from_label' => UsageFacts::ACTORS[$actor],
                    'to_label' => $action['action'],
                    'verb' => $action['handler'] === null ? ($actor === 'developer' ? 'documented in the README' : 'documented, no handler found in the code') : 'handled by '.$action['handler']['label'],
                    'examples' => $examples,
                ];
            }
        }

        foreach (self::STYLES as $name => $style) {
            $chart->classDef($name, $style);
        }

        $actors = count(array_unique(array_column($chosen, 'actor')));

        return [
            'type' => DiagramType::Usage,
            'key' => '',
            'mermaid' => $chart->toMermaid(),
            'meta' => [
                'title' => 'How it is used',
                'question' => 'Who uses the project, what can they do, and which part of the code answers each action?',
                'caption' => count($actions) > count($chosen)
                    ? count($chosen).' of the '.count($actions).' actions found in the code and the README, taken in turn from each of the '.$actors.' kinds of users.'
                    : 'Every action found in the code and the README, by who does it.',
                'reading' => 'On the left, who uses the project; in the middle, what each of them can do (a web address, a command, a screen, a function); on the right, the code that answers, with its file and line.',
                'evidence' => $evidence,
                'actions_total' => count($actions),
            ],
        ];
    }

    /**
     * At most MAX_ACTIONS actions, taken in turn from every actor, without the same action twice.
     *
     * @param  list<array<string, mixed>>  $actions
     * @return array<int, array<string, mixed>> keyed by their number in the picture
     */
    private function choose(array $actions): array
    {
        $queues = [];

        foreach ($actions as $action) {
            $queues[$action['actor']][$action['action']] ??= $action;
        }

        $queues = array_map(array_values(...), array_intersect_key(array_merge(array_fill_keys(array_keys(UsageFacts::ACTORS), []), $queues), $queues));
        $chosen = [];

        while (count($chosen) < self::MAX_ACTIONS && array_filter($queues) !== []) {
            foreach ($queues as $actor => $queue) {
                if ($queue !== [] && count($chosen) < self::MAX_ACTIONS) {
                    $chosen[] = array_shift($queues[$actor]);
                }
            }
        }

        // In the picture the actions of one actor stay together, in the order they were found.
        usort($chosen, fn (array $a, array $b): int => array_search($a['actor'], array_keys(UsageFacts::ACTORS), true) <=> array_search($b['actor'], array_keys(UsageFacts::ACTORS), true));

        return $chosen;
    }
}
