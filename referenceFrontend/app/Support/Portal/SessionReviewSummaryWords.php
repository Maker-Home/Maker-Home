<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\SessionReviewFigure;
use App\ApiClient\SessionReviewPicture;
use App\ApiClient\SessionReviewQuestionType;
use App\ApiClient\SessionReviewSummary;
use App\ApiClient\SessionReviewSummarySession;
use App\Support\Admin\SystemWords;

/**
 * A program's summary of its reviews in words, as its instructors read it on the program's page in the portal
 * (docs/design.md EVT-47): each figure of a scale question as its mean out of 5, each of a Yes or No question
 * as the share of Yes, with how many answered; how many were asked and answered of each class; and what a
 * class under the minimum says in place of its answers. It names nobody, as the summary does.
 */
final class SessionReviewSummaryWords
{
    /**
     * A figure's value in words: "4.3 out of 5", "86% Yes", or "No answers" where none was given.
     *
     * @param  SessionReviewFigure  $figure  The figure.
     */
    public static function value(SessionReviewFigure $figure): string
    {
        return match (true) {
            $figure->type === SessionReviewQuestionType::Scale && $figure->mean !== null => SystemWords::number($figure->mean, 1).' out of 5',
            $figure->type === SessionReviewQuestionType::YesNo && $figure->yesPercent !== null => $figure->yesPercent.'% Yes',
            default => 'No answers',
        };
    }

    /**
     * How many answered a figure's question.
     *
     * @param  SessionReviewFigure  $figure  The figure.
     */
    public static function answered(SessionReviewFigure $figure): string
    {
        return SystemWords::count($figure->answered, 'answer', 'answers');
    }

    /**
     * How many of a class were asked, and how many answered.
     *
     * @param  SessionReviewSummarySession  $class  The class.
     */
    public static function counts(SessionReviewSummarySession $class): string
    {
        return 'Asked '.SystemWords::number($class->asked).' · Answered '.SystemWords::number($class->answered);
    }

    /**
     * What a class under the minimum says in place of its answers.
     *
     * @param  SessionReviewSummary  $summary  The summary, which names the minimum.
     */
    public static function underMinimum(SessionReviewSummary $summary): string
    {
        return 'Fewer than '.SystemWords::number($summary->minimum).' reviews, so its answers are not shown';
    }

    /**
     * The figures worth a line: those of a scale or a Yes or No question, a question of words having none.
     *
     * @param  list<SessionReviewFigure>  $figures  The figures.
     * @return list<SessionReviewFigure>
     */
    public static function shown(array $figures): array
    {
        return array_values(array_filter($figures, static fn (SessionReviewFigure $figure): bool => $figure->type !== SessionReviewQuestionType::Text));
    }

    /**
     * The classes, newest first.
     *
     * @param  SessionReviewSummary  $summary  The summary.
     * @return list<SessionReviewSummarySession>
     */
    public static function classes(SessionReviewSummary $summary): array
    {
        $classes = $summary->sessions;
        usort($classes, static fn (SessionReviewSummarySession $one, SessionReviewSummarySession $other): int => $other->session->startsAt <=> $one->session->startsAt);

        return $classes;
    }

    /**
     * The mark of a picture of a class: whether the program's page shows it.
     *
     * @param  SessionReviewPicture  $picture  The picture.
     */
    public static function pictureMark(SessionReviewPicture $picture): string
    {
        return $picture->approvedAt === null ? 'Waiting for approval' : 'On the website';
    }
}
