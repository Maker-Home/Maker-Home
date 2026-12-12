<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Feedback;

use App\Http\Resources\Feedback\FeedbackReport;
use App\Models\Feedback\FeedbackReport as FeedbackReportRecord;
use App\Services\Feedback\FeedbackReportResources;
use App\Services\Feedback\FeedbackReports;

/**
 * Reopen a closed feedback report (docs/design.md ADM-19): it is new again and back in the Feedback list.
 * A screenshot or a recording deleted while it was closed does not come back. One that is new is answered as
 * it stands.
 */
final readonly class ReopenFeedbackReport
{
    /**
     * @param  FeedbackReports  $reports  Reopens it.
     * @param  FeedbackReportResources  $resources  The answer.
     */
    public function __construct(
        private FeedbackReports $reports,
        private FeedbackReportResources $resources,
    ) {}

    /**
     * Reopen it.
     *
     * @param  FeedbackReportRecord  $feedbackReportId  The report the path names.
     */
    public function __invoke(FeedbackReportRecord $feedbackReportId): FeedbackReport
    {
        return $this->resources->of([$this->reports->reopen($feedbackReportId)])[0];
    }
}
