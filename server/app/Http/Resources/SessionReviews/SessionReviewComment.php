<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionReviews;

/**
 * The words people gave to one question of words of a session's reviews, with no name (docs/design.md EVT-47).
 */
final readonly class SessionReviewComment
{
    /**
     * @param  string  $key  The question's key.
     * @param  string  $text  Its words, as they were last asked.
     * @param  list<string>  $words  What each person wrote, in the order they answered.
     */
    public function __construct(
        public string $key,
        public string $text,
        public array $words,
    ) {}
}
