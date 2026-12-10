<?php

namespace Tests\Feature\PublicServer;

use App\Enums\RequestState;
use App\Mail\NewRequestMail;
use App\Mail\RequestReceivedMail;
use App\Models\Repository;
use App\Models\RepositoryRequest;
use App\Models\RequestSubscriber;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The "Request a repository" form of the public server: validation, GitHub's checks, every daily limit,
 * the honeypot and the duplicates. GitHub and the mail are always faked.
 */
class RequestFormTest extends TestCase
{
    use RefreshDatabase;

    /** @var array{int, array<string, mixed>} */
    private array $githubAnswer = [200, []];

    protected function setUp(): void
    {
        parent::setUp();

        config(['gitchronicle.role' => Role::PUBLIC]);
        Mail::fake();
        Sleep::fake();
        Http::fake(['api.github.com/repos/*' => fn () => Http::response($this->githubAnswer[1], $this->githubAnswer[0])]);
        $this->fakeGitHub();
    }

    /**
     * What the faked GitHub answers from now on (the cache of answers is emptied, so the new answer is used).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function fakeGitHub(array $overrides = [], int $status = 200): void
    {
        Cache::flush();

        $this->githubAnswer = [$status, $status === 200 ? array_replace([
            'full_name' => 'octocat/Spoon-Knife',
            'private' => false,
            'fork' => false,
            'size' => 2048,
            'owner' => ['avatar_url' => 'https://avatars.githubusercontent.com/u/583231?v=4'],
            'stargazers_count' => 1,
            'forks_count' => 1,
            'default_branch' => 'main',
        ], $overrides) : []];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function submit(array $overrides = [], string $ip = '203.0.113.5')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/requests', array_replace([
            'url' => 'https://github.com/octocat/Spoon-Knife',
            'email' => 'ana@example.com',
            'note' => 'For my course',
            'website' => '',
        ], $overrides));
    }

    public function test_a_valid_request_is_stored_with_its_requester_and_both_mails_are_queued(): void
    {
        $this->submit(['email' => 'Ana@Example.com'])->assertRedirect();

        $request = RepositoryRequest::sole();
        $this->assertSame('https://github.com/octocat/spoon-knife', $request->url);
        $this->assertSame(RequestState::Received, $request->state);
        $this->assertSame(40, strlen($request->token));
        $this->assertSame('For my course', $request->note);
        $this->assertSame('ana@example.com', $request->subscribers->sole()->email);

        Mail::assertQueued(RequestReceivedMail::class, fn ($mail) => $mail->hasTo('ana@example.com') && $mail->locale === 'en');
        Mail::assertQueued(NewRequestMail::class, fn ($mail) => $mail->hasTo('owner@example.test'));
    }

    public function test_the_requesters_language_chooses_the_language_of_their_mail(): void
    {
        $this->withCookie('locale', 'ro')->withHeader('Accept-Language', 'ro');
        app()->setLocale('ro');

        $this->submit()->assertRedirect();

        Mail::assertQueued(RequestReceivedMail::class, fn ($mail) => $mail->locale === 'ro');
        $this->assertSame('ro', RequestSubscriber::sole()->locale);
    }

    public function test_the_status_page_has_an_unguessable_address_and_never_shows_an_email(): void
    {
        $this->submit();
        $request = RepositoryRequest::sole();

        $this->get('/requests/'.$request->token)
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertInertia(fn (Assert $page) => $page
                ->component('requests/show')
                ->where('request.state', 'received')
                ->where('request.full_name', 'octocat/spoon-knife')
                ->missing('request.emails'));

        $this->assertStringNotContainsString('ana@example.com', $this->get('/requests/'.$request->token)->getContent());
        $this->get('/requests/'.str_repeat('a', 40))->assertNotFound();
    }

    public function test_invalid_input_is_refused(): void
    {
        $this->submit(['url' => 'https://example.com/a/b'])->assertSessionHasErrors('url');
        $this->submit(['email' => 'not-an-email'])->assertSessionHasErrors('email');
        $this->submit(['email' => ''])->assertSessionHasErrors('email');
        $this->submit(['note' => str_repeat('x', 501)])->assertSessionHasErrors('note');

        $this->assertSame(0, RepositoryRequest::count());
    }

    public function test_github_decides_whether_the_repository_may_be_requested(): void
    {
        config(['gitchronicle.requests.per_ip_per_day' => 50, 'gitchronicle.requests.per_day' => 50]);
        $this->fakeGitHub(status: 404);
        $this->submit()->assertSessionHasErrors(['url' => __('requests.errors.not_found')]);

        $this->fakeGitHub(['private' => true]);
        $this->submit(['email' => 'b@example.com'])->assertSessionHasErrors(['url' => __('requests.errors.not_found')]);

        $this->fakeGitHub(['fork' => true]);
        $this->submit(['email' => 'c@example.com'])->assertSessionHasErrors(['url' => __('requests.errors.fork')]);

        $this->fakeGitHub(['size' => 300 * 1024 + 1]);
        $this->submit(['email' => 'd@example.com'])->assertSessionHasErrors('url');

        $this->fakeGitHub(['size' => 300 * 1024]);
        $this->submit(['email' => 'e@example.com'])->assertSessionDoesntHaveErrors();

        $this->assertSame(1, RepositoryRequest::count());
    }

    public function test_the_size_limit_comes_from_the_configuration(): void
    {
        config(['gitchronicle.requests.max_repo_mb' => 1]);
        $this->fakeGitHub(['size' => 2048]);

        $this->submit()->assertSessionHasErrors('url');
    }

    public function test_a_size_limit_of_zero_accepts_any_size(): void
    {
        config(['gitchronicle.requests.max_repo_mb' => 0]);
        $this->fakeGitHub(['size' => 50 * 1024 * 1024]);

        $this->submit()->assertSessionDoesntHaveErrors();
    }

    public function test_when_github_cannot_be_asked_nothing_is_created(): void
    {
        $this->fakeGitHub(status: 500);

        $this->submit()->assertSessionHasErrors(['url' => __('requests.errors.github_unavailable')]);

        $this->assertSame(0, RepositoryRequest::count());
    }

    public function test_the_limit_per_email_address(): void
    {
        config(['gitchronicle.requests.per_ip_per_day' => 50]);
        $this->fakeGitHub(['full_name' => 'a/one']);
        $this->submit(['url' => 'https://github.com/a/one'])->assertSessionDoesntHaveErrors();
        $this->fakeGitHub(['full_name' => 'a/two']);
        $this->submit(['url' => 'https://github.com/a/two'])->assertSessionDoesntHaveErrors();

        $this->fakeGitHub(['full_name' => 'a/three']);
        $this->submit(['url' => 'https://github.com/a/three'])->assertSessionHasErrors(['email' => __('requests.limits.email')]);
        $this->submit(['url' => 'https://github.com/a/three', 'email' => 'other@example.com'])->assertSessionDoesntHaveErrors();
    }

    public function test_the_limit_per_ip_address_counts_hashed_addresses_and_ends_after_a_day(): void
    {
        config(['gitchronicle.requests.per_email_per_day' => 50]);

        foreach (['one', 'two'] as $name) {
            $this->fakeGitHub(['full_name' => "a/{$name}"]);
            $this->submit(['url' => "https://github.com/a/{$name}", 'email' => "{$name}@example.com"])->assertSessionDoesntHaveErrors();
        }

        $this->fakeGitHub(['full_name' => 'a/three']);
        $this->submit(['url' => 'https://github.com/a/three', 'email' => 'three@example.com'])->assertSessionHasErrors(['url' => __('requests.limits.ip')]);
        $this->submit(['url' => 'https://github.com/a/three', 'email' => 'three@example.com'], ip: '203.0.113.99')->assertSessionDoesntHaveErrors();

        $this->assertStringNotContainsString('203.0.113.5', (string) RequestSubscriber::pluck('ip_hash')->implode(','));

        $this->travel(25)->hours();
        $this->fakeGitHub(['full_name' => 'a/four']);
        $this->submit(['url' => 'https://github.com/a/four', 'email' => 'four@example.com'])->assertSessionDoesntHaveErrors();
    }

    public function test_the_limit_for_the_whole_site(): void
    {
        config(['gitchronicle.requests.per_day' => 2]);

        foreach (['one', 'two'] as $index => $name) {
            $this->fakeGitHub(['full_name' => "a/{$name}"]);
            $this->submit(['url' => "https://github.com/a/{$name}", 'email' => "{$name}@example.com"], ip: "203.0.113.{$index}")->assertSessionDoesntHaveErrors();
        }

        $this->fakeGitHub(['full_name' => 'a/three']);
        $this->submit(['url' => 'https://github.com/a/three', 'email' => 'three@example.com'], ip: '198.51.100.7')->assertSessionHasErrors(['url' => __('requests.limits.site')]);
    }

    public function test_the_honeypot_pretends_to_work_and_creates_nothing(): void
    {
        $this->submit(['website' => 'https://spam.example'])->assertRedirect(route('home'));

        $this->assertSame(0, RepositoryRequest::count());
        Mail::assertNothingQueued();
    }

    public function test_a_repository_that_is_already_published_is_opened_instead_of_requested(): void
    {
        $repository = Repository::factory()->create(['url' => 'https://github.com/octocat/spoon-knife']);

        $this->submit()->assertRedirect(route('repositories.show', $repository));

        $this->assertSame(0, RepositoryRequest::count());
        Mail::assertNothingQueued();
    }

    public function test_a_second_request_for_a_pending_repository_joins_the_first(): void
    {
        $this->submit(['email' => 'ana@example.com']);
        $this->submit(['email' => 'bob@example.com', 'note' => 'me too'], ip: '203.0.113.77')->assertRedirect();

        $request = RepositoryRequest::sole();
        $this->assertSame(['ana@example.com', 'bob@example.com'], $request->subscribers->pluck('email')->sort()->values()->all());
        $this->assertSame('For my course', $request->note);
        Mail::assertQueued(RequestReceivedMail::class, 2);
        Mail::assertQueued(NewRequestMail::class, 2);
    }

    public function test_after_a_failure_the_same_repository_can_be_requested_again(): void
    {
        $this->submit();
        RepositoryRequest::query()->update(['state' => 'failed', 'closed_at' => now()]);

        $this->submit(['email' => 'bob@example.com'], ip: '203.0.113.77')->assertRedirect();

        $this->assertSame(2, RepositoryRequest::count());
    }

    public function test_the_form_and_the_status_page_do_not_exist_outside_the_public_role(): void
    {
        config(['gitchronicle.role' => Role::FULL]);

        $this->submit()->assertNotFound();
        $this->get('/requests/'.str_repeat('a', 40))->assertNotFound();
    }

    public function test_the_home_page_and_the_front_door_offer_the_request_form(): void
    {
        $this->get('/')->assertInertia(fn (Assert $page) => $page->component('home')->where('request_mode', true));

        $this->get('/octocat/Spoon-Knife')->assertInertia(fn (Assert $page) => $page
            ->component('front-door/document')
            ->where('request_mode', true));
    }
}
