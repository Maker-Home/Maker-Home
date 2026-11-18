<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\EventGround\ClassEnding;
use App\Models\Events\Event;

/**
 * Each instructor of a class gets their `pay` line as its attendance is submitted (docs/design.md INS-4):
 * registered to come after every other part's ending, so it is worked from the arrangement and the
 * percents the class has just kept ({@see PayAtSubmission}) and from the stops the class times have just
 * recorded. It runs inside the submission's transaction, so a submission that fails after it keeps no
 * line.
 */
final readonly class EarningsAtSubmission implements ClassEnding
{
    /**
     * @param  InstructorEarnings  $earnings  Writes the lines.
     */
    public function __construct(private InstructorEarnings $earnings) {}

    /**
     * Write the lines.
     *
     * @param  Event  $event  The class, its row locked by the submission.
     * @param  \DateTimeImmutable  $at  The moment of the submission.
     */
    #[\Override]
    public function ending(Event $event, \DateTimeImmutable $at): void
    {
        $this->earnings->atSubmission($event);
    }
}
