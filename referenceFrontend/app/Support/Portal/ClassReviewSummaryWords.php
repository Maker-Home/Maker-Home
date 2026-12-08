<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\ClassReviewFigure;
use App\ApiClient\ClassReviewPicture;
use App\ApiClient\ClassReviewQuestionType;
use App\ApiClient\ClassReviewSummary;
use App\ApiClient\ClassReviewSummaryClass;
use App\Support\Admin\SystemWords;

/**
 * A course's summary of its reviews in words, as its instructors read it on the course's page in the portal
 * (docs/design.md EVT-47): each figure of a scale question as its mean out of 5, each of a Yes or No question
 * as the share of Yes, with how many answered; how many were asked and answered of each class; and what a
 * class under the minimum says in place of its answers. It names nobody, as the summary does.
 */
final class ClassReviewSummaryWords
{
    /**
     * A figure's value in words: "4.3 out of 5", "86% Yes", or "No answers" where none was given.
     *
     * @param  ClassReviewFigure  $figure  The figure.
     */
    public static function value(ClassReviewFigure $figure): string
    {
        return match (true) {
            $figure->type === ClassReviewQuestionType::Scale && $figure->mean !== null => SystemWords::number($figure->mean, 1).' out of 5',
            $figure->type === ClassReviewQuestionType::YesNo && $figure->yesPercent !== null => $figure->yesPercent.'% Yes',
            default => 'No answers',
        };
    }

    /**
     * How many answered a figure's question.
     *
     * @param  ClassReviewFigure  $figure  The figure.
     */
    public static function answered(ClassReviewFigure $figure): string
    {
        return SystemWords::count($figure->answered, 'answer', 'answers');
    }

    /**
     * How many of a class were asked, and how many answered.
     *
     * @param  ClassReviewSummaryClass  $class  The class.
     */
    public static function counts(ClassReviewSummaryClass $class): string
    {
        return 'Asked '.SystemWords::number($class->asked).' · Answered '.SystemWords::number($class->answered);
    }

    /**
     * What a class under the minimum says in place of its answers.
     *
     * @param  ClassReviewSummary  $summary  The summary, which names the minimum.
     */
    public static function underMinimum(ClassReviewSummary $summary): string
    {
        return 'Fewer than '.SystemWords::number($summary->minimum).' reviews, so its answers are not shown';
    }

    /**
     * The figures worth a line: those of a scale or a Yes or No question, a question of words having none.
     *
     * @param  list<ClassReviewFigure>  $figures  The figures.
     * @return list<ClassReviewFigure>
     */
    public static function shown(array $figures): array
    {
        return array_values(array_filter($figures, static fn (ClassReviewFigure $figure): bool => $figure->type !== ClassReviewQuestionType::Text));
    }

    /**
     * The classes, newest first.
     *
     * @param  ClassReviewSummary  $summary  The summary.
     * @return list<ClassReviewSummaryClass>
     */
    public static function classes(ClassReviewSummary $summary): array
    {
        $classes = $summary->classes;
        usort($classes, static fn (ClassReviewSummaryClass $one, ClassReviewSummaryClass $other): int => ($other->event->startsAt?->getTimestamp() ?? 0) <=> ($one->event->startsAt?->getTimestamp() ?? 0));

        return $classes;
    }

    /**
     * The mark of a picture of a class: whether the course's page shows it.
     *
     * @param  ClassReviewPicture  $picture  The picture.
     */
    public static function pictureMark(ClassReviewPicture $picture): string
    {
        return $picture->approvedAt === null ? 'Waiting for approval' : 'On the website';
    }
}
