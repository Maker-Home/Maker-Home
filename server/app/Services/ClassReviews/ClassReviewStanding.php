<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Contracts\SettingsReader;
use App\Enums\ClassReviews\ClassReviewState;
use App\Models\ClassReviews\ClassReview;
use App\Support\ClassReviews\ClassReviewSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * Where a class review stands (docs/design.md EVT-47): when it closes, the days a review stays open after it
 * was asked, and its state now, worked out from when it was asked and answered and never stored (P6). It is
 * what an answer, a link and a notice's check read, and it carries nothing that sends.
 */
final readonly class ClassReviewStanding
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
     * @param  ClassReview  $review  The review.
     */
    public function closesAt(ClassReview $review): CarbonImmutable
    {
        return $review->created_at->addDays($this->settings->integer(ClassReviewSettings::OPEN_DAYS));
    }

    /**
     * Where a review stands now.
     *
     * @param  ClassReview  $review  The review.
     */
    public function stateOf(ClassReview $review): ClassReviewState
    {
        return ClassReviewState::of($review->answered_at !== null, $this->closesAt($review), $this->clock->now());
    }
}
