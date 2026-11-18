<?php

declare(strict_types=1);

namespace App\Support\Admin\Closures;

use App\ApiClient\CalendarMeeting;
use App\ApiClient\ManagedEvent;

/**
 * One event with a meeting in a closure's period, as the closure's pages draw it: the event as
 * listManagedEvents answers it, and its first meeting in the period, which says when.
 */
final readonly class PeriodEvent
{
    /**
     * @param  ManagedEvent  $managed  The event.
     * @param  CalendarMeeting  $meeting  Its first meeting in the period.
     */
    public function __construct(
        public ManagedEvent $managed,
        public CalendarMeeting $meeting,
    ) {}

    /**
     * The event's id.
     */
    public function id(): string
    {
        return $this->managed->event->id;
    }

    /**
     * Its title.
     */
    public function title(): string
    {
        return $this->managed->event->title;
    }

    /**
     * Whether it has an instructor on record, whom a closure can ask to decide.
     */
    public function hasInstructor(): bool
    {
        return ($this->managed->event->instructors ?? []) !== [];
    }

    /**
     * How many are registered, or null where the answer does not say.
     */
    public function registered(): ?int
    {
        return $this->managed->event->registeredCount;
    }
}
