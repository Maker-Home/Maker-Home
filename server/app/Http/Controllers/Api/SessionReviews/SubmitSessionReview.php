<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionReviews;

use App\Http\Requests\SessionReviews\SubmitSessionReviewRequest;
use App\Http\Resources\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReview as SessionReviewRecord;
use App\Services\SessionReviews\SessionReviewResources;
use App\Services\SessionReviews\SessionReviews;
use App\Support\Refusal;

/**
 * Answer a session review (docs/design.md EVT-47), once, while it is open: the Send of the review's page, by
 * the review's own person or the link its notice carries, which the answer spends (SEC-32). Every question is
 * optional, and so is whether the person's words may be quoted. A review is never changed once sent. The
 * answer is the review as it now stands.
 */
final readonly class SubmitSessionReview
{
    /**
     * @param  SessionReviews  $reviews  Answers it.
     * @param  SessionReviewResources  $resources  The answer.
     */
    public function __construct(
        private SessionReviews $reviews,
        private SessionReviewResources $resources,
    ) {}

    /**
     * Answer it.
     *
     * @param  SubmitSessionReviewRequest  $request  The answers, and whether the words may be quoted.
     * @param  SessionReviewRecord  $sessionReviewId  The review the path names.
     * @return SessionReview|Refusal A refusal: `alreadyAnswered` for a review answered already; `reviewClosed`
     *                               for one that closed unanswered; `invalidArgument` for an answer that names no
     *                               question of the review or does not fit its question.
     */
    public function __invoke(SubmitSessionReviewRequest $request, SessionReviewRecord $sessionReviewId): SessionReview|Refusal
    {
        $submitted = $this->reviews->submit($sessionReviewId, $request->answers(), $request->quotable());

        return $submitted instanceof Refusal ? $submitted : $this->resources->of($submitted);
    }
}
