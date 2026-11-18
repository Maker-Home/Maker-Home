<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\ListEventCheckInsRequest;
use App\Http\Resources\Registrations\EventCheckInList;
use App\Models\Events\Event;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\RosterReach;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List a class's check-ins, newest first (docs/design.md EVT-9, POR-12), for the teacher card and the
 * roster's page: at every meeting, or at one asked for, each with who, how many guests they bring, when
 * they arrived and were checked in, their waiver and whether they came late or left early. A caller who
 * reads the roster as an instructor of the class is given every person by name and nothing more of them;
 * an admin is given those whose names they may see (R129). A meeting of another event lists nothing.
 */
final readonly class ListEventCheckIns
{
    /**
     * @param  CheckIns  $checkIns  The check-ins.
     * @param  RegistrationAnswers  $answers  The answer for each.
     * @param  RosterReach  $reach  Whose check-ins the caller is given.
     */
    public function __construct(
        private CheckIns $checkIns,
        private RegistrationAnswers $answers,
        private RosterReach $reach,
    ) {}

    /**
     * One page of the check-ins.
     *
     * @param  ListEventCheckInsRequest  $request  The meeting and the page.
     * @param  Event  $eventId  The class the path names.
     * @return EventCheckInList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListEventCheckInsRequest $request, Event $eventId): EventCheckInList|Refusal
    {
        $meetingId = $request->meetingId();
        $meeting = $meetingId === null ? null : $this->checkIns->meeting($meetingId, $eventId);
        if ($meetingId !== null && $meeting === null) {
            return new EventCheckInList([], null);
        }
        $page = $this->checkIns->page($eventId, $meeting, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $given = array_map(static fn (Registration $registration): int => $registration->id, $this->reach->given(Caller::of($request), $this->checkIns->registrationsOf($page->items)));
        $shown = array_values(array_filter($page->items, static fn (EventCheckIn $checkIn): bool => in_array($checkIn->event_registration_id, $given, true)));

        return new EventCheckInList($this->answers->checkIns($eventId, $shown), $page->nextCursor);
    }
}
