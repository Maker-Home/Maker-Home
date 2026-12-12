<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Feedback;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/feedback/reports/{feedbackReportId}`: Delete on a feedback report's page (docs/design.md
 * ADM-19, deleteFeedbackReport), in More after "are you sure": the report and its screenshot and recording
 * are gone. On to the page the report's page was opened from, where it is believed, and to the list
 * otherwise; a refusal goes back to the report's page in the API's words, keeping that place.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class DeleteFeedbackReport
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The report's page and the list.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press.
     * @param  string  $feedbackReportId  The report's id, from the path.
     */
    public function __invoke(Request $request, string $feedbackReportId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.feedback.show', ['feedbackReportId' => $feedbackReportId, ...OpenedFrom::kept($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'deleteFeedbackReport', ShowFeedbackReport::DELETE_FORM, $backTo);
        }
        $deleted = $this->api->deleteFeedbackReport($feedbackReportId, $etag);
        if ($deleted instanceof Refusal) {
            return $this->outcome->refused($request, $deleted, 'deleteFeedbackReport', ShowFeedbackReport::DELETE_FORM, $backTo);
        }

        $list = $this->urls->route(FeedbackList::ROUTE, [], false);

        return $this->outcome->to($this->urls->to(OpenedFrom::afterGone($request, $list)));
    }
}
