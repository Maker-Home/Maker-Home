<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

/**
 * One page of the extra items, the oldest first (docs/design.md SVC-1, API-5).
 */
final readonly class ItemList
{
    /**
     * @param  list<Item>  $items  The items, the oldest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
