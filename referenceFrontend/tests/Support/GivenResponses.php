<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\ApiTransport;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Response;

/**
 * A transport that answers each call with the next answer the test gave it, whatever the call, outside
 * the contract: for a test of what is kept of a call whatever it holds. Each answer carries the record
 * of its transfer as Laravel's HTTP client gives it, with the request as it went out: the call's method,
 * address and body, and the headers the test names for it beside the operation's own.
 */
final class GivenResponses implements ApiTransport
{
    use RespondsTogetherInTurn;

    /** @var list<array{status: int, headers: array<string, string>, body: string}> The answers still to give, in order. */
    private array $responses = [];

    /**
     * @param  array<string, string>  $sentHeaders  The headers each request went out with, beside the
     *                                              operation's own: a token, a key, a cookie.
     */
    public function __construct(private readonly array $sentHeaders = []) {}

    /**
     * Give the next call this answer.
     *
     * @param  int  $status  Its status.
     * @param  array<string, string>  $headers  Its headers.
     * @param  string  $body  Its body, as bytes.
     */
    public function give(int $status, array $headers, string $body): self
    {
        $this->responses[] = ['status' => $status, 'headers' => $headers, 'body' => $body];

        return $this;
    }

    /**
     * Answer the call with the next answer given.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  The body.
     * @param  array<string, string>  $headers  The operation's headers.
     *
     * @throws \LogicException When no answer is left to give.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers): Response
    {
        $answer = array_shift($this->responses) ?? throw new \LogicException("No answer was given for {$method} {$path}.");
        unset($headers[self::FIRST_PARTY], $headers[self::KEY_ONLY]);
        $sent = new PsrRequest(
            $method,
            'https://api.mh.test'.$path.($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986)),
            [...$this->sentHeaders, ...$headers],
            is_array($body) ? (string) json_encode($body) : $body,
        );
        $psr = new PsrResponse($answer['status'], $answer['headers'], $answer['body']);
        $response = new Response($psr);
        $response->transferStats = new TransferStats($sent, $psr);

        return $response;
    }
}
