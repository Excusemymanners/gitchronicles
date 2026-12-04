<?php

namespace App\Sync;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

/**
 * The worker's side of the requests repository (PUBLIC_TARGET=vercel): the GitHub repository whose Issues are the
 * requests of the static site. Each issue has the label "request" and one state label ("received" when it has none).
 * Its body is either one fenced JSON block written by the Vercel function (deploy/vercel/lib/requests.js: the
 * repository, a status token, the people who asked) or the answer of the issue form the site opens
 * (.github/ISSUE_TEMPLATE/request.yml: "### Repository" and the link). The token is GITHUB_REQUESTS_TOKEN (typed by
 * the owner into this computer's .env) or, without it, the one of the GitHub CLI this computer is logged in with.
 * Every failure becomes a SyncFailed whose message names the call and GitHub's answer, never the token.
 */
class GitHubIssues
{
    public const STATES = ['received', 'claimed', 'processing', 'published', 'failed'];

    /** What is missing when the worker cannot reach the requests repository. */
    public const NOT_CONFIGURED = 'Set GITHUB_REQUESTS_REPO in .env, and either GITHUB_REQUESTS_TOKEN or log the GitHub CLI in (gh auth login).';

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

    /** The GitHub CLI's token, once asked (false: asked, and there is none). */
    private string|false|null $cliToken = null;

    public function isConfigured(): bool
    {
        return filled($this->repository()) && $this->token() !== '';
    }

    /**
     * The token the worker calls GitHub with: GITHUB_REQUESTS_TOKEN, else the GitHub CLI's (`gh auth token`, when
     * requests_use_gh_cli allows it), else ''. It never leaves this computer and is never printed.
     */
    private function token(): string
    {
        $token = trim((string) config('gitchronicle.static_site.requests_token'));

        if ($token !== '' || ! config('gitchronicle.static_site.requests_use_gh_cli')) {
            return $token;
        }

        if ($this->cliToken === null) {
            $result = Process::timeout(15)->run('gh auth token');
            $this->cliToken = $result->successful() && trim($result->output()) !== '' ? trim($result->output()) : false;
        }

        return $this->cliToken === false ? '' : $this->cliToken;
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
        // An issue of the form has only "request" until the worker labels it: "received" is the absence of a state.
        $labels = $state === 'received' ? 'request' : "request,{$state}";
        $issues = $this->send('GET', 'issues', ['labels' => $labels, 'state' => 'open', 'sort' => 'created', 'direction' => 'asc', 'per_page' => 100])->json();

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
     * What an issue asks for: its JSON block (the function's issues), or the "Repository" answer of the issue form
     * as ['url' => …, 'note' => …, 'form' => true]; null when it has neither.
     *
     * @return array<string, mixed>|null
     */
    public static function readBody(?string $body): ?array
    {
        if (preg_match('/```json\s*(.*?)```/s', (string) $body, $match) === 1) {
            $data = json_decode($match[1], true);

            return is_array($data) ? $data : null;
        }

        $answers = self::formAnswers((string) $body);

        if (($answers['repository'] ?? '') === '') {
            return null;
        }

        $note = $answers['note'] ?? '';

        return ['url' => $answers['repository'], 'note' => $note === '' || $note === '_No response_' ? null : mb_substr($note, 0, 500), 'form' => true];
    }

    /**
     * The answers of an issue form, keyed by their heading in lower case ("### Repository" → "repository").
     *
     * @return array<string, string>
     */
    private static function formAnswers(string $body): array
    {
        $answers = [];

        foreach (preg_split('/^###\s+/m', str_replace("\r\n", "\n", $body)) ?: [] as $section) {
            [$heading, $answer] = array_pad(explode("\n", $section, 2), 2, '');

            if (trim($heading) !== '') {
                $answers[mb_strtolower(trim($heading))] = trim($answer);
            }
        }

        return $answers;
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
            throw new SyncFailed(self::NOT_CONFIGURED);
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
            ->withToken($this->token())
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
