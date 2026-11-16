<?php

declare(strict_types=1);

namespace App\Http\Resources\Purchases;

/**
 * A page of purchases, newest first (docs/design.md EVT-6): each as a read of it answers it, which holds no
 * field of a person.
 */
final readonly class PurchaseList
{
    /**
     * @param  list<Purchase>  $items  The purchases.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
