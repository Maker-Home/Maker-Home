<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Support\PublicId;

/**
 * What an item of the queue of offers to teach is for (docs/design.md EVT-18, QUE-2): the course's name,
 * the class with its day for an offer for a class, and how many starts an offer for a course gives. No
 * number of the demand and nobody who asked. Computed when the item is read.
 */
final readonly class TeachingOfferFacts
{
    /**
     * @param  string  $courseName  The course's name.
     * @param  ?PublicId  $eventId  For an offer for a class, the class's public id; null for one for a course.
     * @param  ?\DateTimeImmutable  $eventStartsAt  For an offer for a class, when its first meeting starts; null for one for a course.
     * @param  ?int  $startCount  For an offer for a course, how many starts it gives; null for one for a class.
     */
    public function __construct(
        public string $courseName,
        public ?PublicId $eventId,
        public ?\DateTimeImmutable $eventStartsAt,
        public ?int $startCount,
    ) {}
}
