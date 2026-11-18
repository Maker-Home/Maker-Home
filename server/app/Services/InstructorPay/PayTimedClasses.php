<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\EventGround\TimedClasses;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Models\Events\Event;

/**
 * Whether a class is timed, from the pay arrangement in force for it (docs/design.md INS-2, INS-3): by
 * the hour, by the hours really taught, and for a class whose attendance is submitted the one it kept then.
 * Read in a fixed number of statements for any number of classes; while the tables are not there, nothing
 * is set and no class is timed.
 */
final readonly class PayTimedClasses implements TimedClasses
{
    /**
     * @param  PayArrangementReader  $reader  The arrangement in force for each class.
     */
    public function __construct(private PayArrangementReader $reader) {}

    /**
     * Whether one event is timed.
     *
     * @param  Event  $event  The event.
     */
    #[\Override]
    public function isTimed(Event $event): bool
    {
        return $this->timedOf([$event]) === [$event->id];
    }

    /**
     * Which of some events are timed.
     *
     * @param  list<Event>  $events  The events.
     * @return list<int> The row keys of those that are timed.
     */
    #[\Override]
    public function timedOf(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $timed = [];
        foreach ($this->reader->termsOfEvents($events) as $key => [$terms]) {
            if ($terms?->type === PayArrangementType::Hourly && $terms->hours === PaidHours::Taught) {
                $timed[] = $key;
            }
        }

        return $timed;
    }
}
