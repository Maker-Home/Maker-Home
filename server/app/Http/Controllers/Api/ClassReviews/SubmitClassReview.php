<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassReviews;

use App\Http\Requests\ClassReviews\SubmitClassReviewRequest;
use App\Http\Resources\ClassReviews\ClassReview;
use App\Models\ClassReviews\ClassReview as ClassReviewRecord;
use App\Services\ClassReviews\ClassReviewResources;
use App\Services\ClassReviews\ClassReviews;
use App\Support\Refusal;

/**
 * Answer a class review (docs/design.md EVT-47), once, while it is open: the Send of the review's page, by
 * the review's own person or the link its notice carries, which the answer spends (SEC-32). Every question is
 * optional, and so is whether the person's words may be quoted. A review is never changed once sent. The
 * answer is the review as it now stands.
 */
final readonly class SubmitClassReview
{
    /**
     * @param  ClassReviews  $reviews  Answers it.
     * @param  ClassReviewResources  $resources  The answer.
     */
    public function __construct(
        private ClassReviews $reviews,
        private ClassReviewResources $resources,
    ) {}

    /**
     * Answer it.
     *
     * @param  SubmitClassReviewRequest  $request  The answers, and whether the words may be quoted.
     * @param  ClassReviewRecord  $classReviewId  The review the path names.
     * @return ClassReview|Refusal A refusal: `alreadyAnswered` for a review answered already; `reviewClosed`
     *                             for one that closed unanswered; `invalidArgument` for an answer that names no
     *                             question of the review or does not fit its question.
     */
    public function __invoke(SubmitClassReviewRequest $request, ClassReviewRecord $classReviewId): ClassReview|Refusal
    {
        $submitted = $this->reviews->submit($classReviewId, $request->answers(), $request->quotable());

        return $submitted instanceof Refusal ? $submitted : $this->resources->of($submitted);
    }
}
