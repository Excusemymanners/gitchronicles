<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The end of a request of the static site (PUBLIC_TARGET=vercel), sent by the owner's computer through its own SMTP:
 * to each requester (in the language they chose on the form) and to the owner. The repository is published (with the
 * link to its pages) or failed (with the reason). The same words as the live server's mails (lang/…/requests.php).
 */
class IssueRequestFinishedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  string  $outcome  "published" or "failed"
     */
    public function __construct(
        public string $fullName,
        public string $outcome,
        public ?string $link,
        public ?string $reason,
        public bool $forOwner = false,
    ) {}

    public function envelope(): Envelope
    {
        $group = $this->forOwner ? 'owner_finished' : 'finished';

        return new Envelope(subject: __("requests.mail.{$group}.subject_{$this->outcome}", ['repository' => $this->fullName]));
    }

    public function content(): Content
    {
        $group = $this->forOwner ? 'owner_finished' : 'finished';
        $lines = [__("requests.mail.{$group}.{$this->outcome}", ['repository' => $this->fullName])];

        if ($this->link !== null) {
            $lines[] = __('requests.mail.finished.open', ['url' => $this->link]);
        }

        if (filled($this->reason)) {
            $lines[] = __('requests.mail.finished.reason', ['reason' => $this->reason]);
        }

        if ($this->outcome === 'published' && $this->link !== null && ! $this->forOwner) {
            return ReadyMailView::content($this->fullName, $this->link, $lines);
        }

        return new Content(text: 'mail.plain', with: ['lines' => $lines]);
    }
}
