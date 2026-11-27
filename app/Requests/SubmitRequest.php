<?php

namespace App\Requests;

use App\FrontDoor\RepositoryLookup;
use App\Mail\NewRequestMail;
use App\Mail\RequestReceivedMail;
use App\Models\Repository;
use App\Models\RepositoryRequest;
use App\Models\RequestSubscriber;
use App\Support\GitHubUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * What happens when someone sends the "Request a repository" form on the public server (App\Http\Controllers\RequestController).
 *
 * 1. a repository that is already published is not requested again: the caller opens it;
 * 2. the daily limits (site, address, email) are checked before GitHub is asked anything;
 * 3. GitHub is asked (through the front door's RepositoryLookup): the repository must exist, be public, not be
 *    a fork and be smaller than REQUEST_MAX_REPO_MB;
 * 4. a request for the same repository that is still open does not get a twin: the requester is added to its
 *    list of people to tell (and gets a link to the same status page);
 * 5. otherwise a new request is created.
 *
 * The requester gets a "received" mail; the owner gets one for every new request.
 */
final class SubmitRequest
{
    public function __construct(private readonly RepositoryLookup $lookup) {}

    /**
     * @return array{repository: Repository|null, request: RepositoryRequest|null} a published repository to open, or the request to follow
     *
     * @throws ValidationException with the message under "url" or "email"
     */
    public function handle(string $url, string $email, ?string $note, string $locale, string $ip): array
    {
        $parts = GitHubUrl::parse($url);
        $email = mb_strtolower(trim($email));

        $existing = Repository::firstWhere('url', $url);

        if ($existing !== null) {
            return ['repository' => $existing, 'request' => null];
        }

        $ipHash = hash_hmac('sha256', $ip, (string) config('app.key'));

        $this->checkLimits($email, $ipHash);
        $facts = $this->checkGitHub($parts['owner'], $parts['name']);

        // GitHub spells the name its own way and follows renames: request what it says, not what was typed.
        $url = GitHubUrl::normalize("https://github.com/{$facts['full_name']}");
        $parts = GitHubUrl::parse($url) ?? $parts;

        $existing = Repository::firstWhere('url', $url);

        if ($existing !== null) {
            return ['repository' => $existing, 'request' => null];
        }

        [$request, $joinedExisting] = DB::transaction(function () use ($url, $note, $email, $locale, $ipHash, $parts): array {
            $open = RepositoryRequest::where('url', $url)
                ->whereNotIn('state', ['published', 'failed', 'rejected'])
                ->first();

            $request = $open ?? RepositoryRequest::create([
                'owner' => $parts['owner'],
                'name' => $parts['name'],
                'url' => $url,
                'note' => filled($note) ? trim($note) : null,
            ]);

            $request->subscribers()->save(new RequestSubscriber(['email' => $email, 'locale' => $locale, 'ip_hash' => $ipHash]));

            return [$request, $open !== null];
        });

        Mail::to($email)->locale($locale)->queue(new RequestReceivedMail($request, $joinedExisting));

        $owner = config('gitchronicle.requests.owner_address');

        if (filled($owner)) {
            Mail::to($owner)->queue(new NewRequestMail($request, $email, $locale));
        }

        return ['repository' => null, 'request' => $request];
    }

    /**
     * The daily limits for the whole site, for one address and for one email, counted from the requests of the last 24 hours.
     *
     * @throws ValidationException
     */
    private function checkLimits(string $email, string $ipHash): void
    {
        $limits = config('gitchronicle.requests');
        $recent = RequestSubscriber::where('created_at', '>=', now()->subDay());

        if ((clone $recent)->count() >= $limits['per_day']) {
            throw ValidationException::withMessages(['url' => __('requests.limits.site')]);
        }

        if ((clone $recent)->where('ip_hash', $ipHash)->count() >= $limits['per_ip_per_day']) {
            throw ValidationException::withMessages(['url' => __('requests.limits.ip')]);
        }

        if ((clone $recent)->where('email', $email)->count() >= $limits['per_email_per_day']) {
            throw ValidationException::withMessages(['email' => __('requests.limits.email')]);
        }
    }

    /**
     * Ask GitHub whether the repository can be requested.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function checkGitHub(string $owner, string $name): array
    {
        $answer = $this->lookup->find($owner, $name);

        if ($answer['state'] === RepositoryLookup::UNAVAILABLE) {
            throw ValidationException::withMessages(['url' => __('requests.errors.github_unavailable')]);
        }

        if ($answer['state'] === RepositoryLookup::MISSING) {
            throw ValidationException::withMessages(['url' => __('requests.errors.not_found')]);
        }

        if ($answer['limits']['is_fork'] ?? false) {
            throw ValidationException::withMessages(['url' => __('requests.errors.fork')]);
        }

        $maxMegabytes = (int) config('gitchronicle.requests.max_repo_mb');

        if ($maxMegabytes > 0 && ($answer['limits']['size_kb'] ?? 0) > $maxMegabytes * 1024) {
            throw ValidationException::withMessages(['url' => __('requests.errors.too_large', ['limit' => $maxMegabytes])]);
        }

        return $answer['facts'];
    }
}
