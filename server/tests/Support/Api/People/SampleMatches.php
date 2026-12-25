<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

/**
 * A list's items answered with no page, for the route walk's own test.
 */
final readonly class SampleMatches
{
    /**
     * @param  list<string>  $items  Some matches.
     */
    public function __construct(
        public array $items,
    ) {}
}
