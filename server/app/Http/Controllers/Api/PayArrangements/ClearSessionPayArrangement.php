<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PayArrangements;

use App\Http\Resources\InstructorPay\SessionPayArrangement;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\InstructorPay\PayArrangements;
use App\Services\Programs\ClassOnly;
use App\Support\Refusal;

/**
 * Clear a session's own pay arrangement and its shares (docs/design.md INS-3), so it follows its program's
 * again with equal parts: the Use the program's of the admin's page. Refused as setting one is. The answer
 * is what is in force then.
 */
final readonly class ClearSessionPayArrangement
{
    /**
     * @param  PayArrangements  $arrangements  Clears it.
     * @param  PayArrangementReader  $reader  The answer.
     */
    public function __construct(
        private PayArrangements $arrangements,
        private PayArrangementReader $reader,
    ) {}

    /**
     * Clear it.
     *
     * @param  Session  $sessionId  The class the path names.
     * @return SessionPayArrangement|Refusal A refusal: `sessionCanceled`; `attendanceSubmitted`.
     */
    public function __invoke(Session $sessionId): SessionPayArrangement|Refusal
    {
        $notAClass = ClassOnly::ofSession($sessionId);
        if ($notAClass !== null) {
            return $notAClass;
        }
        $cleared = $this->arrangements->clearForSession($sessionId);
        if ($cleared instanceof Refusal) {
            return $cleared;
        }

        return $this->reader->ofSessions([$sessionId])[$sessionId->id];
    }
}
