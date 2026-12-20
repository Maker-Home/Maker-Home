<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\ApiTransport;
use App\Services\Api\BrowserHandle;
use App\Services\Api\HttpApiTransport;
use Illuminate\Http\Client\Response;

/**
 * A transport that answers each operation by its method and path, as a test scripts it, and records
 * every call whole: its query, its body and its headers. Every answer scripted is one the contract gives
 * ({@see ContractAnswers}), or the test fails as it scripts it. An answer scripted with {@see respond()} is
 * given once, in order; one scripted with {@see always()} is given to every call after the scripted ones
 * run out; one scripted with {@see alwaysFor()} is given to every call that asks its query, before either.
 * A call nobody scripted fails the test.
 *
 * An answer scripted with {@see respondWithHeaders()} carries headers, as the server's does: on a call
 * marked first-party, the browser's handle it gives reaches the holder of the handle as a real answer's
 * would, and the call is recorded with the handle it sent ({@see ScriptedHeaders}).
 */
final class ScriptedApiTransport implements ApiTransport
{
    use RespondsTogetherInTurn;

    /** @var list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>|string|null, headers: array<string, string>}> The calls made, in order. */
    public array $calls = [];

    /** @var array<string, list<array{0: int, 1: string, 2: array<string, string>}>> The answers given once, by method and path. */
    private array $once = [];

    /** @var array<string, array{0: int, 1: string, 2: array<string, string>}> The answers given every time, by method and path. */
    private array $standing = [];

    /** @var array<string, array{0: int, 1: string, 2: array<string, string>}> The answers given every time a call asks one query, by method, path and query. */
    private array $byQuery = [];

    /** The holder of the browser's handle a test named; null for the application's. */
    private ?BrowserHandle $handle = null;

    /** @var list<\Closure(string, string): void> What looks at each call before it is answered, given its method and path. */
    private array $observers = [];

    /**
     * Look at each call before it is answered, as the server would be in the middle of answering it: to
     * read what the frontend has written by then.
     *
     * @param  \Closure(string, string): void  $observer  Given each call's method and path.
     */
    public function observe(\Closure $observer): self
    {
        $this->observers[] = $observer;

        return $this;
    }

    /**
     * Script one answer to one call.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<string, mixed>|null  $body  The answer's JSON; null for no body.
     */
    public function respond(string $method, string $path, int $status, ?array $body = null): self
    {
        $this->once[$method.' '.$path][] = self::given($method, $path, $status, $body);

        return $this;
    }

    /**
     * Script one answer to one call with these headers, as the server answers them: the browser's
     * handle (`MH-Browser-Session`) among them reaches the holder of the handle when the call is marked
     * first-party. The status and the body are held to the contract.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<string, mixed>|null  $body  The answer's JSON; null for no body.
     * @param  array<string, string>  $headers  The answer's headers beyond its content type.
     *
     * @throws \LogicException When the contract does not give it.
     */
    public function respondWithHeaders(string $method, string $path, int $status, ?array $body, array $headers): self
    {
        $this->once[$method.' '.$path][] = self::given($method, $path, $status, $body, $headers);

        return $this;
    }

    /**
     * Keep the handles answers give in this holder, and send the one it holds, in place of the
     * application's: for a test that builds its own holder.
     *
     * @param  BrowserHandle  $handle  The holder.
     */
    public function keepingHandlesIn(BrowserHandle $handle): self
    {
        $this->handle = $handle;

        return $this;
    }

    /**
     * Script one answer the contract gives but for a value outside one of its lists, as a newer server
     * may answer with a value added to a list: for a test of how a screen shows a value the client does
     * not know. Every other part of the answer is held to the contract.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<string, mixed>  $body  The answer's JSON.
     *
     * @throws \LogicException When the contract does not give it, a list aside.
     */
    public function respondWithAValueAdded(string $method, string $path, int $status, array $body): self
    {
        $json = (string) json_encode($body, JSON_THROW_ON_ERROR);
        ContractAnswers::assertGiven($method, $path, $status, $json, listsMayGrow: true);
        $this->once[$method.' '.$path][] = [$status, $json, []];

        return $this;
    }

    /**
     * Script one answer the contract does not give, for a test of how the frontend meets a server that
     * answers wrongly: a broken answer it cannot read. Nothing else is scripted this way.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<string, mixed>|null  $body  The answer's JSON; null for no body.
     */
    public function respondOutsideTheContract(string $method, string $path, int $status, ?array $body = null): self
    {
        $this->once[$method.' '.$path][] = [$status, $body === null ? '' : (string) json_encode($body, JSON_THROW_ON_ERROR), []];

        return $this;
    }

    /**
     * Script the answer the frontend's own transport gives one write that was sent and not answered: the
     * 504 `unexpected` that says it may have gone through ({@see HttpApiTransport::mayHaveGoneThrough()}).
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     */
    public function cutOff(string $method, string $path): self
    {
        $response = HttpApiTransport::mayHaveGoneThrough();
        $this->once[$method.' '.$path][] = [$response->status(), $response->body(), []];

        return $this;
    }

    /**
     * Script the answer to every call of one operation.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<string, mixed>|null  $body  The answer's JSON; null for no body.
     */
    public function always(string $method, string $path, int $status, ?array $body = null): self
    {
        $this->standing[$method.' '.$path] = self::given($method, $path, $status, $body);

        return $this;
    }

    /**
     * Script the answer to every call of one operation that asks this query, given before any other scripted
     * for the operation: one list of several read at once, each with its own filter.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields, as the call sends them.
     * @param  int  $status  The answer's status.
     * @param  array<string, mixed>|null  $body  The answer's JSON; null for no body.
     */
    public function alwaysFor(string $method, string $path, array $query, int $status, ?array $body = null): self
    {
        $this->byQuery[self::queryKey($method, $path, $query)] = self::given($method, $path, $status, $body);

        return $this;
    }

    /**
     * The key an answer scripted for a query is kept under: the method, the path and the query in key order.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  array<string, string>  $query  The query's fields.
     */
    private static function queryKey(string $method, string $path, array $query): string
    {
        ksort($query);

        return $method.' '.$path.'?'.http_build_query($query);
    }

    /**
     * An answer as it is kept, once the contract is found to give it ({@see ContractAnswers}).
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  int  $status  The status.
     * @param  array<string, mixed>|null  $body  The JSON; null for no body.
     * @param  array<string, string>  $headers  The headers beyond its content type.
     * @return array{0: int, 1: string, 2: array<string, string>}
     *
     * @throws \LogicException When the contract does not give it.
     */
    private static function given(string $method, string $path, int $status, ?array $body, array $headers = []): array
    {
        $json = $body === null ? '' : (string) json_encode($body, JSON_THROW_ON_ERROR);
        ContractAnswers::assertGiven($method, $path, $status, $json);

        return [$status, $json, $headers];
    }

    /**
     * Record the call and give its answer.
     *
     * On a call marked first-party it is recorded with the handle it sent, and the handle its answer
     * gives is kept ({@see ScriptedHeaders}).
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  The body.
     * @param  array<string, string>  $headers  The operation's headers.
     *
     * @throws \LogicException When the test scripted no answer for the call.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, array|string|null $body, array $headers): Response
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body, 'headers' => ScriptedHeaders::sent($headers, $this->handle)];
        foreach ($this->observers as $observer) {
            $observer($method, $path);
        }
        $key = $method.' '.$path;
        $response = $this->byQuery[self::queryKey($method, $path, $query)] ?? (isset($this->once[$key]) && $this->once[$key] !== [] ? array_shift($this->once[$key]) : ($this->standing[$key] ?? null));
        if ($response === null) {
            throw new \LogicException("The test scripted no answer for {$key}.");
        }

        return ScriptedHeaders::respond($headers, $this->handle, $response[0], $response[1], $response[2]);
    }

    /**
     * The calls made to one operation.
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
