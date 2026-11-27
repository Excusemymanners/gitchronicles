<?php

namespace Tests\Unit\Diagrams;

use App\Diagrams\Flowchart;
use PHPUnit\Framework\TestCase;

/**
 * The rule every diagram follows before it is saved: at least two boxes and an arrow between them.
 */
class FlowchartTest extends TestCase
{
    public function test_an_empty_system_boundary_says_nothing(): void
    {
        $chart = (new Flowchart('LR'))->startGroup('system', '<b>rustdesk</b>', 'boundary')->endGroup();

        $this->assertFalse($chart->saysSomething());
    }

    public function test_boxes_without_an_arrow_between_them_say_nothing(): void
    {
        $single = (new Flowchart)->node('a', 'A');
        $apart = (new Flowchart)->node('a', 'A')->node('b', 'B')->invisibleLink('a', 'b');
        $toItself = (new Flowchart)->node('a', 'A')->node('b', 'B')->edge('a', 'a');
        $toAGroup = (new Flowchart)->startGroup('g', 'G')->node('a', 'A')->endGroup()->node('b', 'B')->edge('g', 'b');

        $this->assertFalse($single->saysSomething());
        $this->assertFalse($apart->saysSomething());
        $this->assertFalse($toItself->saysSomething());
        $this->assertFalse($toAGroup->saysSomething());
    }

    public function test_two_boxes_with_an_arrow_say_something(): void
    {
        $chart = (new Flowchart)->node('user', 'User')->iconNode('app', 'logos:rust', 'rustdesk')->edge('user', 'app', 'Uses');

        $this->assertTrue($chart->saysSomething());
        $this->assertTrue(Flowchart::mermaidSaysSomething($chart->toMermaid()));
    }

    public function test_the_rule_reads_saved_mermaid_code_of_flowcharts_and_sequences(): void
    {
        $emptyBoundary = "flowchart LR\n  subgraph system[\"<b>rustdesk</b>\"]\n    p1_app@{ icon: \"logos:python\", label: \"portable\" }\n  end\n  class system boundary\n";
        $sequence = "sequenceDiagram\n  autonumber\n  participant user as Visitor\n  participant web as Web app\n  user->>+web: pastes a link\n  web-->>-user: the page\n";

        $this->assertFalse(Flowchart::mermaidSaysSomething($emptyBoundary));
        $this->assertTrue(Flowchart::mermaidSaysSomething($sequence));
        $this->assertTrue(Flowchart::mermaidSaysSomething("flowchart TB\n  m1[\"app/Http\"] -->|\"uses · 3\"| m2[\"app/Models\"]\n"));
    }
}
