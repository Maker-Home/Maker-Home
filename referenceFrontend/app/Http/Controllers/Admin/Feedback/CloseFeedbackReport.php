<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Feedback;

use App\ApiClient\ApiClient;
use App\ApiClient\CloseFeedbackReportRequest;
use App\ApiClient\FeedbackClose;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/feedback/reports/{feedbackReportId}/close`: Done or Declined on a feedback report's page
 * (docs/design.md ADM-19, closeFeedbackReport): the report leaves the Feedback queue. Back on the report's page,
 * where a refusal is drawn in the API's words, keeping the place the page was opened from.
 */
final readonly class CloseFeedbackReport
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The report's page.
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
     * @param  Request  $request  The press, with `status` and its idempotency key.
     * @param  string  $feedbackReportId  The report's id, from the path.
     */
    public function __invoke(Request $request, string $feedbackReportId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.feedback.show', ['feedbackReportId' => $feedbackReportId, ...OpenedFrom::kept($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'closeFeedbackReport', ShowFeedbackReport::CLOSE_FORM, $backTo);
        }
        $as = FeedbackClose::tryFrom(FormInput::text($request, 'status')) ?? FeedbackClose::Done;
        $closed = $this->api->closeFeedbackReport($feedbackReportId, new CloseFeedbackReportRequest($as), $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($closed instanceof Refusal) {
            return $this->outcome->refused($request, $closed, 'closeFeedbackReport', ShowFeedbackReport::CLOSE_FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, $as === FeedbackClose::Done ? 'The report is closed as done.' : 'The report is closed as declined.');
    }
}
