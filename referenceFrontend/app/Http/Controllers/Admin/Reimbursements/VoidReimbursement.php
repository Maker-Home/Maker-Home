<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reimbursements;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\VoidReimbursementRequestRequest;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/reimbursements/{reimbursementRequestId}/void`: Void's save (docs/design.md PAY-77,
 * voidReimbursementRequest): the reason, with the key the form carries and the request's version tag as the form
 * drew it. No reason is marked and nothing is sent. Back to the All tab of Reimbursements, or the Approved tab of
 * Instructor pay where it was opened there, where the request reads voided: its line and the line that voids it
 * are owed by neither, or its credit is taken back. The API asks a recent reauthentication, so the dialog may be
 * drawn over the form's page; a refusal, as of a line paid or a credit spent, goes back to the form in the API's
 * words.
 */
final readonly class VoidReimbursement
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
        $form = ShowReimbursementAnswer::ANSWERS['void']['form'];
        $backTo = $this->urls->route('admin.reimbursements.voidForm', ShowReimbursementAnswer::formParameters($reimbursementRequestId, $request));
        $reason = FormInput::text($request, 'reason');
        if ($reason === '') {
            return $this->forms->notSent($request, $form, $backTo, ['reason' => 'Give the reason.']);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'voidReimbursementRequest', $form, $backTo);
        }
        $voided = $this->api->voidReimbursementRequest($reimbursementRequestId, new VoidReimbursementRequestRequest($reason), MoneyForms::key($request), $etag);
        if ($voided instanceof Refusal) {
            return $this->outcome->refused($request, $voided, 'voidReimbursementRequest', $form, $backTo, ['reimbursementRequestId' => $reimbursementRequestId]);
        }

        return $this->outcome->done($request, $this->urls->route(ShowReimbursementAnswer::tab('void', $request)), 'Reimbursement voided');
    }
}
