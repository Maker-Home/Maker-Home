<?php

declare(strict_types=1);

namespace App\Http\Resources\ClassReviews;

use App\Http\Resources\ClassRequests\ClassSummary;

/**
 * What the reviews of one class of a course say, with no name (docs/design.md EVT-47): how many were asked
 * and answered, and, once at least the organization's fewest were answered, the figures of each question and
 * the words people wrote; and the pictures people added, apart from the words.
 */
final readonly class ClassReviewSummaryClass
{
    /**
     * @param  ClassSummary  $event  The class.
     * @param  int  $asked  How many reviews of it were asked.
     * @param  int  $answered  How many were answered.
     * @param  bool  $shown  Whether enough were answered for its figures and words to be given.
     * @param  list<ClassReviewFigure>  $figures  What the answers say to each question of a scale or of Yes or No; empty where they are not shown.
     * @param  list<ClassReviewComment>  $comments  The words written to each question of words; empty where they are not shown.
     * @param  list<ClassReviewPicture>  $pictures  The pictures its reviews' people took at it, approved or not, the newest first, whatever its count of answers; apart from the words, so no picture is tied to an answer.
     */
    public function __construct(
        public ClassSummary $event,
        public int $asked,
        public int $answered,
        public bool $shown,
        public array $figures,
        public array $comments,
        public array $pictures,
    ) {}
}
