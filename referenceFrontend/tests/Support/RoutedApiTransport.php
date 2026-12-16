<?php

declare(strict_types=1);

namespace Tests\Support;

use App\ApiClient\ApiTransport;
use App\Services\Api\BrowserHandle;
use App\Services\Api\HttpApiTransport;
use Illuminate\Http\Client\Response;

/**
 * A transport that answers each call by its method and path, as a test scripts them, and records every
 * call with what it sent. A route given several answers gives them in order and then keeps giving the
 * last, so a page that asks twice in one request, or the menu that asks on every page, needs one answer.
 * A call nobody scripted fails the test. Every answer scripted is one the contract gives
 * ({@see ContractAnswers}), or the test fails as it scripts it, but for the two that say they are not.
 * Answers scripted with {@see respondTo()} are given to a call of that method, path and query, in order
 * and then the last again, before any scripted by method and path: two calls of one route sent together
 * take their answers by what they ask, not by the order they are sent in.
 *
 * An answer scripted with {@see respondWithHeaders()} carries headers, as the server's does: on a call
 * marked first-party, the browser's handle it gives reaches the holder of the handle as a real answer's
 * would, each time it is given, and the call is recorded with the handle it sent ({@see ScriptedHeaders}).
 */
final class RoutedApiTransport implements ApiTransport
{
    use GivesIncludes;
    use RespondsTogetherInTurn;
    use ScriptsSessionPages;

    /** @var array<string, list<array{0: int, 1: string, 2: array<string, string>}>> The answers still to give, by method and path. */
    private array $responses = [];

    /** @var array<string, list<array{0: int, 1: string, 2: array<string, string>}>> The answers still to give, by method, path and query. */
    private array $byQuery = [];

    /** @var array<string, array{0: int, 1: string, 2: array<string, string>}> The answers given to a route nothing is scripted for, by method and path. */
    private array $fallbacks = [];

    /** The holder of the browser's handle a test named; null for the application's. */
    private ?BrowserHandle $handle = null;

    /** @var list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>|string|null, headers: array<string, string>}> The calls made, in order. */
    public array $calls = [];

    /**
     * Every answer waiting, as JSON, for {@see ScriptsSessionPages}.
     *
     * @return list<string>
     */
    #[\Override]
    private function waitingBodies(): array
    {
        return array_map(static fn (array $answer): string => $answer[1], [...array_merge(...array_values($this->responses)), ...array_values($this->fallbacks)]);
    }

    /**
     * Script an answer for a route.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
     */
    public function respond(string $method, string $path, int $status, ?array $body = null): self
    {
        $this->responses[$method.' '.$path][] = self::given($method, $path, $status, $body, false);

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
        $this->responses[$method.' '.$path][] = [$response->status(), $response->body(), []];

        return $this;
    }

    /**
     * Script an answer for a call of a route that asks this query, given before any scripted for the route.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields, as the call sends them.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
     */
    public function respondTo(string $method, string $path, array $query, int $status, ?array $body = null): self
    {
        $this->byQuery[self::queryKey($method, $path, $query)][] = self::given($method, $path, $status, $body, false);

        return $this;
    }

    /**
     * Script an answer for a route with these headers, as the server answers them: the browser's handle
     * (`MH-Browser-Session`) among them reaches the holder of the handle when the call is marked
     * first-party. The status and the body are held to the contract.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
     * @param  array<string, string>  $headers  The answer's headers beyond its content type.
     */
    public function respondWithHeaders(string $method, string $path, int $status, ?array $body, array $headers): self
    {
        $this->responses[$method.' '.$path][] = self::given($method, $path, $status, $body, false, $headers);

        return $this;
    }

    /**
     * Script a file for a route, as the server answers one: its bytes, the type it says they are, and an
     * attachment under a name. The contract must give the route a 200 with no JSON body.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  string  $bytes  The file's bytes.
     * @param  string  $mediaType  The type the server says they are.
     * @param  string  $name  The name it is saved under.
     */
    public function respondWithFile(string $method, string $path, string $bytes, string $mediaType, string $name): self
    {
        ContractAnswers::assertGiven($method, $path, 200, '');
        $this->responses[$method.' '.$path][] = [200, $bytes, ['Content-Type' => $mediaType, 'Content-Disposition' => 'attachment; filename="'.$name.'"']];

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
     * Script an answer the contract gives but for a value outside one of its lists, as a newer server
     * may answer with a value added to a list: for a test of how a screen shows a value the client does
     * not know. Every other part of the answer is held to the contract.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>  $body  The answer's JSON body.
     */
    public function respondWithAValueAdded(string $method, string $path, int $status, array $body): self
    {
        $this->responses[$method.' '.$path][] = self::given($method, $path, $status, $body, true);

        return $this;
    }

    /**
     * Script an answer the contract does not give, for a test of how a screen meets a server that
     * answers wrongly: a broken answer it cannot read. Nothing else is scripted this way.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  int  $status  The answer's status.
     * @param  array<array-key, mixed>|null  $body  The answer's JSON body; null for none.
     */
    public function respondOutsideTheContract(string $method, string $path, int $status, ?array $body = null): self
    {
        $this->responses[$method.' '.$path][] = [$status, $body === null ? '' : (string) json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), []];

        return $this;
    }

    /**
     * Forget every answer scripted and not yet given, keeping the answers given to a route nothing is
     * scripted for: a test that draws a page a second time scripts its answers again from the start.
     */
    public function forgetResponses(): void
    {
        $this->responses = [];
        $this->byQuery = [];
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
        $this->fallbacks[$method.' '.$path] = self::given($method, $path, $status, $body, false);

        return $this;
    }

    /**
     * An answer as it is kept, once the contract is found to give it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @param  int  $status  The status.
     * @param  array<array-key, mixed>|null  $body  The JSON body; null for none.
     * @param  bool  $listsMayGrow  Whether a value outside its list of allowed values is let through.
     * @param  array<string, string>  $headers  The headers beyond its content type.
     * @return array{0: int, 1: string, 2: array<string, string>}
     *
     * @throws \LogicException When the contract does not give it.
     */
    private static function given(string $method, string $path, int $status, ?array $body, bool $listsMayGrow, array $headers = []): array
    {
        $json = $body === null ? '' : (string) json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        ContractAnswers::assertGiven($method, $path, $status, $json, $listsMayGrow);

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
     * Record the call and give its route's next answer.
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
     * @throws \LogicException When the test scripted no answer for the route.
     */
    #[\Override]
    public function send(string $method, string $path, array $query, array|string|null $body, array $headers): Response
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body, 'headers' => ScriptedHeaders::sent($headers, $this->handle)];
        $route = $method.' '.$path;
        $byQuery = self::queryKey($method, $path, $query);
        if (($this->byQuery[$byQuery] ?? []) !== []) {
            [$status, $response, $answerHeaders] = count($this->byQuery[$byQuery]) > 1 ? array_shift($this->byQuery[$byQuery]) : $this->byQuery[$byQuery][0];

            return ScriptedHeaders::respond($headers, $this->handle, $status, $response, $answerHeaders);
        }
        [$status, $response, $answerHeaders] = $this->takeResponse($method, $path) ?? throw new \LogicException("The fake transport has no answer for {$route}.");

        return ScriptedHeaders::respond($headers, $this->handle, $status, $this->withIncludes($path, $query, $status, $response), $answerHeaders);
    }

    /**
     * The answer a route would give next, left to give; null where nothing is scripted for it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @return array{0: int, 1: string, 2: array<string, string>}|null
     */
    #[\Override]
    private function peekResponse(string $method, string $path): ?array
    {
        $route = $method.' '.$path;

        return ($this->responses[$route] ?? [])[0] ?? $this->fallbacks[$route] ?? null;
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
        foreach ([...array_keys($this->responses), ...array_keys($this->fallbacks)] as $key) {
            if (str_starts_with($key, $method.' ')) {
                $paths[] = substr($key, strlen($method) + 1);
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * The answer of a route, taken: the next of those scripted, the last kept, or else its fallback; null
     * where nothing is scripted for it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path.
     * @return array{0: int, 1: string, 2: array<string, string>}|null
     */
    #[\Override]
    private function takeResponse(string $method, string $path): ?array
    {
        $route = $method.' '.$path;
        $queued = $this->responses[$route] ?? (isset($this->fallbacks[$route]) ? [$this->fallbacks[$route]] : []);
        if ($queued === []) {
            return null;
        }
        if (count($queued) > 1 && isset($this->responses[$route])) {
            array_shift($this->responses[$route]);
        }

        return $queued[0];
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
}
