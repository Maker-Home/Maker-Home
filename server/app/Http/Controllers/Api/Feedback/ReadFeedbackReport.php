<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Feedback;

use App\Http\Resources\Feedback\FeedbackReport;
use App\Models\Feedback\FeedbackReport as FeedbackReportRecord;
use App\Services\Feedback\FeedbackReportAnswers;

/**
 * Read one feedback report (docs/design.md ADM-19): the admin's page of a report, with its message, its
 * sender, its page, the browser, the errors and the requests, and whether it has a screenshot and a
 * recording, whose bytes are read with their own operations.
 */
final readonly class ReadFeedbackReport
{
    /**
     * @param  FeedbackReportAnswers  $answers  The answer.
     */
    public function __construct(private FeedbackReportAnswers $answers) {}

    /**
     * Read it.
     *
     * @param  FeedbackReportRecord  $feedbackReportId  The report the path names.
     */
    public function __invoke(FeedbackReportRecord $feedbackReportId): FeedbackReport
    {
        return $this->answers->of([$feedbackReportId])[0];
    }
}
