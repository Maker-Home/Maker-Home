<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Contracts\Access\AccessRegistrations;
use App\Http\Requests\Access\ListEventAccessRecordsRequest;
use App\Http\Resources\Access\AccessRecord;
use App\Http\Resources\Access\AccessRecordList;
use App\Models\Events\Event;
use App\Services\Access\AccessRecordFilters;
use App\Services\Access\AccessRecords;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List an event's access record (docs/design.md EVT-37, ACC-13, AUD-2): every check of a class pass of a
 * registration for the event, allowed or refused, newest first, each the access record's entry as
 * listAccessRecords gives it, with the registration the pass is for. A replaced pass's checks are kept.
 * Whoever sees every registration of events reads it, with a recent reauthentication, as the access
 * record is read (SEC-8, SEC-59). It shows no more than the class's registrations show the same caller:
 * an entry whose person the caller may not see is left out, as their registration is (R129). The Access
 * log on a class's registrations page reads it when the page opens, and again for allowed or refused
 * alone. Each reading is recorded as a sensitive read on each person it names.
 */
final readonly class ListEventAccessRecords
{
    /**
     * @param  AccessRecords  $records  The entries and their answers.
     * @param  AccessRegistrations  $registrations  The passes of the event's registrations.
     */
    public function __construct(
        private AccessRecords $records,
        private AccessRegistrations $registrations,
    ) {}

    /**
     * One page of the event's access record.
     *
     * @param  ListEventAccessRecordsRequest  $request  The filter and the page.
     * @param  Event  $eventId  The event the path named.
     * @return AccessRecordList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListEventAccessRecordsRequest $request, Event $eventId): AccessRecordList|Refusal
    {
        $caller = Caller::of($request);
        $page = $this->records->page($request->page(), new AccessRecordFilters(
            within: null,
            allowed: $request->allowed(),
            classPasses: $this->registrations->classPassKeysOfEvent($eventId->id),
        ));
        if ($page instanceof Refusal) {
            return $page;
        }

        $shown = array_values(array_filter($this->records->answers($page->items, $caller), static fn (AccessRecord $entry): bool => $entry->person !== null));

        return new AccessRecordList($shown, $page->nextCursor);
    }
}
