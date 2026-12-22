<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\ApiClient\ApiTransport;
use App\ApiClient\PendingCall;
use Illuminate\Http\Client\Response;

/**
 * Passes every call on unchanged, and notes in the request's {@see OverLimitWait} each answer that refuses for a rate
 * limit (429, docs/design.md SEC-48) with the wait its `Retry-After` gives, so the page shell can say once how long
 * to wait. Nothing else of the answer is read.
 */
final readonly class OverLimitTransport implements ApiTransport
{
    /** The status of an answer refused for a rate limit. */
    private const int OVER_LIMIT = 429;

    /**
     * @param  ApiTransport  $transport  The transport that makes the calls.
     * @param  OverLimitWait  $wait  The request's note of the wait.
     */
    public function __construct(private ApiTransport $transport, private OverLimitWait $wait) {}

    /**
     * Send one call, and note its wait where it was refused for a rate limit.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  The body, or null for none.
     * @param  array<string, string>  $headers  The headers the operation takes.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers): Response
    {
        return $this->noted($this->transport->send($method, $path, $query, $body, $headers));
    }

    /**
     * Send several reads at once, and note the wait of each refused for a rate limit.
     *
     * @param  array<array-key, PendingCall<mixed>>  $calls  The reads, each under its own key.
     * @return array<array-key, Response> Every key's answer.
     */
    #[\Override]
    public function sendTogether(array $calls): array
    {
        return array_map($this->noted(...), $this->transport->sendTogether($calls));
    }

    /**
     * An answer, its wait noted where it was refused for a rate limit.
     *
     * @param  Response  $response  The answer.
     */
    private function noted(Response $response): Response
    {
        if ($response->status() === self::OVER_LIMIT) {
            $after = trim($response->header('Retry-After'));
            $this->wait->note(ctype_digit($after) ? (int) $after : null);
        }

        return $response;
    }
}
