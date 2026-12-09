<?php

declare(strict_types=1);

namespace App\Support\ClassRequests;

use App\Enums\ClassRequests\TimeOfDay;
use App\Enums\ClassRequests\Weekday;
use App\Models\Areas\Area;

/**
 * What a person asks for (docs/design.md EVT-17): a course by its id, or a class suggested by a name and a
 * description, never both, with the days and times that suit them, and the area a suggestion belongs to.
 */
final readonly class ClassRequestAsk
{
    /**
     * @param  ?string  $courseId  The course's public id; null for a suggestion.
     * @param  ?string  $suggestedName  The name of the class suggested; null for a course.
     * @param  ?string  $suggestedDescription  What it would teach; null exactly where the name is.
     * @param  list<Weekday>  $weekdays  The days that suit; empty for any.
     * @param  list<TimeOfDay>  $timesOfDay  The times that suit; empty for any.
     * @param  ?Area  $area  The area a suggestion names; null for none.
     * @param  bool  $areaUnknown  Whether an area was named that no area on record is.
     */
    public function __construct(
        public ?string $courseId,
        public ?string $suggestedName,
        public ?string $suggestedDescription,
        public array $weekdays,
        public array $timesOfDay,
        public ?Area $area = null,
        public bool $areaUnknown = false,
    ) {}
}
