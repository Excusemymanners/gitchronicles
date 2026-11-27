<?php

namespace App\Sync;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The worker's side of the sync API (SYNC_SERVER_URL + SYNC_TOKEN): the calls that pull the requests of the public
 * server, report their state and upload a bundle in chunks. Every failure becomes a SyncFailed whose message names
 * the call and the server's answer, never the token.
 */
final class SyncClient
{
    public function __construct(private readonly ?string $baseUrl = null, private readonly ?string $token = null) {}

    public function isConfigured(): bool
    {
        return filled($this->url()) && filled($this->secret());
    }

    /**
     * The requests in a state (the worker asks for "received").
     *
     * @return list<array<string, mixed>>
     */
    public function requests(string $state = 'received'): array
    {
        return $this->send('GET', 'requests', ['state' => $state])->json('requests', []);
    }

    /**
     * Claim a request. Returns the token of the claim (a lease: renew it with heartbeat(), show it when uploading),
     * or null when another caller got it first.
     */
    public function claim(int $requestId): ?string
    {
        $response = $this->send('POST', "requests/{$requestId}/claim", allow: [409]);

        return $response->successful() ? (string) $response->json('claim_token') : null;
    }

    public function reportProcessing(int $requestId, ?string $claimToken = null): void
    {
        $this->send('POST', "requests/{$requestId}/state", ['state' => 'processing', 'claim_token' => $claimToken], allow: [409]);
    }

    public function reportFailed(int $requestId, string $reason, ?string $claimToken = null): void
    {
        $this->send('POST', "requests/{$requestId}/state", ['state' => 'failed', 'reason' => $reason, 'claim_token' => $claimToken], allow: [409]);
    }

    /**
     * Renew the lease. False when the claim is no longer the current one (it was taken over): stop working for it.
     */
    public function heartbeat(int $requestId, string $claimToken): bool
    {
        return $this->send('POST', "requests/{$requestId}/heartbeat", ['claim_token' => $claimToken], allow: [409])->successful();
    }

    /**
     * Give the request back to the public server.
     */
    public function release(int $requestId, string $claimToken): void
    {
        $this->send('POST', "requests/{$requestId}/release", ['claim_token' => $claimToken], allow: [409]);
    }

    /**
     * What the public server has published.
     *
     * @return list<array<string, mixed>>
     */
    public function repositories(): array
    {
        return $this->send('GET', 'repositories')->json('repositories', []);
    }

    /**
     * Start (or resume) the upload of a bundle.
     *
     * @param  array<string, mixed>  $manifest
     * @return array{upload: string, chunk_bytes: int, chunk_count: int, received: list<int>}
     */
    public function startUpload(array $manifest, string $fullName, ?int $requestId, ?string $claimToken = null): array
    {
        return $this->send('POST', 'uploads', ['full_name' => $fullName, 'request_id' => $requestId, 'claim_token' => $claimToken, 'manifest' => $manifest])->json();
    }

    public function sendChunk(string $upload, int $number, string $data): void
    {
        $this->send('PUT', "uploads/{$upload}/chunks/{$number}", body: $data, headers: ['X-Chunk-Sha256' => hash('sha256', $data)]);
    }

    /**
     * Finish the upload. Returns the server's answer; a 422 with "mismatched" lists what to send again.
     *
     * @return array<string, mixed>
     */
    public function complete(string $upload): array
    {
        $response = $this->send('POST', "uploads/{$upload}/complete", allow: [409, 422]);

        return ['status' => $response->status()] + (array) $response->json();
    }

    /**
     * One call. A status in $allow is returned to the caller instead of raised.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>  $allow
     * @param  array<string, string>  $headers
     */
    private function send(string $method, string $path, array $data = [], array $allow = [], ?string $body = null, array $headers = []): Response
    {
        if (! $this->isConfigured()) {
            throw new SyncFailed('SYNC_SERVER_URL and SYNC_TOKEN must be set in .env.');
        }

        try {
            $request = $this->http()->withHeaders($headers);

            $response = $body !== null
                ? $request->withBody($body, 'application/octet-stream')->send($method, $path)
                : $request->send($method, $path, $method === 'GET' ? ['query' => $data] : ['json' => $data]);
        } catch (ConnectionException $exception) {
            throw new SyncFailed("Cannot reach the public server ({$method} {$path}): ".$exception->getMessage());
        }

        if ($response->successful() || in_array($response->status(), $allow, true)) {
            return $response;
        }

        throw new SyncFailed("The public server refused {$method} {$path}: HTTP {$response->status()} ".mb_substr((string) ($response->json('message') ?? $response->body()), 0, 300));
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) $this->url(), '/').'/api/sync/')
            ->withToken((string) $this->secret())
            ->acceptJson()
            ->timeout(300)
            ->retry([500, 2000, 5000], throw: false, when: fn ($exception) => $exception instanceof ConnectionException);
    }

    private function url(): ?string
    {
        return $this->baseUrl ?? config('gitchronicle.sync.server_url');
    }

    private function secret(): ?string
    {
        return $this->token ?? config('gitchronicle.sync.token');
    }
}
