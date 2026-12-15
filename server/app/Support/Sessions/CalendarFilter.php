<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionState;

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
     * @param  ?string  $categoryId  Only sessions that name this category; null for any.
     * @param  ?ProgramType  $type  Only sessions of this type; null for both.
     * @param  ?string  $programId  Only classes of this program; null for any.
     * @param  ?bool  $free  Only sessions that are free, or only those that are not; null for both.
     * @param  ?SessionRegistration  $registration  Only sessions a person comes to this way; null for any.
     * @param  bool  $comingOnly  Only sessions not over: that end after now.
     * @param  bool  $mine  Only sessions the caller holds a registration for that is not canceled: none for a caller nobody signed in.
     * @param  ?string  $instructorId  Only sessions the person with this public id teaches; null for any.
     * @param  ?bool  $needsTeacher  Only the classes that need a teacher, or only the events that do not; null for both (EVT-18).
     * @param  list<SessionState>  $states  Only sessions in one of these states, each once; none for the calendar's own: the published sessions that are not private, canceled ones until they are over.
     * @param  ?ProgramAudience  $audience  Only sessions for this audience; null for any.
     * @param  ?string  $areaId  Only sessions held in this area; null for any.
     * @param  ?string  $firstOfRunId  Only the sessions of the run whose first session this is, that session included (EVT-15); null for any.
     * @param  list<string>  $words  Words each found in the session's name, case ignored; none for any name.
     */
    public function __construct(
        public ?string $from,
        public ?string $until,
        public ?string $categoryId = null,
        public ?ProgramType $type = null,
        public ?string $programId = null,
        public ?bool $free = null,
        public ?SessionRegistration $registration = null,
        public bool $comingOnly = false,
        public bool $mine = false,
        public ?string $instructorId = null,
        public ?bool $needsTeacher = null,
        public array $states = [],
        public ?ProgramAudience $audience = null,
        public ?string $areaId = null,
        public ?string $firstOfRunId = null,
        public array $words = [],
    ) {}
}
