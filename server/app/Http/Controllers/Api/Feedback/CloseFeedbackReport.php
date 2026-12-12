<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Feedback;

use App\Http\Requests\Feedback\CloseFeedbackReportRequest;
use App\Http\Resources\Feedback\FeedbackReport;
use App\Models\Feedback\FeedbackReport as FeedbackReportRecord;
use App\Services\Feedback\FeedbackReportResources;
use App\Services\Feedback\FeedbackReports;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Close a feedback report as done or declined (docs/design.md ADM-19): it leaves the Feedback list, and its
 * screenshot and recording are deleted a set number of days later. One closed the same way already is
 * answered as it stands. An integration key given the permission closes one, and the report records the key.
 */
final readonly class CloseFeedbackReport
{
    /**
     * @param  FeedbackReports  $reports  Closes it.
     * @param  FeedbackReportResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who closes it: the caller's person, or an integration key.
     */
    public function __construct(
        private FeedbackReports $reports,
        private FeedbackReportResources $resources,
        private ActedByCaller $actors,
    ) {}

    /**
     * Close it.
     *
     * @param  CloseFeedbackReportRequest  $request  How.
     * @param  FeedbackReportRecord  $feedbackReportId  The report the path names.
     * @return FeedbackReport|Refusal A refusal with code `reportClosed` for one closed the other way.
     */
    public function __invoke(CloseFeedbackReportRequest $request, FeedbackReportRecord $feedbackReportId): FeedbackReport|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $closed = $this->reports->close($feedbackReportId, $request->closeAs(), $by);

        return $closed instanceof Refusal ? $closed : $this->resources->of([$closed])[0];
    }
}
