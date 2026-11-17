<?php

declare(strict_types=1);

namespace App\Http\Resources\ServiceWaitlists;

/**
 * One page of entries on the waitlists of extra services (docs/design.md SVC-10, API-5): a service's in
 * line order, or a person's newest first. An entry the caller may not be given is left out.
 */
final readonly class ServiceWaitlistEntryList
{
    /**
     * @param  list<ServiceWaitlistEntry>  $items  The entries, in the list's order.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
