<?php

declare(strict_types=1);

namespace App\Support\ClassReviews;

use App\Enums\ClassReviews\ClassReviewPictureStanding;
use App\Enums\ClassReviews\ClassReviewState;

/**
 * The filters of the list of class reviews (docs/design.md EVT-47), each null for none.
 */
final readonly class ClassReviewFilter
{
    /**
     * @param  ?int  $eventKey  Only the reviews of this class, by its row key.
     * @param  ?int  $courseKey  Only those of this course's classes, by its row key.
     * @param  ?int  $instructorKey  Only those of the classes this person teaches, by their row key.
     * @param  ?ClassReviewState  $state  Only those that stand so now.
     * @param  ?bool  $quotable  Only those whose words may be quoted, or only those whose may not.
     * @param  ?\DateTimeImmutable  $answeredFrom  Only those answered at or after this moment.
     * @param  ?\DateTimeImmutable  $answeredBefore  Only those answered before this moment.
     * @param  ?ClassReviewPictureStanding  $pictures  Only those with a picture waiting for approval, or with one approved.
     */
    public function __construct(
        public ?int $eventKey = null,
        public ?int $courseKey = null,
        public ?int $instructorKey = null,
        public ?ClassReviewState $state = null,
        public ?bool $quotable = null,
        public ?\DateTimeImmutable $answeredFrom = null,
        public ?\DateTimeImmutable $answeredBefore = null,
        public ?ClassReviewPictureStanding $pictures = null,
    ) {}
}
