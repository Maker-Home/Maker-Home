<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionReviews;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * What the reviews of a program's sessions say, naming nobody (EVT-47): the figures of each
 * question over the sessions enough people answered, and each session with its counts, its figures and its
 * words, newest first. A session with fewer answered reviews than the organization's fewest gives its counts
 * alone, and counts toward no figure of the program, so a small session tells nothing of who wrote what.
 */
#[Example(['minimum' => 3, 'answered' => 12])]
final readonly class SessionReviewSummary
{
    /**
     * @param  Reference  $program  The program.
     * @param  int  $minimum  The fewest answered reviews a session needs before its figures and words are given.
     * @param  int  $answered  How many reviews the figures of the program count: those of the sessions shown.
     * @param  list<SessionReviewFigure>  $figures  What those answers say to each question of a scale or of Yes or No.
     * @param  list<SessionReviewSummarySession>  $sessions  Each session with a review asked, newest first.
     */
    public function __construct(
        #[References('program')] public Reference $program,
        public int $minimum,
        public int $answered,
        public array $figures,
        public array $sessions,
    ) {}
}
