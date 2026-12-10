<?php

namespace Tests\Feature;

use App\Mail\IssueRequestFinishedMail;
use Tests\TestCase;

class ReadyMailTest extends TestCase
{
    public function test_a_published_repository_gets_the_html_mail_with_a_button_to_it(): void
    {
        $mail = new IssueRequestFinishedMail('acme/widgets', 'published', 'https://example.test/repositories/7', null);

        $mail->assertSeeInHtml('acme/widgets');
        $mail->assertSeeInHtml('href="https://example.test/repositories/7"', false);
        $mail->assertSeeInHtml('https://example.test/brand/icon-192.png', false);
        $mail->assertSeeInHtml(__('requests.mail.ready.button'));
        $mail->assertSeeInText('https://example.test/repositories/7');
    }

    public function test_a_failed_repository_and_the_owner_copy_stay_plain_text(): void
    {
        $failed = new IssueRequestFinishedMail('acme/widgets', 'failed', null, 'boom');
        $owner = new IssueRequestFinishedMail('acme/widgets', 'published', 'https://example.test/r/7', null, forOwner: true);

        $this->assertNull($failed->content()->html);
        $this->assertNull($owner->content()->html);
    }
}
