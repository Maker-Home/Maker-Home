<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Contracts\Notifications\NotificationReason;
use App\Enums\SessionReviews\SessionReviewState;
use App\Models\SessionReviews\SessionReview;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * The check that a message asking for a session review should still go (docs/design.md EVT-47, NTF-4): the
 * review it names is still open, not answered and not closed, so nobody is asked again for a review they
 * answered or one that closed.
 */
final readonly class SessionReviewStillOpen implements NotificationReason
{
    /**
     * @param  SessionReviewStatus  $status  Where a review stands and when it closes.
     */
    public function __construct(private SessionReviewStatus $status) {}

    /**
     * Whether the review the message names is still open.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  The recipient, with the review's id among the values.
     */
    #[\Override]
    public function isStillValid(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $reviewId = $target->parameters['sessionReviewId'] ?? null;
        $review = is_string($reviewId) ? SessionReview::query()->where('public_id', $reviewId)->first() : null;

        return $review !== null && $this->status->stateOf($review) === SessionReviewState::Open;
    }
}
