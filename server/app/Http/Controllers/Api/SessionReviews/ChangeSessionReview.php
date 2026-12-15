<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionReviews;

use App\Http\Requests\SessionReviews\ChangeSessionReviewRequest;
use App\Http\Resources\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReview as SessionReviewRecord;
use App\Services\SessionReviews\SessionReviewResources;
use App\Services\SessionReviews\SessionReviews;

/**
 * Change a session review (docs/design.md EVT-47): its person withdraws their permission to quote its words, from
 * their registration's page in the portal. `quotable` takes false alone, since the answers are never changed
 * and permission is given only when the review is sent. A review not quotable already is answered unchanged.
 */
final readonly class ChangeSessionReview
{
    /**
     * @param  SessionReviews  $reviews  Withdraws the leave.
     * @param  SessionReviewResources  $resources  The answer.
     */
    public function __construct(
        private SessionReviews $reviews,
        private SessionReviewResources $resources,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeSessionReviewRequest  $request  What changes.
     * @param  SessionReviewRecord  $sessionReviewId  The review the path names.
     */
    public function __invoke(ChangeSessionReviewRequest $request, SessionReviewRecord $sessionReviewId): SessionReview
    {
        return $this->resources->of($request->withdrawsQuote() ? $this->reviews->withdrawQuote($sessionReviewId) : $sessionReviewId);
    }
}
