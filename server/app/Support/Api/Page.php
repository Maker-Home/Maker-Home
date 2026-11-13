<?php

declare(strict_types=1);

namespace App\Support\Api;

/**
 * One page of a list: its items, and the cursor of the next page, null on the last (API-5).
 *
 * @template TItem
 */
final readonly class Page
{
    /**
     * @param  list<TItem>  $items  The items, in the list's order.
     * @param  ?string  $nextCursor  The sealed cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
