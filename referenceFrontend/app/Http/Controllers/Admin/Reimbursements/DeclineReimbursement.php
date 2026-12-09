<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reimbursements;

use App\ApiClient\ApiClient;
use App\ApiClient\DeclineReimbursementRequestRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/reimbursements/{reimbursementRequestId}/decline`: Decline's save (docs/design.md PAY-76,
 * declineReimbursementRequest): the reason the person is told, with the key the form carries and the request's
 * version tag as the form drew it. No reason is marked and nothing is sent. Back to the Waiting tab of the page it
 * was opened from, where the request leaves its card; a refusal goes back to the form in the API's words.
 */
final readonly class DeclineReimbursement
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the tab.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $forms  A field that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private MoneyForms $forms,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `reason` and the idempotency key.
     * @param  string  $reimbursementRequestId  The request, from the path.
     */
    public function __invoke(Request $request, string $reimbursementRequestId): RedirectResponse
    {
        $form = ShowReimbursementAnswer::ANSWERS['decline']['form'];
        $backTo = $this->urls->route('admin.reimbursements.declineForm', ShowReimbursementAnswer::formParameters($reimbursementRequestId, $request));
        $reason = FormInput::text($request, 'reason');
        if ($reason === '') {
            return $this->forms->notSent($request, $form, $backTo, ['reason' => 'Give the reason.']);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'declineReimbursementRequest', $form, $backTo);
        }
        $declined = $this->api->declineReimbursementRequest($reimbursementRequestId, new DeclineReimbursementRequestRequest($reason), $etag, MoneyForms::key($request));
        if ($declined instanceof Refusal) {
            return $this->outcome->refused($request, $declined, 'declineReimbursementRequest', $form, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route(ShowReimbursementAnswer::tab('decline', $request)), 'Reimbursement declined');
    }
}
