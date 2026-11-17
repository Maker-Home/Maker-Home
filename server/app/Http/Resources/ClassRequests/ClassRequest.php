<?php

declare(strict_types=1);

namespace App\Http\Resources\ClassRequests;

use App\Enums\ClassRequests\ClassRequestStatus;
use App\Enums\ClassRequests\TimeOfDay;
use App\Enums\ClassRequests\Weekday;
use App\Http\Resources\Courses\CourseSummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;

/**
 * A class request, as the API gives it (docs/design.md EVT-17): who asked, for which course or what
 * class suggested, the days and times that suit them, where it stands, the class whose publishing ended
 * it, and when it was made and ended. Its status is worked out from how it ended.
 */
final readonly class ClassRequest
{
    /**
     * @param  PublicId  $id  The request's id.
     * @param  ?PersonSummary  $person  Who asked; left out to a caller who may not see their name.
     * @param  ?CourseSummary  $course  The course asked for; null for a suggestion not yet put under a course.
     * @param  ?ClassSuggestion  $suggestion  The class suggested, as the person typed it; null for an ask for a course.
     * @param  list<Weekday>  $weekdays  The days that suit, in the order of the week; empty for any.
     * @param  list<TimeOfDay>  $timesOfDay  The times that suit, in the order of the day; empty for any.
     * @param  ClassRequestStatus  $status  Open, or how it ended.
     * @param  ?ClassSummary  $event  The class whose publishing ended it; null for any other.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $endedAt  When it ended; null while it is open.
     */
    public function __construct(
        public PublicId $id,
        #[MayBeLeftOut] public ?PersonSummary $person,
        public ?CourseSummary $course,
        public ?ClassSuggestion $suggestion,
        public array $weekdays,
        public array $timesOfDay,
        public ClassRequestStatus $status,
        public ?ClassSummary $event,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $endedAt,
    ) {}
}
