<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\Access\AccessRegistrations;
use App\Enums\Access\AccessAction;
use App\Http\Requests\Registrations\ListEventAccessRecordsRequest;
use App\Http\Resources\Access\AccessRecordList;
use App\Models\Events\Event;
use App\Services\Access\AccessRecordFilters;
use App\Services\Access\AccessRecords;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List an event's access record (docs/design.md EVT-37, EVT-39, ACC-13, AUD-2): every check made with start of a
 * class pass of a registration for the event, allowed or refused, an ask left out since it acted on nothing,
 * and every entry that a door was kept unlocked by itself for the event, together, newest first, each the
 * access record's entry as listAccessRecords gives it, with the registration the pass is for. A replaced pass's checks are kept.
 * Whoever sees every registration of events reads it, with a recent reauthentication, as the access
 * record is read (SEC-8, SEC-59), with each entry's person as a mention; an unlock entry names no person.
 * The filter by result only narrows the entries the caller reads, since every caller of the list sees each
 * entry's result. The Access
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
            action: AccessAction::Start,
            unlocksOfEvent: $eventId->id,
        ));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new AccessRecordList($this->records->answers($page->items, $caller), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
