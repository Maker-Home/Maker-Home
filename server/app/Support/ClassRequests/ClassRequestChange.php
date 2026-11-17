<?php

declare(strict_types=1);

namespace App\Support\ClassRequests;

use App\Enums\ClassRequests\TimeOfDay;
use App\Enums\ClassRequests\Weekday;

/**
 * A change of a class request (docs/design.md EVT-17): each field null where it was not sent.
 */
final readonly class ClassRequestChange
{
    /**
     * @param  ?list<Weekday>  $weekdays  The days that suit, whole; empty for any; null to leave them.
     * @param  ?list<TimeOfDay>  $timesOfDay  The times that suit, whole; empty for any; null to leave them.
     * @param  ?string  $courseId  The public id of the course a suggestion is put under; null to leave it.
     */
    public function __construct(
        public ?array $weekdays,
        public ?array $timesOfDay,
        public ?string $courseId,
    ) {}
}
