<?php

namespace App\Sync;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The worker's side of the requests repository (PUBLIC_TARGET=vercel): the private GitHub repository whose Issues
 * are the requests of the static site (written by deploy/vercel/lib/requests.js). Each issue has the label
 * "request" and one state label; its body holds one fenced JSON block (the repository, a status token, the people
 * who asked). The token is a fine-grained token limited to that repository, with Issues read and write
 * (GITHUB_REQUESTS_TOKEN, typed by the owner into this computer's .env). Every failure becomes a SyncFailed whose
 * message names the call and GitHub's answer, never the token.
 */
class GitHubIssues
{
    public const STATES = ['received', 'claimed', 'processing', 'published', 'failed'];

    /**
     * The labels the requests use, with their colours on GitHub.
     */
    private const LABELS = [
        'request' => '6e7781',
        'received' => 'bf8700',
        'claimed' => '0969da',
        'processing' => '8250df',
        'published' => '1a7f37',
        'failed' => 'cf222e',
    ];

    public function isConfigured(): bool
    {
        return filled($this->repository()) && filled(config('gitchronicle.static_site.requests_token'));
    }

    /**
     * Create the labels that are missing (the first run on a new requests repository).
     */
    public function ensureLabels(): void
    {
        $existing = array_column((array) $this->send('GET', 'labels', ['per_page' => 100])->json(), 'name');

        foreach (self::LABELS as $name => $color) {
            if (! in_array($name, $existing, true)) {
                $this->send('POST', 'labels', ['name' => $name, 'color' => $color], allow: [422]);
            }
        }
    }

    /**
     * The open request issues in a state, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function inState(string $state): array
    {
        $issues = $this->send('GET', 'issues', ['labels' => "request,{$state}", 'state' => 'open', 'sort' => 'created', 'direction' => 'asc', 'per_page' => 100])->json();

        return array_values(array_filter((array) $issues, fn (array $issue): bool => ! isset($issue['pull_request']) && self::stateOf($issue) === $state));
    }

    /**
     * @return array<string, mixed>
     */
    public function issue(int $number): array
    {
        return (array) $this->send('GET', "issues/{$number}")->json();
    }

    /**
     * Put the request in a state: its labels become "request" and the state.
     */
    public function setState(int $number, string $state): void
    {
        $this->send('PUT', "issues/{$number}/labels", ['labels' => ['request', $state]]);
    }

    public function comment(int $number, string $body): void
    {
        $this->send('POST', "issues/{$number}/comments", ['body' => $body]);
    }

    /**
     * The comments of an issue, oldest first (at most 100: a request has a handful).
     *
     * @return list<array<string, mixed>>
     */
    public function comments(int $number): array
    {
        return array_values((array) $this->send('GET', "issues/{$number}/comments", ['per_page' => 100])->json());
    }

    /**
     * Write the JSON block of an issue again (the worker adds "published_path" for the status function).
     *
     * @param  array<string, mixed>  $data
     */
    public function updateData(int $number, array $data): void
    {
        $this->send('PATCH', "issues/{$number}", ['body' => self::writeBody($data)]);
    }

    public function close(int $number): void
    {
        $this->send('PATCH', "issues/{$number}", ['state' => 'closed']);
    }

    /**
     * The state label of an issue ("received" when it has none), as the function reads it.
     *
     * @param  array<string, mixed>  $issue
     */
    public static function stateOf(array $issue): string
    {
        $names = array_map(fn (mixed $label): string => is_array($label) ? (string) ($label['name'] ?? '') : (string) $label, $issue['labels'] ?? []);

        foreach (array_reverse(self::STATES) as $state) {
            if (in_array($state, $names, true)) {
                return $state;
            }
        }

        return 'received';
    }

    /**
     * The JSON block of an issue body, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function readBody(?string $body): ?array
    {
        if (preg_match('/```json\s*(.*?)```/s', (string) $body, $match) !== 1) {
            return null;
        }

        $data = json_decode($match[1], true);

        return is_array($data) ? $data : null;
    }

    /**
     * An issue body around a JSON block, in the same words as the function writes it.
     *
     * @param  array<string, mixed>  $data
     */
    public static function writeBody(array $data): string
    {
        return "A repository request from the GitChronicle site. The owner's computer handles it; do not edit the block below.\n\n```json\n"
            .json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ."\n```\n";
    }

    /**
     * One call to the requests repository. A status in $allow is returned to the caller instead of raised.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>  $allow
     *
     * @throws SyncFailed
     */
    private function send(string $method, string $path, array $data = [], array $allow = []): Response
    {
        if (! $this->isConfigured()) {
            throw new SyncFailed('GITHUB_REQUESTS_REPO and GITHUB_REQUESTS_TOKEN must be set in .env.');
        }

        try {
            $response = $this->http()->send($method, $path, $method === 'GET' ? ['query' => $data] : ['json' => $data]);
        } catch (ConnectionException $exception) {
            throw new SyncFailed("Cannot reach GitHub ({$method} {$path}): ".$exception->getMessage());
        }

        if ($response->successful() || in_array($response->status(), $allow, true)) {
            return $response;
        }

        throw new SyncFailed("GitHub refused {$method} {$path}: HTTP {$response->status()} ".mb_substr((string) ($response->json('message') ?? $response->body()), 0, 300));
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('gitchronicle.static_site.github_api'), '/').'/repos/'.$this->repository().'/')
            ->withToken((string) config('gitchronicle.static_site.requests_token'))
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'gitchronicle-worker'])
            ->accept('application/vnd.github+json')
            ->timeout(30)
            ->retry([500, 2000], throw: false, when: fn ($exception) => $exception instanceof ConnectionException);
    }

    private function repository(): string
    {
        return trim((string) config('gitchronicle.static_site.requests_repo'), '/');
    }
}
