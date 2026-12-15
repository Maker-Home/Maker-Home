<?php

declare(strict_types=1);

namespace App\Support\SessionReviews;

use App\Enums\SessionReviews\SessionReviewPictureStatus;
use App\Enums\SessionReviews\SessionReviewState;

/**
 * The filters of the list of session reviews (docs/design.md EVT-47), each null for none.
 */
final readonly class SessionReviewFilter
{
    /**
     * @param  ?int  $sessionKey  Only the reviews of this class, by its row key.
     * @param  ?int  $programKey  Only those of this program's classes, by its row key.
     * @param  ?int  $instructorKey  Only those of the classes this person teaches, by their row key.
     * @param  ?SessionReviewState  $state  Only those that stand so now.
     * @param  ?bool  $quotable  Only those whose words may be quoted, or only those whose may not.
     * @param  ?\DateTimeImmutable  $answeredFrom  Only those answered at or after this moment.
     * @param  ?\DateTimeImmutable  $answeredBefore  Only those answered before this moment.
     * @param  ?SessionReviewPictureStatus  $pictures  Only those with a picture waiting for approval, or with one approved.
     */
    public function __construct(
        public ?int $sessionKey = null,
        public ?int $programKey = null,
        public ?int $instructorKey = null,
        public ?SessionReviewState $state = null,
        public ?bool $quotable = null,
        public ?\DateTimeImmutable $answeredFrom = null,
        public ?\DateTimeImmutable $answeredBefore = null,
        public ?SessionReviewPictureStatus $pictures = null,
    ) {}
}
