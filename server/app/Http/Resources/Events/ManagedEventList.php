<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

/**
 * One page of every event, private ones included, by its first meeting (docs/design.md ADM-1, API-5).
 */
final readonly class ManagedEventList
{
    /**
     * @param  list<ManagedEvent>  $items  The events.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
