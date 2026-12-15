<?php

declare(strict_types=1);

namespace App\Services\SessionReviews;

use App\Contracts\SettingsReader;
use App\Enums\SessionReviews\SessionReviewState;
use App\Models\SessionReviews\SessionReview;
use App\Support\SessionReviews\SessionReviewSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * Where a session review stands (docs/design.md EVT-47): when it closes, the days a review stays open after it
 * was asked, and its state now, worked out from when it was asked and answered and never stored (P6). It is
 * what an answer, a link and a notice's check read, and it carries nothing that sends.
 */
final readonly class SessionReviewStatus
{
    /**
     * @param  SettingsReader  $settings  The days a review stays open.
     * @param  ClockInterface  $clock  The moment now.
     */
    public function __construct(
        private SettingsReader $settings,
        private ClockInterface $clock,
    ) {}

    /**
     * When a review closes: the days a review stays open after it was asked.
     *
     * @param  SessionReview  $review  The review.
     */
    public function closesAt(SessionReview $review): CarbonImmutable
    {
        return $review->created_at->addDays($this->settings->integer(SessionReviewSettings::OPEN_DAYS));
    }

    /**
     * Where a review stands now.
     *
     * @param  SessionReview  $review  The review.
     */
    public function stateOf(SessionReview $review): SessionReviewState
    {
        return SessionReviewState::of($review->answered_at !== null, $this->closesAt($review), $this->clock->now());
    }
}
