<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassReviews;

use App\Http\Resources\ClassReviews\ClassReview;
use App\Models\ClassReviews\ClassReview as ClassReviewRecord;
use App\Services\ClassReviews\ClassReviewResources;

/**
 * Read one class review (docs/design.md EVT-47), with its questions and answers: the page that answers it,
 * opened from the link the notice carries or from the person's registration, and an admin who views every
 * review. It is read by the link's token for its one review, by the review's own person, and by the
 * permission to view every review.
 */
final readonly class ReadClassReview
{
    /**
     * @param  ClassReviewResources  $resources  The answer.
     */
    public function __construct(private ClassReviewResources $resources) {}

    /**
     * The review.
     *
     * @param  ClassReviewRecord  $classReviewId  The review the path names.
     */
    public function __invoke(ClassReviewRecord $classReviewId): ClassReview
    {
        return $this->resources->of($classReviewId);
    }
}
