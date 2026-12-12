<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TimeEntries;

use App\Http\Requests\TimeEntries\StartClassRequest;
use App\Http\Resources\TimeEntries\TimeEntry;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\Permissions\RecordPermissions;
use App\Services\TimeEntries\TimeEntries;
use App\Services\TimeEntries\TimeEntryResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Start class: record now as when the caller started a meeting of a timed class they teach (docs/design.md
 * INS-2, POR-12), where no start is recorded and the meeting is not ended already. No moment is taken from
 * the caller. It is taken without a word from the organization's minutes before the meeting starts; one
 * earlier is answered `tooEarly`, with the meeting's time, and taken once it is sent again with
 * `allowEarly`, or, where the organization refuses an early one outright, `notTeachingTime` saying when it
 * can be taken (EVT-9). A repeat changes nothing and answers the entry as it stands. Only the instructor's own entry
 * is pressed: the path names them, and another person's is refused exactly as an id that names nobody is
 * refused the caller (SEC-10).
 */
final readonly class StartClass
{
    /**
     * @param  TimeEntries  $entries  Records the press.
     * @param  TimeEntryResources  $resources  The answer.
     * @param  RecordPermissions  $records  Refuses another person's entry as one that does not exist.
     */
    public function __construct(
        private TimeEntries $entries,
        private TimeEntryResources $resources,
        private RecordPermissions $records,
    ) {}

    /**
     * Start it.
     *
     * @param  StartClassRequest  $request  Whether an early start is taken.
     * @param  EventMeeting  $meetingId  The meeting the path names.
     * @param  Person  $personId  The instructor the path names, the caller.
     * @return TimeEntry|Refusal A refusal: `permissionMissing` for another person's entry; `notTeachingTime` for a class that is not timed, or saying whether
     *                           it is too early or the time has passed; `tooEarly`; `eventCanceled`;
     *                           `attendanceSubmitted`.
     */
    public function __invoke(StartClassRequest $request, EventMeeting $meetingId, Person $personId): TimeEntry|Refusal
    {
        if (! Caller::of($request)->signedInPersonId()?->equals($personId->publicId())) {
            return $this->records->asMissing($request, 'personId');
        }
        $entry = $this->entries->start($meetingId, $personId, $request->allowEarly());
        if ($entry instanceof Refusal) {
            return $entry;
        }

        return $this->resources->one($meetingId, $personId, $entry);
    }
}
