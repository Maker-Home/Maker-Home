<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionReviews;

use App\Support\Contract\Example;

/** The words people gave to one question of words of a session's reviews, with no name (EVT-47). */
#[Example(['key' => 'bestPart', 'text' => 'What was the best part?', 'words' => ['Cutting my own sign.', 'The instructor took time with each of us.']])]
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
