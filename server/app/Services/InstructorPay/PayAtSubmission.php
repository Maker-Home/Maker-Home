<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\EventGround\ClassEnding;
use App\Models\Events\Event;
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\InstructorPay\SubmittedPayShare;

/**
 * A class keeps how its instructors are paid as its attendance is submitted (docs/design.md INS-3, INS-4,
 * P7): the terms in force at that moment, none where none was set, whether they were its course's, and each
 * instructor's percent in force, stored or an equal part, with whether they were equal parts. It is written
 * inside the submission's transaction, with the class's row locked, so a submission that is refused keeps
 * nothing, and through the audit path; it is never changed afterwards, and the class answers it from then
 * on ({@see PayArrangementReader}). With none set it keeps that none was set and no shares: the class may
 * then be set once ({@see PayArrangements::setForEvent()}), which writes its terms and its shares into what
 * it keeps. While the migration that adds what is kept is pending, nothing is kept and attendance is
 * submitted as before.
 */
final readonly class PayAtSubmission implements ClassEnding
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
     * Keep what is in force, once for a class.
     *
     * @param  Event  $event  The class, its row locked by the submission.
     * @param  \DateTimeImmutable  $at  The moment of the submission.
     */
    #[\Override]
    public function ending(Event $event, \DateTimeImmutable $at): void
    {
        if (! $this->tables->keptAreThere() || SubmittedPayArrangement::query()->where('event_id', $event->id)->exists()) {
            return;
        }
        // Read as a class not yet kept: what stands at this moment.
        [$terms, $fromCourse, $shares, $equal] = $this->reader->inForceOfEvents([$event])[$event->id];
        $kept = new SubmittedPayArrangement(['event_id' => $event->id, 'from_course' => $fromCourse, 'shares_equal' => $equal]);
        if ($terms !== null) {
            $kept->keep($terms);
        }
        $kept->save();
        // With none set there is nothing to share yet: the shares are kept with the terms of the one set.
        if ($terms === null) {
            return;
        }
        foreach ($shares as [$person, $percent]) {
            new SubmittedPayShare(['event_id' => $event->id, 'person_id' => $person->id, 'percent' => $percent])->save();
        }
    }
}
