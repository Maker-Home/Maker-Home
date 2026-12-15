<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\PathRecordResource;
use App\Contracts\Sessions\TimedSessions;
use App\Http\Controllers\Api\TimeEntries\ListSessionTimeEntries;
use App\Http\Resources\TimeEntries\TimeEntry;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A person's time entry at a class as the class's list gives it to the caller, its row there, built again
 * under the session's lock, for the check of a write's `If-Match` (docs/design.md API-26, INS-2). An entry has
 * no read of one and is named by the class and the person together, so it is registered under its type,
 * `timeEntry`. The session's row is locked, as the correction locks it first. Nothing is answered to a caller the
 * list would not give the entry: one without the permission the list declares, an instructor who reaches the
 * class only through teaching it for another instructor's entry, or for a class that is not timed.
 */
final readonly class TimeEntryRecordResource implements PathRecordResource
{
    /** The name an entry is registered under, the record's type. */
    public const string NAME = 'timeEntry';

    /**
     * @param  TimeEntryResources  $resources  The list's row, and whose entries the caller is given.
     * @param  TimedSessions  $timed  Whether the class is timed.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares for the class.
     */
    public function __construct(
        private TimeEntryResources $resources,
        private TimedSessions $timed,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the class the path names, and answer the person's entry there as the list would;
     * nothing where the list would not give it to the caller.
     *
     * @param  ResolvedPath  $path  The path's records: the class and the person.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?TimeEntry
    {
        $named = $path->records['sessionId'] ?? null;
        $person = $path->records['personId'] ?? null;
        if (! $named instanceof Session || ! $person instanceof Person) {
            return null;
        }
        $session = Session::query()->whereKey($named->id)->lockForUpdate()->first();
        if ($session === null || ! $this->reads->isGrantedFor($caller, ListSessionTimeEntries::class, $session) || ! $this->timed->isTimed($session)) {
            return null;
        }
        $only = $this->resources->onlyPersonOf($caller, $session);
        if ($only !== null && $only !== $person->publicId()->value) {
            return null;
        }

        return $this->resources->listed($session, $person);
    }
}
