<?php

declare(strict_types=1);

namespace App\Http\Resources\RateLimits;

/**
 * One page of the blocks that hold (docs/design.md SEC-7, API-5).
 */
final readonly class BlockedAddressList
{
    /**
     * @param  list<BlockedAddress>  $items  The blocks, the newest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
