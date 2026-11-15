<?php

declare(strict_types=1);

namespace App\Http\Resources\ServiceHoldings;

/**
 * One page of holdings of extra services, the oldest first (docs/design.md SVC-7, API-5). A holding the
 * caller may not be given is left out.
 */
final readonly class ServiceHoldingList
{
    /**
     * @param  list<ServiceHolding>  $items  The holdings, the oldest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
