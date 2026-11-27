<?php

namespace App\Mail;

use App\Models\RepositoryRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The base of the short plain-text mails about a repository request. A subclass says its subject and its
 * paragraphs; the language is chosen when the mail is made (Mailable::locale), from the requester's interface
 * language. No tracking pixel, no links but the ones the reader needs.
 *
 * The mails are queued (the public server's default queue worker sends them), so a slow or broken SMTP server
 * never slows a page down.
 */
abstract class PlainMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public RepositoryRequest $repositoryRequest) {}

    abstract protected function subjectLine(): string;

    /**
     * @return list<string>
     */
    abstract protected function lines(): array;

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        return new Content(text: 'mail.plain', with: ['lines' => $this->lines()]);
    }
}
