<?php

declare(strict_types=1);

namespace App\Http\Resources\Access;

/**
 * One page of the roster of who is in the building (docs/design.md HW-10, API-5).
 */
final readonly class PresenceList
{
    /**
     * @param  list<Presence>  $items  The people, by display name.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
