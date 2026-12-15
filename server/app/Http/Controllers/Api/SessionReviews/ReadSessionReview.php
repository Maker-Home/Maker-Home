<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionReviews;

use App\Http\Resources\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReview as SessionReviewRecord;
use App\Services\SessionReviews\SessionReviewResources;

/**
 * Read one session review (docs/design.md EVT-47), with its questions and answers: the page that answers it,
 * opened from the link the notice carries or from the person's registration, and an admin who views every
 * review. It is read by the link's token for its one review, by the review's own person, and by the
 * permission to view every review.
 */
final readonly class ReadSessionReview
{
    /**
     * @param  SessionReviewResources  $resources  The answer.
     */
    public function __construct(private SessionReviewResources $resources) {}

    /**
     * The review.
     *
     * @param  SessionReviewRecord  $sessionReviewId  The review the path names.
     */
    public function __invoke(SessionReviewRecord $sessionReviewId): SessionReview
    {
        return $this->resources->of($sessionReviewId);
    }
}
