<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

/**
 * One page of a discount code's claims, the newest first (docs/design.md PAY-17, API-5).
 */
final readonly class DiscountCodeClaimList
{
    /**
     * @param  list<DiscountCodeClaim>  $items  The claims, the newest first, released ones included.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
