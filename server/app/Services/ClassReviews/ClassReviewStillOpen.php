<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Contracts\Notifications\NotificationReason;
use App\Enums\ClassReviews\ClassReviewState;
use App\Models\ClassReviews\ClassReview;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * The check that a message asking for a class review should still go (docs/design.md EVT-47, NTF-4): the
 * review it names is still open, not answered and not closed, so nobody is asked again for a review they
 * answered or one that closed.
 */
final readonly class ClassReviewStillOpen implements NotificationReason
{
    /**
     * @param  ClassReviewStanding  $standing  Where a review stands and when it closes.
     */
    public function __construct(private ClassReviewStanding $standing) {}

    /**
     * Whether the review the message names is still open.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  The recipient, with the review's id among the values.
     */
    #[\Override]
    public function isStillValid(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $reviewId = $target->parameters['classReviewId'] ?? null;
        $review = is_string($reviewId) ? ClassReview::query()->where('public_id', $reviewId)->first() : null;

        return $review !== null && $this->standing->stateOf($review) === ClassReviewState::Open;
    }
}
