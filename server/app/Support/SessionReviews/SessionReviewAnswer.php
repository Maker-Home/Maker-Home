<?php

declare(strict_types=1);

namespace App\Support\SessionReviews;

/**
 * One answer sent for a question of a session review (docs/design.md EVT-47): the question's key and the one
 * answer its type takes, the others null.
 */
final readonly class SessionReviewAnswer
{
    /**
     * @param  string  $key  The question's key.
     * @param  ?int  $rating  A rating of 1 to 5, for a question on a scale.
     * @param  ?bool  $yes  Yes or No, for a Yes or No question.
     * @param  ?string  $words  The person's words, for a question of words.
     */
    public function __construct(
        public string $key,
        public ?int $rating = null,
        public ?bool $yes = null,
        public ?string $words = null,
    ) {}
}
