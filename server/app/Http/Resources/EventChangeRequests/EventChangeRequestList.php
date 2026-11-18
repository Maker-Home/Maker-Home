<?php

declare(strict_types=1);

namespace App\Http\Resources\EventChangeRequests;

/**
 * A page of requests to move or cancel a class (docs/design.md EVT-11), newest first.
 */
final readonly class EventChangeRequestList
{
    /**
     * @param  list<EventChangeRequest>  $items  The requests.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
