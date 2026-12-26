<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionReviews;

use App\Http\Resources\SessionRequests\SessionSummary;
use App\Support\Contract\Example;

/**
 * What the reviews of one session of a program say, with no name (EVT-47): how many were asked
 * and answered, and, once at least the organization's fewest were answered, the figures of each question and
 * the words people wrote; and the pictures people added, apart from the words.
 */
#[Example(['asked' => 8, 'answered' => 5, 'shown' => true])]
final readonly class SessionReviewSummarySession
{
    /**
     * @param  SessionSummary  $session  The session.
     * @param  int  $asked  How many reviews of it were asked.
     * @param  int  $answered  How many were answered.
     * @param  bool  $shown  Whether enough were answered for its figures and words to be given.
     * @param  list<SessionReviewFigure>  $figures  What the answers say to each question of a scale or of Yes or No; empty where they are not shown.
     * @param  list<SessionReviewComment>  $comments  The words written to each question of words; empty where they are not shown.
     * @param  list<SessionReviewPicture>  $pictures  The pictures its reviews' people took at it, approved or not, the newest first, whatever its count of answers; apart from the words, so no picture is tied to an answer.
     */
    public function __construct(
        public SessionSummary $session,
        public int $asked,
        public int $answered,
        public bool $shown,
        public array $figures,
        public array $comments,
        public array $pictures,
    ) {}
}
