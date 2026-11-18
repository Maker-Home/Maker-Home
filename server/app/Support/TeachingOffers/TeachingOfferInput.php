<?php

declare(strict_types=1);

namespace App\Support\TeachingOffers;

/**
 * What an instructor offers to teach (docs/design.md EVT-18): a course by its id with the starts they can
 * teach, or a class by its id, with a note.
 */
final readonly class TeachingOfferInput
{
    /**
     * @param  ?string  $courseId  The course's public id; null for an offer for a class.
     * @param  ?string  $eventId  The class's public id; null for an offer for a course.
     * @param  list<\DateTimeImmutable>  $starts  The starts offered, for a course; empty for a class.
     * @param  ?string  $note  The note; null for none.
     */
    public function __construct(
        public ?string $courseId,
        public ?string $eventId,
        public array $starts,
        public ?string $note,
    ) {}
}
