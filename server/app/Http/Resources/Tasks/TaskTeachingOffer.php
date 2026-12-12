<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Support\PublicId;
use App\Support\Tasks\TeachingOfferDetails;

/**
 * What an offer to teach is for, as the API gives it on a task of the list of offers to teach
 * (docs/design.md EVT-18): the course's name, the class and its day for an offer for a class, and how many
 * starts an offer for a course gives. It tells no number of the demand and nobody who asked.
 */
final readonly class TaskTeachingOffer
{
    /**
     * @param  string  $courseName  The course's name.
     * @param  ?PublicId  $eventId  For an offer for a class, the class; null for an offer for a course.
     * @param  ?\DateTimeInterface  $eventStartsAt  For an offer for a class, when its first meeting starts; null for an offer for a course.
     * @param  ?int  $startCount  For an offer for a course, how many starts the instructor offered, one to five; null for an offer for a class.
     */
    public function __construct(
        public string $courseName,
        public ?PublicId $eventId,
        public ?\DateTimeInterface $eventStartsAt,
        public ?int $startCount,
    ) {}

    /**
     * The answer for what an offer is for.
     *
     * @param  TeachingOfferDetails  $facts  What the task list found.
     */
    public static function of(TeachingOfferDetails $facts): self
    {
        return new self($facts->courseName, $facts->eventId, $facts->eventStartsAt, $facts->startCount);
    }
}
