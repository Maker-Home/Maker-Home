<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Feedback;

use App\Http\Resources\Feedback\FeedbackReport;
use App\Models\Feedback\FeedbackReport as FeedbackReportRecord;
use App\Services\Feedback\FeedbackReportAnswers;
use App\Services\Feedback\FeedbackReports;

/**
 * Reopen a closed feedback report (docs/design.md ADM-19): it is new again and back in the Feedback queue.
 * A screenshot or a recording deleted while it was closed does not come back. One that is new is answered as
 * it stands.
 */
final readonly class ReopenFeedbackReport
{
    /**
     * @param  FeedbackReports  $reports  Reopens it.
     * @param  FeedbackReportAnswers  $answers  The answer.
     */
    public function __construct(
        private FeedbackReports $reports,
        private FeedbackReportAnswers $answers,
    ) {}

    /**
     * Reopen it.
     *
     * @param  FeedbackReportRecord  $feedbackReportId  The report the path names.
     */
    public function __invoke(FeedbackReportRecord $feedbackReportId): FeedbackReport
    {
        return $this->answers->of([$this->reports->reopen($feedbackReportId)])[0];
    }
}
