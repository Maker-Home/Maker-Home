<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PayArrangements;

use App\Http\Resources\InstructorPay\EventPayArrangement;
use App\Models\Events\Event;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\InstructorPay\PayArrangements;
use App\Support\Refusal;

/**
 * Clear a class's own pay arrangement and its shares (docs/design.md INS-3), so it follows its course's
 * again with equal parts: the Use the course's of the admin's page. Refused as setting one is. The answer
 * is what is in force then.
 */
final readonly class ClearEventPayArrangement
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
     * @param  Event  $eventId  The class the path names.
     * @return EventPayArrangement|Refusal A refusal: `eventCanceled`; `attendanceSubmitted`.
     */
    public function __invoke(Event $eventId): EventPayArrangement|Refusal
    {
        $cleared = $this->arrangements->clearForEvent($eventId);
        if ($cleared instanceof Refusal) {
            return $cleared;
        }

        return $this->reader->ofEvents([$eventId])[$eventId->id];
    }
}
