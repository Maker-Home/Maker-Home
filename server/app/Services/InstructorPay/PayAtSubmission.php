<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\Sessions\SessionEnding;
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\InstructorPay\SubmittedPayShare;
use App\Models\Sessions\Session;
use App\Services\Programs\ClassOnly;

/**
 * A class keeps how its instructors are paid as its attendance is submitted (docs/design.md INS-3, INS-4,
 * P7): the terms in force at that moment, none where none was set, whether they were its program's, and each
 * instructor's percent in force, stored or an equal part, with whether they were equal parts. It is written
 * inside the submission's transaction, with the session's row locked, so a submission that is refused keeps
 * nothing, and through the audit path; it is never changed afterwards, and the class answers it from then
 * on ({@see PayArrangementReader}). With none set it keeps that none was set, and the percents in force
 * all the same, the equal parts of who teaches it then: the class may then be set once
 * ({@see PayArrangements::setForSession()}), which writes its terms into what it keeps, and may state the
 * percents of the people kept in place of the equal parts. While the migration that adds what is kept is pending, nothing is kept and attendance is
 * submitted as before. A session of an event keeps nothing, since pay is a class's (EVT-1, INS-3).
 */
final readonly class PayAtSubmission implements SessionEnding
{
    /**
     * @param  PayArrangementTables  $tables  Whether the tables of what is kept are there yet.
     * @param  PayArrangementReader  $reader  What is in force at the moment of the submission.
     */
    public function __construct(
        private PayArrangementTables $tables,
        private PayArrangementReader $reader,
    ) {}

    /**
     * Keep what is in force, once for a class; nothing for a session of an event.
     *
     * @param  Session  $session  The class, its row locked by the submission.
     * @param  \DateTimeImmutable  $at  The moment of the submission.
     */
    #[\Override]
    public function recordEnding(Session $session, \DateTimeImmutable $at): void
    {
        if (! $this->tables->keptAreThere() || ClassOnly::ofSession($session) !== null || SubmittedPayArrangement::query()->where('session_id', $session->id)->exists()) {
            return;
        }
        // Read as a class not yet kept: what stands at this moment.
        [$terms, $fromProgram, $shares, $equal] = $this->reader->inForceOfSessions([$session])[$session->id];
        $kept = new SubmittedPayArrangement(['session_id' => $session->id, 'from_program' => $fromProgram, 'shares_equal' => $equal]);
        if ($terms !== null) {
            $kept->keep($terms);
        }
        $kept->save();
        foreach ($shares as [$person, $percent]) {
            new SubmittedPayShare(['session_id' => $session->id, 'person_id' => $person->id, 'percent' => $percent])->save();
        }
    }
}
