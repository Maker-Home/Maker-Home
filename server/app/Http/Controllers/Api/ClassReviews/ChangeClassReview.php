<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassReviews;

use App\Http\Requests\ClassReviews\ChangeClassReviewRequest;
use App\Http\Resources\ClassReviews\ClassReview;
use App\Models\ClassReviews\ClassReview as ClassReviewRecord;
use App\Services\ClassReviews\ClassReviewResources;
use App\Services\ClassReviews\ClassReviews;

/**
 * Change a class review (docs/design.md EVT-47): its person withdraws their permission to quote its words, from
 * their registration's page in the portal. `quotable` takes false alone, since the answers are never changed
 * and permission is given only when the review is sent. A review not quotable already is answered unchanged.
 */
final readonly class ChangeClassReview
{
    /**
     * @param  ClassReviews  $reviews  Withdraws the leave.
     * @param  ClassReviewResources  $resources  The answer.
     */
    public function __construct(
        private ClassReviews $reviews,
        private ClassReviewResources $resources,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeClassReviewRequest  $request  What changes.
     * @param  ClassReviewRecord  $classReviewId  The review the path names.
     */
    public function __invoke(ChangeClassReviewRequest $request, ClassReviewRecord $classReviewId): ClassReview
    {
        return $this->resources->of($request->withdrawsQuote() ? $this->reviews->withdrawQuote($classReviewId) : $classReviewId);
    }
}
