<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionReviews;

use App\Enums\SessionReviews\SessionReviewQuestionType;
use App\Support\Contract\Example;

/**
 * One question of a session review as it was asked, with its answer (EVT-47). A question on a
 * scale is rated 1 to 5, each point labeled Poor, Fair, Good, Very good and Excellent; a Yes or No question
 * takes yes; a question of words takes the person's words. Each answer is null until the review is answered,
 * and stays null for a question left out.
 */
#[Example(['key' => 'overall', 'text' => 'How was the class overall?', 'type' => 'scale', 'rating' => 5, 'yes' => null, 'words' => null])]
final readonly class SessionReviewQuestion
{
    /**
     * @param  string  $key  The question's key, as the setting gave it when it was asked.
     * @param  string  $text  Its words, as they were asked.
     * @param  SessionReviewQuestionType  $type  What it takes as an answer.
     * @param  ?int  $rating  The rating given, 1 to 5, for a question on a scale; null otherwise.
     * @param  ?bool  $yes  The answer given to a Yes or No question; null otherwise.
     * @param  ?string  $words  The words given to a question of words; null otherwise.
     */
    public function __construct(
        public string $key,
        public string $text,
        public SessionReviewQuestionType $type,
        public ?int $rating,
        public ?bool $yes,
        public ?string $words,
    ) {}
}
