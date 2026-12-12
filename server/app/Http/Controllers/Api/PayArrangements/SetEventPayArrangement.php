<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PayArrangements;

use App\Http\Requests\PayArrangements\SetEventPayArrangementRequest;
use App\Http\Resources\InstructorPay\EventPayArrangement;
use App\Models\Events\Event;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\InstructorPay\PayArrangements;
use App\Support\Refusal;

/**
 * Set how the instructors of one class are paid, in place of what its course says (docs/design.md
 * INS-3): the events role or the treasurer sends the type and what it needs, and each instructor's percent
 * or none for equal parts, whole. Refused once the class is canceled, and once its attendance is submitted
 * but for one set of a class submitted with none set, which writes what the class keeps. The audit trail
 * keeps what stood before.
 */
final readonly class SetEventPayArrangement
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
     * @param  SetEventPayArrangementRequest  $request  The arrangement and the shares.
     * @param  Event  $eventId  The class the path names.
     * @return EventPayArrangement|Refusal A refusal: `currencyRefused`; `eventCanceled`; `attendanceSubmitted`;
     *                                     `unknownReference` naming the share of a person who does not teach
     *                                     it; `invalidArgument` naming `shares` where they do not name everyone who does.
     */
    public function __invoke(SetEventPayArrangementRequest $request, Event $eventId): EventPayArrangement|Refusal
    {
        $set = $this->arrangements->setForEvent($eventId, $request->terms(), $request->shares());
        if ($set instanceof Refusal) {
            return $set;
        }

        return $this->reader->ofEvents([$eventId])[$eventId->id];
    }
}
