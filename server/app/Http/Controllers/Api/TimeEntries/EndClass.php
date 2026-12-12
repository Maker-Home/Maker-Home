<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TimeEntries;

use App\Http\Resources\TimeEntries\TimeEntry;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\Permissions\RecordPermissions;
use App\Services\TimeEntries\TimeEntries;
use App\Services\TimeEntries\TimeEntryResources;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * End class: record now as when the caller stopped a meeting of a timed class they teach (docs/design.md
 * INS-2, POR-12), where no stop is recorded; the card offers it where attendance cannot be submitted yet,
 * as at a meeting before the last. With no start pressed the start stays not recorded, and the scheduled
 * start stands. No moment is taken from the caller. A repeat changes nothing and answers the entry as it
 * stands. Only the instructor's own entry is pressed: the path names them, and another person's is
 * refused exactly as an id that names nobody is refused the caller (SEC-10).
 */
final readonly class EndClass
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
     * End it.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  EventMeeting  $meetingId  The meeting the path names.
     * @param  Person  $personId  The instructor the path names, the caller.
     * @return TimeEntry|Refusal A refusal: `permissionMissing` for another person's entry; `notTeachingTime` for a class that is not timed, or saying whether
     *                           the meeting's day has not come or the time has passed; `eventCanceled`;
     *                           `attendanceSubmitted`.
     */
    public function __invoke(Request $request, EventMeeting $meetingId, Person $personId): TimeEntry|Refusal
    {
        if (! Caller::of($request)->signedInPersonId()?->equals($personId->publicId())) {
            return $this->records->asMissing($request, 'personId');
        }
        $entry = $this->entries->end($meetingId, $personId);
        if ($entry instanceof Refusal) {
            return $entry;
        }

        return $this->resources->one($meetingId, $personId, $entry);
    }
}
