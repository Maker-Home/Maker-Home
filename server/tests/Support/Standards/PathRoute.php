<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * One route as the path rule judges it ({@see PathRule}).
 */
final readonly class PathRoute
{
    /**
     * @param  string  $method  The method.
     * @param  string  $path  The path after `/api/v1`, such as `/sessions/{sessionId}/publish`.
     * @param  string  $operationId  The operation's id.
     * @param  bool  $firstParty  Whether only a first-party frontend calls it.
     * @param  bool  $respondsWithPage  Whether its GET answers a page of `items`.
     */
    public function __construct(
        public string $method,
        public string $path,
        public string $operationId,
        public bool $firstParty = false,
        public bool $respondsWithPage = false,
    ) {}

    /**
     * Its segments.
     *
     * @return list<string>
     */
    public function segments(): array
    {
        $path = trim($this->path, '/');

        return $path === '' ? [] : explode('/', $path);
    }

    /**
     * The address of its first segments, each id written `*`, with a leading slash.
     *
     * @param  int  $length  How many segments.
     */
    public function url(int $length): string
    {
        return '/'.implode('/', array_map(static fn (string $segment): string => PathRule::isId($segment) ? '*' : $segment, array_slice($this->segments(), 0, $length)));
    }

    /**
     * How a finding names it.
     */
    public function label(): string
    {
        return "{$this->operationId} ({$this->method} {$this->path})";
    }
}
