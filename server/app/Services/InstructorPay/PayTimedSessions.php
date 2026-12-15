<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\Sessions\TimedSessions;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Models\Sessions\Session;

/**
 * Whether a class is timed, from the pay arrangement in force for it (docs/design.md INS-2, INS-3): by
 * the hour, by the hours really taught, and for a class whose attendance is submitted the one it kept then.
 * Read in a fixed number of statements for any number of classes; while the tables are not there, nothing
 * is set and no class is timed.
 */
final readonly class PayTimedSessions implements TimedSessions
{
    /**
     * @param  PayArrangementReader  $reader  The arrangement in force for each class.
     */
    public function __construct(private PayArrangementReader $reader) {}

    /**
     * Whether one session is timed.
     *
     * @param  Session  $session  The session.
     */
    #[\Override]
    public function isTimed(Session $session): bool
    {
        return $this->listTimed([$session]) === [$session->id];
    }

    /**
     * Which of some sessions are timed.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return list<int> The row keys of those that are timed.
     */
    #[\Override]
    public function listTimed(array $sessions): array
    {
        if ($sessions === []) {
            return [];
        }
        $timed = [];
        foreach ($this->reader->termsOfSessions($sessions) as $key => [$terms]) {
            if ($terms?->type === PayArrangementType::Hourly && $terms->hours === PaidHours::Taught) {
                $timed[] = $key;
            }
        }

        return $timed;
    }
}
