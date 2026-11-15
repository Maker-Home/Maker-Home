<?php

declare(strict_types=1);

namespace App\Http\Resources\EventCategories;

/**
 * One page of the categories of event not retired, by name (docs/design.md EVT-29, API-5).
 */
final readonly class EventCategoryHeadingList
{
    /**
     * @param  list<EventCategoryHeading>  $items  The categories, by name.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
