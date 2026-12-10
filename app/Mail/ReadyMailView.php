<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;

/**
 * The "your repository is ready" mail: HTML in the app's colours (mail.repository-ready) with the plain text
 * (mail.plain) as its alternative part. The logo is loaded from the same site as the repository's link, so it
 * works both for the live server and for the static site.
 */
final class ReadyMailView
{
    /**
     * @param  list<string>  $lines  the plain-text paragraphs
     */
    public static function content(string $repository, string $url, array $lines): Content
    {
        return new Content(
            html: 'mail.repository-ready',
            text: 'mail.plain',
            with: [
                'repository' => $repository,
                'url' => $url,
                'logo' => self::origin($url).'/brand/icon-192.png',
                'lines' => $lines,
            ],
        );
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return rtrim((string) config('app.url'), '/');
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
