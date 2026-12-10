<?php

namespace Tests\Feature\PublicServer;

use App\Enums\RequestState;
use App\Mail\OwnerRequestFinishedMail;
use App\Mail\RequestFinishedMail;
use App\Models\Repository;
use App\Models\RepositoryRequest;
use App\Models\RequestSubscriber;
use App\Models\User;
use App\Requests\RequestTransitions;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The states of a request (received → claimed → processing → published | failed, plus reject and retry),
 * the mails every ending queues, and the owner's admin list.
 */
class RequestStateMachineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['gitchronicle.role' => Role::PUBLIC]);
        Mail::fake();
    }

    private function requestWith(string ...$locales): RepositoryRequest
    {
        $request = RepositoryRequest::factory()->create();

        foreach ($locales as $index => $locale) {
            RequestSubscriber::factory()->for($request, 'request')->create(['email' => "person{$index}@example.com", 'locale' => $locale]);
        }

        return $request;
    }

    public function test_the_happy_path_ends_published_with_the_repository(): void
    {
        $transitions = app(RequestTransitions::class);
        $request = $this->requestWith('en');
        $repository = Repository::factory()->create();

        $this->assertTrue($transitions->claim($request));
        $this->assertSame(RequestState::Claimed, $request->state);
        $this->assertNotNull($request->claimed_at);
        $this->assertTrue($transitions->startProcessing($request));
        $this->assertSame(RequestState::Processing, $request->state);
        $this->assertTrue($transitions->publish($request, $repository));

        $this->assertSame(RequestState::Published, $request->state);
        $this->assertSame($repository->id, $request->repository_id);
        $this->assertNotNull($request->closed_at);
        $this->assertTrue($request->state->isClosed());
    }

    public function test_two_claims_of_the_same_request_have_one_winner(): void
    {
        $transitions = app(RequestTransitions::class);
        $request = $this->requestWith('en');
        $sameRequestInAnotherProcess = RepositoryRequest::find($request->id);

        $this->assertTrue($transitions->claim($request));
        $this->assertFalse($transitions->claim($sameRequestInAnotherProcess));
        $this->assertSame(RequestState::Claimed, $sameRequestInAnotherProcess->state);
    }

    public function test_impossible_moves_are_refused(): void
    {
        $transitions = app(RequestTransitions::class);
        $request = $this->requestWith('en');

        $this->assertFalse($transitions->startProcessing($request));
        $this->assertFalse($transitions->fail($request, 'x'));
        $this->assertFalse($transitions->retry($request));
        $this->assertSame(RequestState::Received, $request->state);

        $transitions->claim($request);
        $this->assertFalse($transitions->reject($request, 'late'));

        Mail::assertNothingQueued();
    }

    public function test_a_failure_tells_every_requester_in_their_language_and_the_owner(): void
    {
        $request = $this->requestWith('en', 'ro');
        $transitions = app(RequestTransitions::class);
        $transitions->claim($request);

        $this->assertTrue($transitions->fail($request, 'The repository has no files we can read.'));

        $this->assertSame('The repository has no files we can read.', $request->failure_reason);
        Mail::assertQueued(RequestFinishedMail::class, fn ($mail) => $mail->hasTo('person0@example.com') && $mail->locale === 'en' && $mail->outcome === 'failed');
        Mail::assertQueued(RequestFinishedMail::class, fn ($mail) => $mail->hasTo('person1@example.com') && $mail->locale === 'ro');
        Mail::assertQueued(OwnerRequestFinishedMail::class, fn ($mail) => $mail->hasTo('owner@example.test') && $mail->outcome === 'failed');
    }

    public function test_publishing_queues_the_mails_with_a_link_to_the_repository(): void
    {
        $request = $this->requestWith('ro');
        $repository = Repository::factory()->create();
        $transitions = app(RequestTransitions::class);
        $transitions->claim($request);
        $transitions->publish($request, $repository);

        Mail::assertQueued(RequestFinishedMail::class, function (RequestFinishedMail $mail) use ($repository) {
            $url = route('repositories.show', $repository);
            $mail->assertSeeInHtml('href="'.$url.'"', false);
            $mail->assertSeeInText($url);
            $mail->assertSeeInText('documentat și publicat');

            return $mail->outcome === 'published';
        });
        Mail::assertQueued(OwnerRequestFinishedMail::class, fn ($mail) => $mail->outcome === 'published');
    }

    public function test_the_texts_of_the_mails_are_short_plain_and_without_tracking(): void
    {
        $request = $this->requestWith('en');
        app(RequestTransitions::class)->claim($request);
        app(RequestTransitions::class)->fail($request, 'No luck');

        $mail = new RequestFinishedMail($request->fresh(), 'failed');
        $text = $mail->render();

        $this->assertStringContainsString('Reason: No luck', $text);
        $this->assertStringContainsString(route('requests.show', $request->token), $text);
        $this->assertStringNotContainsString('<', $text);
        $this->assertSame("We could not document {$request->fullName()}", $mail->envelope()->subject);
    }

    public function test_the_owner_may_reject_and_the_requester_is_told_why_but_the_owner_is_not_mailed(): void
    {
        $request = $this->requestWith('en');

        $this->assertTrue(app(RequestTransitions::class)->reject($request, 'Too big for the demo'));

        $this->assertSame(RequestState::Rejected, $request->state);
        Mail::assertQueued(RequestFinishedMail::class, fn ($mail) => $mail->outcome === 'rejected' && $mail->hasTo('person0@example.com'));
        Mail::assertNotQueued(OwnerRequestFinishedMail::class);
    }

    public function test_a_failed_request_can_be_retried_and_goes_back_to_the_queue(): void
    {
        $request = $this->requestWith('en');
        $transitions = app(RequestTransitions::class);
        $transitions->claim($request);
        $transitions->fail($request, 'boom');

        $this->assertTrue($transitions->retry($request));

        $this->assertSame(RequestState::Received, $request->state);
        $this->assertNull($request->failure_reason);
        $this->assertNull($request->closed_at);
        $this->assertNull($request->claimed_at);
    }

    public function test_no_owner_mail_is_queued_when_no_owner_address_is_configured(): void
    {
        config(['gitchronicle.requests.owner_address' => null]);
        $request = $this->requestWith('en');
        $transitions = app(RequestTransitions::class);
        $transitions->claim($request);
        $transitions->fail($request, 'boom');

        Mail::assertNotQueued(OwnerRequestFinishedMail::class);
        Mail::assertQueued(RequestFinishedMail::class, 1);
    }

    public function test_only_an_admin_sees_the_list_with_the_emails_and_may_reject_or_retry(): void
    {
        $request = $this->requestWith('en');
        $failed = $this->requestWith('en');
        app(RequestTransitions::class)->claim($failed);
        app(RequestTransitions::class)->fail($failed, 'boom');

        $this->get('/admin/requests')->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get('/admin/requests')->assertForbidden();

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->get('/admin/requests')->assertOk()->assertInertia(fn ($page) => $page
            ->component('admin/requests')
            ->has('requests', 2)
            ->where('requests.1.emails.0', 'person0@example.com'));

        $this->actingAs($admin)->post("/admin/requests/{$request->id}/reject", ['reason' => 'Not today'])->assertRedirect();
        $this->assertSame(RequestState::Rejected, $request->fresh()->state);
        $this->assertSame('Not today', $request->fresh()->failure_reason);

        $this->actingAs($admin)->post("/admin/requests/{$failed->id}/retry")->assertRedirect();
        $this->assertSame(RequestState::Received, $failed->fresh()->state);

        $this->actingAs(User::factory()->create())->post("/admin/requests/{$failed->id}/reject")->assertForbidden();
    }
}
