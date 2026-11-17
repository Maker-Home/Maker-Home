<?php

declare(strict_types=1);

namespace App\Http\Resources\ItemWaitlists;

/**
 * One page of entries on the waitlists of extra items (docs/design.md SVC-10, API-5): an item's in
 * line order, or a person's newest first. An entry the caller may not be given is left out.
 */
final readonly class ItemWaitlistEntryList
{
    /**
     * @param  list<ItemWaitlistEntry>  $items  The entries, in the list's order.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
