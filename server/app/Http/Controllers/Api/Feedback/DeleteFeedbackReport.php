<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Feedback;

use App\Models\Feedback\FeedbackReport;
use App\Services\Feedback\FeedbackReports;

/**
 * Delete a feedback report with its screenshot and recording (docs/design.md ADM-19). It cannot be brought
 * back.
 */
final readonly class DeleteFeedbackReport
{
    /**
     * @param  FeedbackReports  $reports  Deletes it.
     */
    public function __construct(private FeedbackReports $reports) {}

    /**
     * Delete it.
     *
     * @param  FeedbackReport  $feedbackReportId  The report the path names.
     */
    public function __invoke(FeedbackReport $feedbackReportId): null
    {
        $this->reports->delete($feedbackReportId);

        return null;
    }
}
