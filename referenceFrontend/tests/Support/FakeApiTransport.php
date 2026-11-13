<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\ApiTransport;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;

/**
 * A transport that answers each call with the next status and body a test gives, and records the calls.
 */
final class FakeApiTransport implements ApiTransport
{
    /** @var list<array{method: string, path: string}> The calls made, in order. */
    public array $calls = [];

    /** @var list<array{query: array<string, string>, body: array<string, mixed>|string|null}> What each call sent, in the order the calls were made. */
    public array $sent = [];

    /**
     * @param  list<array{0: int, 1: string}>  $answers  Each answer's status and JSON body, in order.
     */
    public function __construct(private array $answers = []) {}

    /**
     * Record the call and give the next answer.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  The body.
     * @param  array<string, string>  $headers  The operation's headers.
     *
     * @throws \LogicException When the test scripted no more answers.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, array|string|null $body, array $headers): Response
    {
        $this->calls[] = ['method' => $method, 'path' => $path];
        $this->sent[] = ['query' => $query, 'body' => $body];
        [$status, $answer] = array_shift($this->answers) ?? throw new \LogicException('The fake transport was called more than it was scripted for.');

        return new Response(new PsrResponse($status, ['Content-Type' => 'application/json'], $answer));
    }
}
