<?php

declare(strict_types=1);

namespace App\Http\Resources\ClassReviews;

use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * What the reviews of a course's classes say, naming nobody (docs/design.md EVT-47): the figures of each
 * question over the classes enough people answered, and each class with its counts, its figures and its
 * words, newest first. A class with fewer answered reviews than the organization's fewest gives its counts
 * alone, and counts toward no figure of the course, so a small class tells nothing of who wrote what.
 */
final readonly class ClassReviewSummary
{
    /**
     * @param  Reference  $course  The course.
     * @param  int  $minimum  The fewest answered reviews a class needs before its figures and words are given.
     * @param  int  $answered  How many reviews the figures of the course count: those of the classes shown.
     * @param  list<ClassReviewFigure>  $figures  What those answers say to each question of a scale or of Yes or No.
     * @param  list<ClassReviewSummaryClass>  $classes  Each class with a review asked, newest first.
     */
    public function __construct(
        #[References('course')] public Reference $course,
        public int $minimum,
        public int $answered,
        public array $figures,
        public array $classes,
    ) {}
}
