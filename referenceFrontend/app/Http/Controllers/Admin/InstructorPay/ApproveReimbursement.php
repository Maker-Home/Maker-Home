<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\ApproveReimbursementRequestRequest;
use App\ApiClient\ApproveReimbursementRequestRequestAmount;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/instructorPay/reimbursements/{reimbursementRequestId}/approve`: Approve's save (docs/design.md
 * INS-10, approveReimbursementRequest): the amount, sent only where it differs from what was asked, which the form
 * carries, with the reason, needed then; the request's version tag as the form drew it. An amount that cannot be
 * read, or a changed one with no reason, is marked and nothing is sent. Back to the Waiting tab, where the request
 * leaves its card and its line is owed. The API asks a recent reauthentication, so the dialog may be drawn over the
 * form's page; a refusal goes back to the form in the API's words.
 */
final readonly class ApproveReimbursement
{
    /** The hidden field of the amount asked, in minor units, which the form carries. */
    public const string ASKED = 'asked';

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
     * @param  Request  $request  The form, with `amount`, `reason`, the currency and the amount asked.
     * @param  string  $reimbursementRequestId  The request, from the path.
     */
    public function __invoke(Request $request, string $reimbursementRequestId): RedirectResponse
    {
        $form = ShowReimbursementAnswer::ANSWERS['approve']['form'];
        $backTo = $this->urls->route('admin.instructorPay.reimbursements.approveForm', ['reimbursementRequestId' => $reimbursementRequestId]);
        $currency = MoneyForms::currency($request);
        $typed = FormInput::filled($request, 'amount');
        $amount = $typed === null ? null : MoneyAmount::minorUnits($typed, $currency);
        $asked = (int) FormInput::text($request, self::ASKED);
        $reason = FormInput::text($request, 'reason');
        $changed = $amount !== null && $amount !== $asked;
        $faults = array_filter([
            'amount' => $amount === null ? 'Enter an amount of 0 or more, no more than was asked.' : null,
            'reason' => $changed && $reason === '' ? 'Say why the amount is changed.' : null,
        ]);
        if ($faults !== [] || $amount === null) {
            return $this->forms->notSent($request, $form, $backTo, $faults);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'approveReimbursementRequest', $form, $backTo);
        }
        $body = $changed
            ? new ApproveReimbursementRequestRequest(new ApproveReimbursementRequestRequestAmount($amount, $currency), $reason)
            : new ApproveReimbursementRequestRequest(Omitted::Field, $reason === '' ? Omitted::Field : $reason);
        $approved = $this->api->approveReimbursementRequest($reimbursementRequestId, $body, $etag);
        if ($approved instanceof Refusal) {
            return $this->outcome->refused($request, $approved, 'approveReimbursementRequest', $form, $backTo, ['reimbursementRequestId' => $reimbursementRequestId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.instructorPay.index'), 'Reimbursement approved');
    }
}
