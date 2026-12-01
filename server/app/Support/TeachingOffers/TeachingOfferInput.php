<?php

declare(strict_types=1);

namespace App\Support\TeachingOffers;

use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Support\Api\InputRecords;

/**
 * What an instructor offers to teach (docs/design.md EVT-18): a course with the starts they can teach, or a
 * class, with a note. The course or the class is the record itself, as the step that resolves a call's ids
 * found it ({@see InputRecords}), so it is not looked up again and is never given by an id alone.
 */
final readonly class TeachingOfferInput
{
    /**
     * @param  bool  $forClass  Whether it is an offer for a class, not a course.
     * @param  ?Course  $course  The course offered, in use; null for an offer for a class, and where the id sent names no course in use.
     * @param  ?Event  $event  The class offered; null for an offer for a course, and where the id sent names no event.
     * @param  list<\DateTimeImmutable>  $starts  The starts offered, for a course; empty for a class.
     * @param  ?string  $note  The note; null for none.
     */
    private function __construct(
        public bool $forClass,
        public ?Course $course,
        public ?Event $event,
        public array $starts,
        public ?string $note,
    ) {}

    /**
     * An offer for a course.
     *
     * @param  ?Course  $course  The course, in use; null where the id sent names no course in use.
     * @param  list<\DateTimeImmutable>  $starts  The starts offered.
     * @param  ?string  $note  The note; null for none.
     */
    public static function forCourse(?Course $course, array $starts, ?string $note): self
    {
        return new self(false, $course, null, $starts, $note);
    }

    /**
     * An offer for a class.
     *
     * @param  ?Event  $event  The class; null where the id sent names no event.
     * @param  ?string  $note  The note; null for none.
     */
    public static function forClass(?Event $event, ?string $note): self
    {
        return new self(true, null, $event, [], $note);
    }
}
