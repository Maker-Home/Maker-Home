<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\ApiTransport;
use App\Services\Api\BrowserHandle;
use App\Services\Api\HttpApiTransport;
use Illuminate\Http\Client\Response;

/**
 * A transport that answers each call by its method and path, as a test scripts it, and records every
 * call whole: its query, its body and its headers. Every answer scripted is one the contract gives
 * ({@see ContractAnswers}), or the test fails as it scripts it. An answer scripted with {@see respond()} is
 * given once, in the order scripted; one scripted with {@see always()} is given to every call that has no
 * answer waiting. A call nothing is scripted for fails the test, naming it. An answer scripted with
 * {@see respondTo()} is given once to a call of that method, path and query, before any answer scripted
 * by method and path: two calls of one route sent together take their answers by what they ask, not by
 * the order they are sent in.
 *
 * An answer scripted with {@see respondWithHeaders()} carries headers, as the server's does: on a call
 * marked first-party, the browser's handle it gives reaches the holder of the handle as a real answer's
 * would, and the call is recorded with the handle it sent ({@see ScriptedHeaders}).
 */
final class ScriptedApi implements ApiTransport
{
    use GivesIncludes;
    use RespondsTogetherInTurn;
    use ScriptsSessionPages;

    /** @var list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>|string|null, headers: array<string, string>}> The calls made, in order. */
    public array $calls = [];

    /** @var array<string, list<array{0: int, 1: string, 2: array<string, string>}>> The answers to give once, by method and path. */
    private array $once = [];

    /** @var array<string, list<array{0: int, 1: string, 2: array<string, string>}>> The answers to give once, by method, path and query. */
    private array $byQuery = [];

    /** @var array<string, array{0: int, 1: string, 2: array<string, string>}> The answers to give every time, by method and path. */
    private array $always = [];

    /** The holder of the browser's handle a test named; null for the application's. */
    private ?BrowserHandle $handle = null;

    /**
     * Give one call this answer, once.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
     *
     * @throws \LogicException When the contract does not give it.
     */
    public function respond(string $method, string $path, int $status, ?array $body = null): self
    {
        $this->once[$method.' '.$path][] = self::given($method, $path, $status, $body);

        return $this;
    }

    /**
     * Give one call of this method, path and query this answer, once, before any answer scripted for the
     * method and path alone.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields, as the call sends them.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
     *
     * @throws \LogicException When the contract does not give it.
     */
    public function respondTo(string $method, string $path, array $query, int $status, ?array $body = null): self
    {
        $this->byQuery[self::queryKey($method, $path, $query)][] = self::given($method, $path, $status, $body);

        return $this;
    }

    /**
     * Give one call this answer, once, with these headers, as the server answers them: the browser's
     * handle (`MH-Browser-Session`) among them reaches the holder of the handle when the call is marked
     * first-party. The status and the body are held to the contract.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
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
     * Give one call, once, a file as the server answers it: its bytes, of a type, as an attachment with
     * a name. The operation must be one the contract gives.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  string  $bytes  The file's bytes.
     * @param  string  $mediaType  The type the server says they are.
     * @param  string  $name  The name it is saved under.
     *
     * @throws \LogicException When the contract does not give it.
     */
    public function respondWithFile(string $method, string $path, string $bytes, string $mediaType, string $name): self
    {
        ContractAnswers::assertGiven($method, $path, 200, '');
        $this->once[$method.' '.$path][] = [200, $bytes, ['Content-Type' => $mediaType, 'Content-Disposition' => 'attachment; filename="'.$name.'"']];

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
     * Give one call, once, an answer the contract gives but for a value outside one of its lists, as a
     * newer server may answer with a value added to a list: for a test of how a screen shows a value the
     * client does not know. Every other part of the answer is held to the contract.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>  $body  The answer's JSON body.
     *
     * @throws \LogicException When the contract does not give it, a list aside.
     */
    public function respondWithAValueAdded(string $method, string $path, int $status, array $body): self
    {
        $json = self::encode($body);
        ContractAnswers::assertGiven($method, $path, $status, $json, listsMayGrow: true);
        $this->once[$method.' '.$path][] = [$status, $json, []];

        return $this;
    }

    /**
     * Give one call, once, an answer the contract does not give, for a test of how the frontend meets a
     * server that answers wrongly. Nothing else is scripted this way.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
     */
    public function respondOutsideTheContract(string $method, string $path, int $status, ?array $body = null): self
    {
        $this->once[$method.' '.$path][] = [$status, self::encode($body), []];

        return $this;
    }

    /**
     * Give one write, once, the answer the frontend's own transport gives a write that was sent and not
     * answered: the 504 `unexpected` that says it may have gone through
     * ({@see HttpApiTransport::mayHaveGoneThrough()}).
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
     * Give every call this answer, when none is waiting for it once.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
     *
     * @throws \LogicException When the contract does not give it.
     */
    public function always(string $method, string $path, int $status, ?array $body = null): self
    {
        $this->always[$method.' '.$path] = self::given($method, $path, $status, $body);

        return $this;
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
     * @throws \LogicException When nothing is scripted for the call.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, array|string|null $body, array $headers): Response
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body, 'headers' => ScriptedHeaders::sent($headers, $this->handle)];
        $byQuery = self::queryKey($method, $path, $query);
        if (($this->byQuery[$byQuery] ?? []) !== []) {
            $response = array_shift($this->byQuery[$byQuery]);

            return ScriptedHeaders::respond($headers, $this->handle, $response[0], $response[1], $response[2]);
        }
        $key = $method.' '.$path;
        $response = $this->takeResponse($method, $path) ?? throw new \LogicException('Nothing is scripted for '.$key.'.');

        return ScriptedHeaders::respond($headers, $this->handle, $response[0], $this->withIncludes($path, $query, $response[0], $response[1]), $response[2]);
    }

    /**
     * The answer waiting for a method and path, left waiting; null where nothing is scripted.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @return array{0: int, 1: string, 2: array<string, string>}|null
     */
    #[\Override]
    private function peekResponse(string $method, string $path): ?array
    {
        $key = $method.' '.$path;

        return ($this->once[$key] ?? [])[0] ?? $this->always[$key] ?? null;
    }

    /**
     * The paths an answer is scripted for under one method.
     *
     * @param  string  $method  The HTTP method.
     * @return list<string>
     */
    #[\Override]
    private function scriptedPaths(string $method): array
    {
        $paths = [];
        foreach ([...array_keys($this->once), ...array_keys($this->always)] as $key) {
            if (str_starts_with($key, $method.' ')) {
                $paths[] = substr($key, strlen($method) + 1);
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * The answer waiting for a method and path, taken: one scripted once, in order, or else the one given
     * every time; null where nothing is scripted.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @return array{0: int, 1: string, 2: array<string, string>}|null
     */
    #[\Override]
    private function takeResponse(string $method, string $path): ?array
    {
        $key = $method.' '.$path;
        $waiting = $this->once[$key] ?? [];
        $response = $waiting !== [] ? array_shift($waiting) : ($this->always[$key] ?? null);
        $this->once[$key] = $waiting;

        return $response;
    }

    /**
     * Every answer waiting, as JSON, for {@see ScriptsSessionPages}.
     *
     * @return list<string>
     */
    #[\Override]
    private function waitingBodies(): array
    {
        return array_map(static fn (array $answer): string => $answer[1], [...array_merge(...array_values($this->once)), ...array_values($this->always)]);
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
     * The calls made, in order, but those that read the organization, which the page shell makes on
     * every page for the organization's name: what a page asks beyond that.
     *
     * @return list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>|string|null, headers: array<string, string>}>
     */
    public function callsBesideTheOrganization(): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $call['method'] !== 'GET' || $call['path'] !== '/api/v1/organization'));
    }

    /**
     * An answer as it is kept, once the contract is found to give it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  int  $status  The status.
     * @param  array<array-key, mixed>|null  $body  The JSON body; null for none.
     * @param  array<string, string>  $headers  The headers beyond its content type.
     * @return array{0: int, 1: string, 2: array<string, string>}
     *
     * @throws \LogicException When the contract does not give it.
     */
    private static function given(string $method, string $path, int $status, ?array $body, array $headers = []): array
    {
        $json = self::encode($body);
        ContractAnswers::assertGiven($method, $path, $status, $json);

        return [$status, $json, $headers];
    }

    /**
     * The key of a call by its method, its path and its query, whatever the order of the query's fields.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  array<string, string>  $query  The query's fields.
     */
    private static function queryKey(string $method, string $path, array $query): string
    {
        ksort($query);

        return $method.' '.$path.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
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
