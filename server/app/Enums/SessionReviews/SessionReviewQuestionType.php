<?php

declare(strict_types=1);

namespace App\Enums\SessionReviews;

/**
 * The type of a question of a session review (docs/design.md EVT-47): what it takes as an answer.
 */
enum SessionReviewQuestionType: string
{
    /** A scale of 1 to 5, every point labeled: Poor, Fair, Good, Very good, Excellent. */
    case Scale = 'scale';

    /** Yes or No. */
    case YesNo = 'yesNo';

    /** Words of the person's own, up to 2,000 characters. */
    case Text = 'text';

    /** The words of each point of a scale, from 1 to 5. */
    public const array SCALE_LABELS = [1 => 'Poor', 2 => 'Fair', 3 => 'Good', 4 => 'Very good', 5 => 'Excellent'];

    /** The most characters a text answer holds. */
    public const int MOST_WORDS = 2000;
}
