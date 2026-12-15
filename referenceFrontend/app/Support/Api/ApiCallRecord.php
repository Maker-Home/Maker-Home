<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Services\Api\ApiCallStarts;

/**
 * One call a page made to the API, as the development bar shows it (docs/design.md D236, R571): the
 * operation, the method and path, the status, a refusal's code, the time it took and the server's id for
 * it. It holds nothing secret and no body: the path's own ids, the query's names without their values,
 * and no header's value but the server's request id. Where the call can be opened (D275, R665), it holds
 * the id it is kept under for the session that made it, and nothing more of it.
 *
 * A call sent with others in one round (App\ApiClient\ApiPool) holds its round's number in the request,
 * how many calls the round sent, and how long the page waited for the round: its own time is then the
 * call's own transfer, and the page waited for the round once, not for the sum of its calls.
 *
 * Where the answer said how the server spent its time ({@see ServerTiming}), it holds the server's time
 * whole and before its API's steps began, the time of its statements and their count; each is null where
 * the answer said nothing of it, as one the frontend made itself.
 *
 * It holds when the call went out, measured from the start of the request that made it, so the bar can
 * place it on the request's timeline: a call sent alone when the client sent it, and a call of a round
 * when the pool sent it ({@see ApiCallStarts}).
 */
final readonly class ApiCallRecord
{
    /**
     * @param  string  $operation  The operation's id as the contract names it; empty where it is not known.
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place and no query.
     * @param  list<string>  $queryNames  The names of the query's fields, in the order sent.
     * @param  int  $status  The status of the answer the page was given.
     * @param  ?string  $refusalCode  The refusal's code, where the answer was a refusal.
     * @param  int  $milliseconds  How long the call took, in whole milliseconds.
     * @param  ?string  $requestId  The server's id for the call, which its log lines carry; null where the
     *                              answer gave none (a call the frontend did not make, or answered itself).
     * @param  bool  $beforeRedirect  Whether it was made by the request that sent the browser to this page.
     * @param  ?string  $keptId  The id the call is kept under, to be opened (App\Services\Api\KeptApiCalls);
     *                           null where it is not kept.
     * @param  ?int  $round  The number in its request of the round it was sent in with others; null for a
     *                       call sent alone through the client.
     * @param  int  $roundSize  How many calls its round sent together, as one sliding window of which at most the
     *                          frontend's concurrency are in flight at once; 0 for a call sent alone through the client.
     * @param  int  $roundMilliseconds  How long the page waited for its round, in whole milliseconds; 0 for
     *                                  a call sent alone through the client.
     * @param  ?float  $serverMilliseconds  The server's own time for the call, its boot included.
     * @param  ?float  $bootMilliseconds  The server's time before its API's steps began.
     * @param  ?float  $databaseMilliseconds  The time of the statements the server ran for the call.
     * @param  ?int  $statements  How many statements the server ran for the call.
     * @param  ?float  $startedMilliseconds  When the call went out, in milliseconds from the start of the
     *                                       request that made it; null where that is not known, as for a
     *                                       call that was not made.
     */
    public function __construct(
        public string $operation,
        public string $method,
        public string $path,
        public array $queryNames,
        public int $status,
        public ?string $refusalCode,
        public int $milliseconds,
        public ?string $requestId,
        public bool $beforeRedirect = false,
        public ?string $keptId = null,
        public ?int $round = null,
        public int $roundSize = 0,
        public int $roundMilliseconds = 0,
        public ?float $serverMilliseconds = null,
        public ?float $bootMilliseconds = null,
        public ?float $databaseMilliseconds = null,
        public ?int $statements = null,
        public ?float $startedMilliseconds = null,
    ) {}

    /**
     * The same record, with what the server said of its time.
     *
     * @param  ?ServerTiming  $timing  What the answer's header said; null where it said nothing.
     */
    public function timedBy(?ServerTiming $timing): self
    {
        if ($timing === null) {
            return $this;
        }

        return new self($this->operation, $this->method, $this->path, $this->queryNames, $this->status, $this->refusalCode,
            $this->milliseconds, $this->requestId, $this->beforeRedirect, $this->keptId, $this->round, $this->roundSize, $this->roundMilliseconds,
            $timing->bootMilliseconds + $timing->appMilliseconds, $timing->bootMilliseconds, $timing->databaseMilliseconds, $timing->statements, $this->startedMilliseconds);
    }

    /**
     * The same record, kept under an id.
     *
     * @param  string  $keptId  The id it is kept under.
     */
    public function keptAs(string $keptId): self
    {
        return new self($this->operation, $this->method, $this->path, $this->queryNames, $this->status, $this->refusalCode,
            $this->milliseconds, $this->requestId, $this->beforeRedirect, $keptId, $this->round, $this->roundSize, $this->roundMilliseconds,
            $this->serverMilliseconds, $this->bootMilliseconds, $this->databaseMilliseconds, $this->statements, $this->startedMilliseconds);
    }

    /**
     * The time the call spent between the frontend and the server, outside the server's own: its time
     * less the server's, never below nought.
     *
     * @return ?float Null where the server did not say its time.
     */
    public function wireMilliseconds(): ?float
    {
        return $this->serverMilliseconds === null ? null : max(0.0, $this->milliseconds - $this->serverMilliseconds);
    }

    /**
     * Whether the call was refused or failed: an answer of status 400 or above, or no answer at all
     * (status 0, a call that was not made or not answered).
     */
    public function failed(): bool
    {
        return $this->status === 0 || $this->status >= 400;
    }

    /**
     * The record as plain values, to keep in the session for the next page.
     *
     * @return array{operation: string, method: string, path: string, queryNames: list<string>, status: int, refusalCode: ?string, milliseconds: int, requestId: ?string, keptId: ?string, round: ?int, roundSize: int, roundMilliseconds: int, serverMilliseconds: ?float, bootMilliseconds: ?float, databaseMilliseconds: ?float, statements: ?int, startedMilliseconds: ?float}
     */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation,
            'method' => $this->method,
            'path' => $this->path,
            'queryNames' => $this->queryNames,
            'status' => $this->status,
            'refusalCode' => $this->refusalCode,
            'milliseconds' => $this->milliseconds,
            'requestId' => $this->requestId,
            'keptId' => $this->keptId,
            'round' => $this->round,
            'roundSize' => $this->roundSize,
            'roundMilliseconds' => $this->roundMilliseconds,
            'serverMilliseconds' => $this->serverMilliseconds,
            'bootMilliseconds' => $this->bootMilliseconds,
            'databaseMilliseconds' => $this->databaseMilliseconds,
            'statements' => $this->statements,
            'startedMilliseconds' => $this->startedMilliseconds,
        ];
    }

    /**
     * A record kept in the session by the request before, read back as made before the redirect.
     *
     * @param  array<array-key, mixed>  $kept  What the session held for one call.
     * @return ?self Null for anything not of the shape {@see toArray()} writes.
     */
    public static function carried(array $kept): ?self
    {
        $names = $kept['queryNames'] ?? null;
        if (! is_string($kept['operation'] ?? null) || ! is_string($kept['method'] ?? null) || ! is_string($kept['path'] ?? null)
            || ! is_array($names) || ! is_int($kept['status'] ?? null) || ! is_int($kept['milliseconds'] ?? null)) {
            return null;
        }
        $code = $kept['refusalCode'] ?? null;
        $requestId = $kept['requestId'] ?? null;
        $keptId = $kept['keptId'] ?? null;
        $round = $kept['round'] ?? null;
        $roundSize = $kept['roundSize'] ?? null;
        $roundMilliseconds = $kept['roundMilliseconds'] ?? null;
        $server = $kept['serverMilliseconds'] ?? null;
        $boot = $kept['bootMilliseconds'] ?? null;
        $database = $kept['databaseMilliseconds'] ?? null;
        $statements = $kept['statements'] ?? null;
        $started = $kept['startedMilliseconds'] ?? null;

        return new self(
            $kept['operation'],
            $kept['method'],
            $kept['path'],
            array_values(array_filter($names, 'is_string')),
            $kept['status'],
            is_string($code) ? $code : null,
            $kept['milliseconds'],
            is_string($requestId) ? $requestId : null,
            true,
            is_string($keptId) ? $keptId : null,
            is_int($round) ? $round : null,
            is_int($roundSize) ? $roundSize : 0,
            is_int($roundMilliseconds) ? $roundMilliseconds : 0,
            is_float($server) || is_int($server) ? (float) $server : null,
            is_float($boot) || is_int($boot) ? (float) $boot : null,
            is_float($database) || is_int($database) ? (float) $database : null,
            is_int($statements) ? $statements : null,
            is_float($started) || is_int($started) ? (float) $started : null,
        );
    }
}
