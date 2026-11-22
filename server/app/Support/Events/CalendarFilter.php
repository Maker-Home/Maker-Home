<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Enums\Events\EventType;

/**
 * What the list of events is asked for (docs/design.md EVT-2, EVT-28, EVT-29, ADM-1): a span of days where
 * the organization is, open on a side left out, words to search for in the name, and the filters, each optional (EVT-11 for who teaches,
 * EVT-18 for a class that needs a teacher, EVT-26 for the states).
 */
final readonly class CalendarFilter
{
    /**
     * @param  ?string  $from  The span's first day, `Y-m-d`; null for a span open before.
     * @param  ?string  $until  Its last day, `Y-m-d`, not before the first; null for a span open after.
     * @param  ?string  $categoryId  Only events that name this category; null for any.
     * @param  ?EventType  $type  Only events of this type; null for both.
     * @param  ?string  $courseId  Only classes of this course; null for any.
     * @param  ?bool  $free  Only events that are free, or only those that are not; null for both.
     * @param  ?EventRegistration  $registration  Only events a person comes to this way; null for any.
     * @param  bool  $comingOnly  Only events not over: with a meeting that ends after now.
     * @param  bool  $mine  Only events the caller holds a registration for that is not canceled: none for a caller nobody signed in.
     * @param  ?string  $instructorId  Only events the person with this public id teaches; null for any.
     * @param  ?bool  $needsTeacher  Only the classes that need a teacher, or only the events that do not; null for both (EVT-18).
     * @param  list<EventState>  $states  Only events in one of these states, each once; none for the calendar's own: the published events that are not private, canceled ones until they are over.
     * @param  ?EventAudience  $audience  Only events for this audience; null for any.
     * @param  ?string  $areaId  Only events held in this area; null for any.
     * @param  ?string  $firstOfRunId  Only the events of the run whose first event this is, that event included (EVT-15); null for any.
     * @param  list<string>  $words  Words each found in the event's name, case ignored; none for any name.
     */
    public function __construct(
        public ?string $from,
        public ?string $until,
        public ?string $categoryId = null,
        public ?EventType $type = null,
        public ?string $courseId = null,
        public ?bool $free = null,
        public ?EventRegistration $registration = null,
        public bool $comingOnly = false,
        public bool $mine = false,
        public ?string $instructorId = null,
        public ?bool $needsTeacher = null,
        public array $states = [],
        public ?EventAudience $audience = null,
        public ?string $areaId = null,
        public ?string $firstOfRunId = null,
        public array $words = [],
    ) {}
}
