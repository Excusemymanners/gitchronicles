<?php

namespace App\Sync;

use App\Mail\IssueRequestFinishedMail;
use App\Models\Repository;
use App\StaticSite\SiteExporter;
use Illuminate\Support\Facades\Mail;

/**
 * The end of a request of the static site (PUBLIC_TARGET=vercel), told everywhere it must be told: the issue gets
 * its last state label and a comment (the public link, or the reason), it is closed, and the requesters and the
 * owner get a mail from this computer. GitHub's own email about the new issue was the only message before.
 */
final class IssueOutcome
{
    public function __construct(private readonly GitHubIssues $issues) {}

    /**
     * The repository's pages are deployed: write their path into the issue (the status function shows it), label it
     * "published", comment the public link, close it and mail everyone.
     *
     * @throws SyncFailed
     */
    public function published(int $number, Repository $repository): void
    {
        $issue = $this->issues->issue($number);
        $data = GitHubIssues::readBody($issue['body'] ?? null) ?? [];
        $path = SiteExporter::pagePath($repository);
        $link = self::publicLink($path);
        $fullName = (string) ($data['full_name'] ?? "{$repository->owner}/{$repository->name}");

        // The function's block gets the path its status page shows; an issue of the form keeps the visitor's words.
        if (($data['form'] ?? false) !== true) {
            $this->issues->updateData($number, [...$data, 'published_path' => $path]);
        }

        $this->issues->setState($number, 'published');
        $this->issues->comment($number, "Published: {$link}");
        $this->issues->close($number);

        $this->mail($data, $fullName, 'published', $link, null);
    }

    /**
     * The request could not be done: label it "failed", comment the reason, close it and mail everyone.
     *
     * @throws SyncFailed
     */
    public function failed(int $number, string $reason): void
    {
        $data = GitHubIssues::readBody($this->issues->issue($number)['body'] ?? null) ?? [];

        $this->issues->setState($number, 'failed');
        $this->issues->comment($number, "Failed: {$reason}");
        $this->issues->close($number);

        $this->mail($data, (string) ($data['full_name'] ?? "#{$number}"), 'failed', null, $reason);
    }

    /**
     * The address of a page of the static site: VERCEL_SITE_URL plus the path, or the path alone when it is not set.
     */
    public static function publicLink(string $path): string
    {
        $site = rtrim((string) config('gitchronicle.static_site.site_url'), '/');

        return $site === '' ? $path : $site.$path;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function mail(array $data, string $fullName, string $outcome, ?string $link, ?string $reason): void
    {
        $sent = [];

        foreach ($data['requesters'] ?? [] as $requester) {
            $email = mb_strtolower(trim((string) ($requester['email'] ?? '')));

            if ($email === '' || isset($sent[$email]) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }

            $sent[$email] = true;
            $locale = in_array($requester['language'] ?? null, array_keys((array) config('app.supported_locales')), true) ? $requester['language'] : 'en';
            Mail::to($email)->locale($locale)->queue(new IssueRequestFinishedMail($fullName, $outcome, $link, $reason));
        }

        $owner = config('gitchronicle.requests.owner_address');

        if (filled($owner)) {
            Mail::to($owner)->queue(new IssueRequestFinishedMail($fullName, $outcome, $link, $reason, forOwner: true));
        }
    }
}
