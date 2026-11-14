<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\ApiTransport;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;

/**
 * A transport that answers each call by its method and path, as a test scripts them, and records every
 * call with what it sent. A route given several answers gives them in order and then keeps giving the
 * last, so a page that asks twice in one request, or the menu that asks on every page, needs one answer.
 * A call nobody scripted fails the test.
 */
final class RoutedApiTransport implements ApiTransport
{
    /** @var array<string, list<array{0: int, 1: string}>> The answers still to give, by method and path. */
    private array $answers = [];

    /** @var array<string, array{0: int, 1: string}> The answers given to a route nothing is scripted for, by method and path. */
    private array $fallbacks = [];

    /** @var list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>|string|null, headers: array<string, string>}> The calls made, in order. */
    public array $calls = [];

    /**
     * Script an answer for a route.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
     */
    public function answer(string $method, string $path, int $status, ?array $body = null): self
    {
        $this->answers[$method.' '.$path][] = [$status, $body === null ? '' : (string) json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];

        return $this;
    }

    /**
     * Give a route this answer whenever the test scripts nothing for it: what every page reads, such as
     * the organization, which a test scripts itself only to say something else.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
     */
    public function fallback(string $method, string $path, int $status, ?array $body = null): self
    {
        $this->fallbacks[$method.' '.$path] = [$status, $body === null ? '' : (string) json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];

        return $this;
    }

    /**
     * Record the call and give its route's next answer.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  The body.
     * @param  array<string, string>  $headers  The operation's headers.
     *
     * @throws \LogicException When the test scripted no answer for the route.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, array|string|null $body, array $headers): Response
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body, 'headers' => $headers];
        $route = $method.' '.$path;
        $queued = $this->answers[$route] ?? (isset($this->fallbacks[$route]) ? [$this->fallbacks[$route]] : []);
        if ($queued === []) {
            throw new \LogicException("The fake transport has no answer for {$route}.");
        }
        if (count($queued) > 1 && isset($this->answers[$route])) {
            array_shift($this->answers[$route]);
        }
        [$status, $answer] = $queued[0];

        return new Response(new PsrResponse($status, ['Content-Type' => 'application/json'], $answer));
    }

    /**
     * The calls made to one route, in order.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @return list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>|string|null, headers: array<string, string>}>
     */
    public function callsTo(string $method, string $path): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $call['method'] === $method && $call['path'] === $path));
    }
}
