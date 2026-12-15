<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PayArrangements;

use App\Http\Requests\PayArrangements\SetSessionPayArrangementRequest;
use App\Http\Resources\InstructorPay\SessionPayArrangement;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\InstructorPay\PayArrangements;
use App\Services\Programs\ClassOnly;
use App\Support\Refusal;

/**
 * Set how the instructors of one session are paid, in place of what its program says (docs/design.md
 * INS-3): the events role or the treasurer sends the type and what it needs, and each instructor's percent
 * or none for equal parts, whole. Refused once the session is canceled, and once its attendance is submitted
 * but for one set of a session submitted with none set, which writes what the session keeps. The audit trail
 * keeps what stood before.
 */
final readonly class SetSessionPayArrangement
{
    /**
     * @param  PayArrangements  $arrangements  Sets it.
     * @param  PayArrangementReader  $reader  The answer.
     */
    public function __construct(
        private PayArrangements $arrangements,
        private PayArrangementReader $reader,
    ) {}

    /**
     * Set it.
     *
     * @param  SetSessionPayArrangementRequest  $request  The arrangement and the shares.
     * @param  Session  $sessionId  The class the path names.
     * @return SessionPayArrangement|Refusal A refusal: `currencyRefused`; `sessionCanceled`; `attendanceSubmitted`;
     *                                       `unknownReference` naming the share of a person who does not teach
     *                                       it; `invalidArgument` naming `shares` where they do not name everyone who does.
     */
    public function __invoke(SetSessionPayArrangementRequest $request, Session $sessionId): SessionPayArrangement|Refusal
    {
        $notAClass = ClassOnly::ofSession($sessionId);
        if ($notAClass !== null) {
            return $notAClass;
        }
        $set = $this->arrangements->setForSession($sessionId, $request->terms(), $request->shares());
        if ($set instanceof Refusal) {
            return $set;
        }

        return $this->reader->ofSessions([$sessionId])[$sessionId->id];
    }
}
