<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionReviews;

use App\Enums\SessionReviews\SessionReviewQuestionType;
use App\Support\Contract\Example;

/**
 * What the answered reviews say to one question (EVT-47): how many answered it, and the mean
 * of a question on a scale or the share of Yes. A question of words has no figure; its words are the
 * comments.
 */
#[Example(['key' => 'overall', 'text' => 'How was the class overall?', 'type' => 'scale', 'answered' => 12, 'mean' => 4.6, 'yesPercent' => null])]
final readonly class SessionReviewFigure
{
    /**
     * @param  string  $key  The question's key.
     * @param  string  $text  Its words, as they were last asked.
     * @param  SessionReviewQuestionType  $type  What it takes as an answer.
     * @param  int  $answered  How many answered it.
     * @param  ?float  $mean  The mean rating of a question on a scale, to one decimal; null for another type and where nobody answered it.
     * @param  ?int  $yesPercent  The share who said Yes to a Yes or No question, a whole percent; null for another type and where nobody answered it.
     */
    public function __construct(
        public string $key,
        public string $text,
        public SessionReviewQuestionType $type,
        public int $answered,
        public ?float $mean,
        public ?int $yesPercent,
    ) {}
}
