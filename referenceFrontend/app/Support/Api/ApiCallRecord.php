<?php

declare(strict_types=1);

namespace App\Support\Api;

/**
 * One call a page made to the API, as the development bar shows it (docs/design.md D236, R571): the
 * operation, the method and path, the status, a refusal's code, the time it took and the server's id for
 * it. It holds nothing secret and no body: the path's own ids, the query's names without their values,
 * and no header's value but the server's request id. Where the call can be opened (D275, R665), it holds
 * the id it is kept under for the session that made it, and nothing more of it.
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
    ) {}

    /**
     * The same record, kept under an id.
     *
     * @param  string  $keptId  The id it is kept under.
     */
    public function keptAs(string $keptId): self
    {
        return new self($this->operation, $this->method, $this->path, $this->queryNames, $this->status, $this->refusalCode,
            $this->milliseconds, $this->requestId, $this->beforeRedirect, $keptId);
    }

    /**
     * Whether the call was refused or failed.
     */
    public function failed(): bool
    {
        return $this->status >= 400;
    }

    /**
     * The record as plain values, to keep in the session for the next page.
     *
     * @return array{operation: string, method: string, path: string, queryNames: list<string>, status: int, refusalCode: ?string, milliseconds: int, requestId: ?string, keptId: ?string}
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
        );
    }
}
