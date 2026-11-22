<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventState;

/**
 * What the admins' list of events is asked for (docs/design.md ADM-1, EVT-2): words to search for in the name, and each filter, optional.
 */
final readonly class ManagedFilter
{
    /**
     * @param  ?EventState  $state  Only events in this state; null for any.
     * @param  ?EventAudience  $audience  Only events for this audience; null for any.
     * @param  ?string  $from  Only events with a meeting that starts on this day or later, `Y-m-d`.
     * @param  ?string  $until  Only events with a meeting that starts on this day or earlier, `Y-m-d`.
     * @param  ?string  $categoryId  Only events that name this category.
     * @param  ?string  $courseId  Only classes of this course.
     * @param  ?string  $areaId  Only events in this area.
     * @param  ?bool  $needsTeacher  Only the classes that need a teacher, or only the events that do not; null for both (EVT-18).
     * @param  ?string  $firstOfRunId  Only the events of the run whose first event this is, that event included (EVT-15).
     * @param  list<string>  $words  Words each found in the event's name, case ignored; none for any name.
     */
    public function __construct(
        public ?EventState $state = null,
        public ?EventAudience $audience = null,
        public ?string $from = null,
        public ?string $until = null,
        public ?string $categoryId = null,
        public ?string $courseId = null,
        public ?string $areaId = null,
        public ?bool $needsTeacher = null,
        public ?string $firstOfRunId = null,
        public array $words = [],
    ) {}
}
