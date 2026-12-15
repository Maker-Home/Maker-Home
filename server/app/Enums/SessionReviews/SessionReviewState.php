<?php

declare(strict_types=1);

namespace App\Enums\SessionReviews;

/**
 * Where a session review stands (docs/design.md EVT-47): worked out from when it was asked, when it was
 * answered and the days a review stays open, never stored apart (P6).
 */
enum SessionReviewState: string
{
    /** It may be answered: asked fewer than the open days ago, and not answered. */
    case Open = 'open';

    /** It was answered, once, and is never changed. */
    case Answered = 'answered';

    /** It closed unanswered, the open days after it was asked. */
    case Closed = 'closed';

    /**
     * The state of a review.
     *
     * @param  bool  $answered  Whether it was answered.
     * @param  \DateTimeInterface  $closesAt  When it closes, or closed.
     * @param  \DateTimeInterface  $now  The moment now.
     */
    public static function of(bool $answered, \DateTimeInterface $closesAt, \DateTimeInterface $now): self
    {
        return match (true) {
            $answered => self::Answered,
            $closesAt > $now => self::Open,
            default => self::Closed,
        };
    }
}
