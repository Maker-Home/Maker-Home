<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\ApiTransport;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;

/**
 * A transport that answers each call by its method and path, as a test scripts it, and records every
 * call whole: its query, its body and its headers. An answer scripted with {@see answer()} is given
 * once, in the order scripted; one scripted with {@see always()} is given to every call that has no
 * answer waiting. A call nothing is scripted for fails the test, naming it.
 */
final class ScriptedApi implements ApiTransport
{
    /** @var list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>|string|null, headers: array<string, string>}> The calls made, in order. */
    public array $calls = [];

    /** @var array<string, list<array{0: int, 1: string}>> The answers to give once, by method and path. */
    private array $once = [];

    /** @var array<string, array{0: int, 1: string}> The answers to give every time, by method and path. */
    private array $always = [];

    /**
     * Give one call this answer, once.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
     */
    public function answer(string $method, string $path, int $status, ?array $body = null): self
    {
        $this->once[$method.' '.$path][] = [$status, self::encode($body)];

        return $this;
    }

    /**
     * Give every call this answer, when none is waiting for it once.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
     */
    public function always(string $method, string $path, int $status, ?array $body = null): self
    {
        $this->always[$method.' '.$path] = [$status, self::encode($body)];

        return $this;
    }

    /**
     * Record the call and give its answer.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  The body.
     * @param  array<string, string>  $headers  The operation's headers.
     *
     * @throws \LogicException When nothing is scripted for the call.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, array|string|null $body, array $headers): Response
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body, 'headers' => $headers];
        $key = $method.' '.$path;
        $waiting = $this->once[$key] ?? [];
        $answer = $waiting !== [] ? array_shift($waiting) : ($this->always[$key] ?? throw new \LogicException('Nothing is scripted for '.$key.'.'));
        $this->once[$key] = $waiting;

        return new Response(new PsrResponse($answer[0], ['Content-Type' => 'application/json'], $answer[1]));
    }

    /**
     * The calls made to one method and path, in order.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @return list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>|string|null, headers: array<string, string>}>
     */
    public function callsTo(string $method, string $path): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $call['method'] === $method && $call['path'] === $path));
    }

    /**
     * A body as JSON.
     *
     * @param  array<array-key, mixed>|null  $body  The body; null for none.
     */
    private static function encode(?array $body): string
    {
        return $body === null ? '' : (string) json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
