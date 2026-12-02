<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventWaitlistEntries;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Registrations\ListWaitlistEntriesRequest;
use App\Http\Resources\Registrations\WaitlistEntryList;
use App\Models\People\Person;
use App\Services\Registrations\WaitlistAnswers;
use App\Services\Registrations\WaitlistReader;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List a person's places on waitlists (docs/design.md EVT-31), newest first, in one state or all.
 */
final readonly class ListPersonEventWaitlistEntries
{
    /**
     * @param  WaitlistReader  $reader  The places.
     * @param  WaitlistAnswers  $answers  The answer for each.
     * @param  PermissionAnswer  $permissions  Whether the caller lists who is registered.
     */
    public function __construct(
        private WaitlistReader $reader,
        private WaitlistAnswers $answers,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of the person's places.
     *
     * @param  ListWaitlistEntriesRequest  $request  The state and the page.
     * @param  Person  $personId  The person the path named.
     * @return WaitlistEntryList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListWaitlistEntriesRequest $request, Person $personId): WaitlistEntryList|Refusal
    {
        $page = $this->reader->page(null, $personId, $request->state(), $this->answers->closedEventKeysOf($personId), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new WaitlistEntryList($this->answers->of($page->items, true, $this->permissions->holdsForEveryRecord(Caller::of($request), Permission::EventsEventWaitlistEntryView) === true), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
