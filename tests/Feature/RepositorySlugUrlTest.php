<?php

namespace Tests\Feature;

use App\Documentation\LinkGuard;
use App\Documentation\SourceLinks;
use App\Mail\RequestFinishedMail;
use App\Models\Repository;
use App\Models\RepositoryRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A repository's pages are addressed by its GitHub "owner/name" (/repositories/heygen-com/hyperframes/timeline); the old
 * numeric addresses redirect permanently to the same page.
 */
class RepositorySlugUrlTest extends TestCase
{
    use RefreshDatabase;

    private function hyperframes(array $attributes = []): Repository
    {
        return Repository::factory()->ready()->create([
            'url' => 'https://github.com/heygen-com/hyperframes',
            'owner' => 'heygen-com',
            'name' => 'hyperframes',
            ...$attributes,
        ]);
    }

    public function test_route_generates_the_owner_name_address_with_the_stored_case(): void
    {
        $repository = $this->hyperframes(['owner' => 'HeyGen-com', 'name' => 'HyperFrames']);

        $this->assertSame('/repositories/HeyGen-com/HyperFrames', route('repositories.show', $repository, absolute: false));
        $this->assertSame('/repositories/HeyGen-com/HyperFrames/timeline', route('repositories.timeline', $repository, absolute: false));
        $this->assertSame('/repositories/HeyGen-com/HyperFrames/docs/app-http', route('repositories.docs', [$repository, 'app-http'], absolute: false));
        $this->assertSame('/repositories/HeyGen-com/HyperFrames/docs/readme.md', route('repositories.docs.readme', $repository, absolute: false));
        $this->assertSame('/repositories/HeyGen-com/HyperFrames/media/download/pdf', route('repositories.media.download', [$repository, 'pdf'], absolute: false));
    }

    public function test_the_owner_name_address_opens_every_page(): void
    {
        $repository = $this->hyperframes();

        $this->get('/repositories/heygen-com/hyperframes')->assertOk()->assertInertia(fn ($page) => $page
            ->component('repositories/show')
            ->where('repository.id', $repository->id)
            ->where('repository.path', '/repositories/heygen-com/hyperframes'));

        foreach (['timeline', 'diagrams', 'assistant', 'media', 'consulting'] as $tab) {
            $this->get("/repositories/heygen-com/hyperframes/{$tab}")->assertOk();
        }
    }

    public function test_the_address_ignores_case(): void
    {
        $repository = $this->hyperframes();

        $this->get('/repositories/HeyGen-Com/HyperFrames/timeline')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('repositories/timeline')->where('repository.id', $repository->id));
    }

    public function test_an_unknown_repository_is_a_404(): void
    {
        $this->hyperframes();

        $this->get('/repositories/heygen-com/nothing-here')->assertNotFound();
        $this->get('/repositories/nobody/hyperframes/timeline')->assertNotFound();
        $this->get('/repositories/999')->assertNotFound();
        $this->get('/repositories/999/timeline')->assertNotFound();
    }

    public function test_a_numeric_address_redirects_permanently_to_the_same_page_with_its_query(): void
    {
        $repository = $this->hyperframes();

        $this->get("/repositories/{$repository->id}")
            ->assertStatus(301)
            ->assertRedirect('/repositories/heygen-com/hyperframes');

        $this->get("/repositories/{$repository->id}/timeline?q=fix&page=2")
            ->assertStatus(301)
            ->assertRedirect('/repositories/heygen-com/hyperframes/timeline?q=fix&page=2');

        $this->get("/repositories/{$repository->id}/docs/app-http")
            ->assertStatus(301)
            ->assertRedirect('/repositories/heygen-com/hyperframes/docs/app-http');

        $this->get("/repositories/{$repository->id}/docs/readme.md")
            ->assertStatus(301)
            ->assertRedirect('/repositories/heygen-com/hyperframes/docs/readme.md');
    }

    public function test_a_numeric_form_post_keeps_its_method_through_the_redirect(): void
    {
        $repository = $this->hyperframes();

        $this->actingAs(User::factory()->create())
            ->post("/repositories/{$repository->id}/check-updates")
            ->assertStatus(308)
            ->assertRedirect('/repositories/heygen-com/hyperframes/check-updates');
    }

    public function test_a_github_account_named_like_an_id_keeps_its_pages(): void
    {
        $first = $this->hyperframes();
        $numericOwner = Repository::factory()->ready()->create([
            'url' => "https://github.com/{$first->id}/docs",
            'owner' => (string) $first->id,
            'name' => 'docs',
        ]);

        // "/repositories/1/docs" is the page of the repository "1/docs", not the docs of repository 1.
        $this->get("/repositories/{$first->id}/docs")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('repositories/show')->where('repository.id', $numericOwner->id));

        $this->get("/repositories/{$first->id}/timeline")
            ->assertStatus(301)
            ->assertRedirect('/repositories/heygen-com/hyperframes/timeline');
    }

    public function test_the_published_request_mail_links_to_the_owner_name_page(): void
    {
        $repository = $this->hyperframes();
        $request = RepositoryRequest::factory()->create(['owner' => 'heygen-com', 'name' => 'hyperframes', 'url' => $repository->url]);
        $request->repository()->associate($repository)->save();

        $mail = new RequestFinishedMail($request->fresh(), 'published');

        $mail->assertSeeInHtml('href="'.url('/repositories/heygen-com/hyperframes').'"', false);
        $mail->assertSeeInText(url('/repositories/heygen-com/hyperframes'));
    }

    public function test_generated_text_may_link_to_owner_name_pages_and_to_old_numeric_ones(): void
    {
        $guard = new LinkGuard;
        $links = new SourceLinks('heygen-com', 'hyperframes', 'abc1234');

        $this->assertTrue($guard->allows('/repositories/heygen-com/hyperframes/docs/app-http', $links));
        $this->assertTrue($guard->allows('/repositories/3/diagrams#straturi', $links));
        $this->assertFalse($guard->allows('/repositories/../../evil', $links));
    }
}
