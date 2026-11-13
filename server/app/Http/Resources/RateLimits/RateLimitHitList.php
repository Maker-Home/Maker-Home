<?php

declare(strict_types=1);

namespace App\Http\Resources\RateLimits;

/**
 * One page of what is being limited now (docs/design.md SEC-7, API-5).
 */
final readonly class RateLimitHitList
{
    /**
     * @param  list<RateLimitHit>  $items  The hits, the most recently limited first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
