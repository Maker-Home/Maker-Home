<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionWaitlistEntries;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Registrations\ListWaitlistEntriesRequest;
use App\Http\Resources\Registrations\WaitlistEntryList;
use App\Models\People\Person;
use App\Services\Registrations\WaitlistReader;
use App\Services\Registrations\WaitlistResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List a person's places on waitlists (EVT-31), newest first, in one state or all.
 *
 * A place's state is worked out at each read: waiting, offered while a seat is held for it, accepted,
 * left, or closed once its session stops taking registrations.
 */
final readonly class ListPersonSessionWaitlistEntries
{
    /**
     * @param  WaitlistReader  $reader  The places.
     * @param  WaitlistResources  $resources  The answer for each.
     * @param  Authorizer  $permissions  Whether the caller lists who is registered.
     */
    public function __construct(
        private WaitlistReader $reader,
        private WaitlistResources $resources,
        private Authorizer $permissions,
    ) {}

    /**
     * One page of the person's places.
     *
     * @param  ListWaitlistEntriesRequest  $request  The state and the page.
     * @param  Person  $personId  The person the path named.
     * @return WaitlistEntryList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListWaitlistEntriesRequest $request, Person $personId): WaitlistEntryList|Refusal
    {
        $page = $this->reader->page(null, $personId, $request->state(), $this->resources->closedSessionKeysOf($personId), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new WaitlistEntryList($this->resources->of($page->items, true, $this->permissions->checkAllRecords(Caller::of($request), Permission::EventsSessionWaitlistEntryView) === true), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
