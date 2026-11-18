<?php

declare(strict_types=1);

namespace App\Http\Resources\TeachingOffers;

/**
 * A page of offers to teach (docs/design.md EVT-18), newest first.
 */
final readonly class TeachingOfferList
{
    /**
     * @param  list<TeachingOffer>  $items  The offers.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
