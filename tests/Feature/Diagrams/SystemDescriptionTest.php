<?php

namespace Tests\Feature\Diagrams;

use App\Diagrams\SystemDescription;
use App\Models\Document;
use App\Models\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The line that describes the system in the context diagram: GitHub's description, else the overview's
 * first sentence, else nothing; never a row of links.
 */
class SystemDescriptionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The first line of rustdesk's README, as the README description and as the overview written without AI quotes it.
     */
    private const RUSTDESK_LANGUAGES = '[Українська] | [česky] | [中文] | [Magyar] | [Español] | [فارسی] | [Français] | [Deutsch] | [Polski] | [Indonesian] | [Suomi] | [മലയാളം] | [日本語] | [Nederlands] |…';

    public function test_a_row_of_links_badges_or_short_items_is_not_a_description(): void
    {
        $this->assertTrue(SystemDescription::isLinkRow(self::RUSTDESK_LANGUAGES));
        $this->assertTrue(SystemDescription::isLinkRow('\[Українська\] \| \[česky\] \| \[中文\] \| \[Magyar\]'));
        $this->assertTrue(SystemDescription::isLinkRow('Build • Docker • Structure • Screenshots'));
        $this->assertTrue(SystemDescription::isLinkRow('[![CI](https://x/badge.svg)](https://x) [![npm](https://y/v.svg)](https://y)'));

        $this->assertFalse(SystemDescription::isLinkRow('An open-source remote desktop application designed for self-hosting, as an alternative to TeamViewer.'));
        $this->assertFalse(SystemDescription::isLinkRow('A fast web server written in [Go](https://go.dev) for small teams.'));
        $this->assertFalse(SystemDescription::isLinkRow('Reads input | writes output'));
    }

    public function test_the_description_github_shows_comes_first(): void
    {
        config(['gitchronicle.diagrams.github_description' => true]);
        Http::fake(['api.github.com/repos/rustdesk/rustdesk' => Http::response(['description' => 'An open-source remote desktop application designed for self-hosting, as an alternative to TeamViewer.'])]);
        $repository = Repository::factory()->ready()->create(['owner' => 'rustdesk', 'name' => 'rustdesk', 'description' => self::RUSTDESK_LANGUAGES]);
        $this->overview($repository, 'RustDesk lets you control another computer.');

        $this->assertSame('An open-source remote desktop application designed for self-hosting, as an alternative to TeamViewer.', app(SystemDescription::class)->for($repository));
    }

    public function test_without_github_the_first_sentence_of_the_overview_is_used(): void
    {
        $repository = Repository::factory()->ready()->create(['description' => self::RUSTDESK_LANGUAGES]);
        $this->overview($repository, 'RustDesk is a remote desktop application written in [Rust](https://www.rust-lang.org). It works out of the box.');

        $this->assertSame('RustDesk is a remote desktop application written in Rust.', app(SystemDescription::class)->for($repository));
    }

    public function test_an_overview_quoting_a_row_of_links_gives_no_description(): void
    {
        $repository = Repository::factory()->ready()->create(['description' => self::RUSTDESK_LANGUAGES]);
        $this->overview($repository, 'From [`README.md`](https://github.com/rustdesk/rustdesk/blob/abc/README.md): “\[Українська\] \| \[česky\] \| \[中文\] \| \[Magyar\] \| \[Español\] \|…”');

        $this->assertNull(app(SystemDescription::class)->for($repository));
    }

    public function test_an_overview_quoting_a_real_readme_sentence_gives_that_sentence(): void
    {
        $repository = Repository::factory()->ready()->create();
        $this->overview($repository, 'From [`README.md`](https://github.com/acme/shop/blob/abc/README.md): “A small shop. It sells books.”');

        $this->assertSame('A small shop.', app(SystemDescription::class)->for($repository));
    }

    /**
     * An overview page whose "What the project does" section holds the given paragraph.
     */
    private function overview(Repository $repository, string $paragraph): void
    {
        Document::factory()->overview()->for($repository)->create([
            'markdown' => "# {$repository->owner}/{$repository->name}\n\n## What the project does\n\n{$paragraph}\n\n## Technologies\n\n- Rust\n",
        ]);
    }
}
