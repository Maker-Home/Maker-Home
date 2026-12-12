<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

use App\Support\Events\CourseDetails;
use App\Support\PublicId;

/**
 * A course a person may schedule a class of, as the form that schedules one offers it (docs/design.md
 * EVT-11, EVT-1): its id, its name, and the length of a meeting of it.
 */
final readonly class SchedulableCourse
{
    /**
     * @param  PublicId  $id  The course's id.
     * @param  string  $name  Its name, which is the title of every class of it.
     * @param  ?int  $lengthSeconds  How long a meeting of it lasts, in seconds, so a meeting sent with its start alone ends then; null where the course states none, and a meeting is then sent with its end.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ?int $lengthSeconds,
    ) {}

    /**
     * The course, as the form offers it.
     *
     * @param  CourseDetails  $course  The course.
     *
     * @throws \LogicException When the course's public id is not one.
     */
    public static function of(CourseDetails $course): self
    {
        $id = PublicId::fromText($course->id);
        if (! $id instanceof PublicId) {
            throw new \LogicException('A course on record has a public id.');
        }

        return new self($id, $course->name, $course->lengthSeconds);
    }
}
