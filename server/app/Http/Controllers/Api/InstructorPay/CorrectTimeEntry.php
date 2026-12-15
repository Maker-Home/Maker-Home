<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\CorrectTimeEntryRequest;
use App\Http\Resources\TimeEntries\TimeEntry;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Programs\ClassOnly;
use App\Services\TimeEntries\TimeEntries;
use App\Services\TimeEntries\TimeEntryResources;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Correct when an instructor started and stopped a timed session (docs/design.md INS-2): an
 * admin who manages money sets both times as they should stand, either not recorded, with a reason, at any
 * time, attendance submitted or not. A session that is not timed is answered as not found. The audit trail keeps the times before and after and the reason. The admin's
 * page of a session's attendance draws it beside the session's times. An integration key given the
 * permission corrects one, and the entry records the key as who corrected it (API-22); until the migration
 * that keeps it has run, a key is refused as unavailable.
 */
final readonly class CorrectTimeEntry
{
    /**
     * @param  TimeEntries  $entries  Corrects the entry.
     * @param  TimeEntryResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who corrects it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the entry keeps the key yet.
     */
    public function __construct(
        private TimeEntries $entries,
        private TimeEntryResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Correct it.
     *
     * @param  CorrectTimeEntryRequest  $request  The times and the reason.
     * @param  Session  $sessionId  The class the path names.
     * @param  Person  $personId  The instructor the path names.
     * @return TimeEntry|Refusal A refusal: `noCredential` for a caller who is neither a person signed in nor a key on record;
     *                           `notFound` for a class that is not timed, and for a person who
     *                           does not teach the class and has no entry at the class; `sessionCanceled`; `invalidArgument` for a stop that is not
     *                           after its start; `unavailable` for a key while the update that keeps it
     *                           has not run.
     */
    public function __invoke(CorrectTimeEntryRequest $request, Session $sessionId, Person $personId): TimeEntry|Refusal
    {
        $notAClass = ClassOnly::ofSession($sessionId);
        if ($notAClass !== null) {
            return $notAClass;
        }
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'correct time entries', ['time_entries.corrected_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $entry = $this->entries->correct($sessionId, $personId, $request->startedAt(), $request->stoppedAt(), $request->reason(), $by);
        if ($entry instanceof Refusal) {
            return $entry;
        }

        return $this->resources->one($sessionId, $personId, $entry);
    }
}
