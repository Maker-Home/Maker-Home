<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\Events\TimedClasses;
use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\TimeEntries\ListEventTimeEntries;
use App\Http\Resources\TimeEntries\TimeEntry;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A person's time entry at one meeting as the class's list gives it to the caller, its row there, built again
 * under the class's lock, for the check of a write's `If-Match` (docs/design.md API-26, INS-2). An entry has
 * no read of one and is named by the meeting and the person together, so it is registered under its type,
 * `timeEntry`. The class's row is locked, as the correction locks it first. Nothing is answered to a caller the
 * list would not give the entry: one without the permission the list declares, an instructor who reaches the
 * class only through teaching it for another instructor's entry, or for a class that is not timed.
 */
final readonly class TimeEntryRecordResource implements PathRecordResource
{
    /** The name an entry is registered under, the record's type. */
    public const string NAME = 'timeEntry';

    /**
     * @param  TimeEntryResources  $resources  The list's row, and whose entries the caller is given.
     * @param  TimedClasses  $timed  Whether the class is timed.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares for the class.
     */
    public function __construct(
        private TimeEntryResources $resources,
        private TimedClasses $timed,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the class of the meeting the path names, and answer the person's entry there as the list would;
     * nothing where the list would not give it to the caller.
     *
     * @param  ResolvedPath  $path  The path's records: the meeting and the person.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?TimeEntry
    {
        $meeting = $path->records['meetingId'] ?? null;
        $person = $path->records['personId'] ?? null;
        if (! $meeting instanceof EventMeeting || ! $person instanceof Person) {
            return null;
        }
        $event = Event::query()->whereKey($meeting->event_id)->lockForUpdate()->first();
        if ($event === null || ! $this->reads->isGrantedFor($caller, ListEventTimeEntries::class, $event) || ! $this->timed->isTimed($event)) {
            return null;
        }
        $only = $this->resources->onlyPersonOf($caller, $event);
        if ($only !== null && $only !== $person->publicId()->value) {
            return null;
        }

        return $this->resources->listed($event, $meeting, $person);
    }
}
