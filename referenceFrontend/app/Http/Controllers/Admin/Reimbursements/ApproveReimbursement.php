<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reimbursements;

use App\ApiClient\ApiClient;
use App\ApiClient\ApproveReimbursementRequestRequest;
use App\ApiClient\ApproveReimbursementRequestRequestAmount;
use App\ApiClient\ApproveReimbursementRequestRequestExpenseAccount;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\ReimbursementMethod;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/reimbursements/{reimbursementRequestId}/approve`: Approve's save (docs/design.md PAY-75, PAY-76,
 * approveReimbursementRequest): the amount, sent only where it differs from what was asked, which the form
 * carries, with the reason, needed then; the way, sent only where it differs from the person's; the receipt's
 * expense account, its id and name as the picker holds them, where one was picked (PAY-76); the request's
 * version tag as the form drew it. An amount that cannot be read, a changed one with no reason, or no way is
 * marked and nothing is sent. Back to the Waiting tab of the page it was opened from, where the request leaves its
 * card. The API asks a recent reauthentication, so the dialog may be drawn over the form's page; a refusal goes
 * back to the form in the API's words.
 */
final readonly class ApproveReimbursement
{
    /** The hidden field of the amount asked, in minor units, which the form carries. */
    public const string ASKED = 'asked';

    /** The hidden field of the way the person asked, which the form carries. */
    public const string ASKED_METHOD = 'askedMethod';

    /** The field of the way it is paid back. */
    public const string METHOD = 'method';

    /** The field of the receipt's expense account's id in the books, as its picker holds it. */
    public const string EXPENSE_ACCOUNT = 'expenseAccount';

    /** The field of that account's name, as its picker shows it. */
    public const string EXPENSE_ACCOUNT_NAME = 'expenseAccountName';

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
        $backTo = $this->urls->route('admin.reimbursements.approveForm', ShowReimbursementAnswer::formParameters($reimbursementRequestId, $request));
        $method = ReimbursementMethod::tryFrom(FormInput::text($request, self::METHOD));
        $currency = MoneyForms::currency($request);
        $typed = FormInput::filled($request, 'amount');
        $amount = $typed === null ? null : MoneyAmount::minorUnits($typed, $currency);
        $asked = (int) FormInput::text($request, self::ASKED);
        $reason = FormInput::text($request, 'reason');
        $changed = $amount !== null && $amount !== $asked;
        $faults = array_filter([
            'amount' => $amount === null ? 'Enter an amount of 0 or more.' : null,
            'reason' => $changed && $reason === '' ? 'Say why the amount is changed.' : null,
            self::METHOD => $method === null ? 'Choose Paid out or Credit.' : null,
        ]);
        if ($faults !== [] || $amount === null || $method === null) {
            return $this->forms->notSent($request, $form, $backTo, $faults);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'approveReimbursementRequest', $form, $backTo);
        }
        $way = $method->value === FormInput::text($request, self::ASKED_METHOD) ? Omitted::Field : $method;
        $accountId = FormInput::text($request, self::EXPENSE_ACCOUNT);
        $accountName = trim(FormInput::text($request, self::EXPENSE_ACCOUNT_NAME));
        $account = $accountId === '' ? Omitted::Field : new ApproveReimbursementRequestRequestExpenseAccount($accountId, $accountName === '' ? $accountId : $accountName);
        $body = $changed
            ? new ApproveReimbursementRequestRequest(new ApproveReimbursementRequestRequestAmount($amount, $currency), $reason, $way, $account)
            : new ApproveReimbursementRequestRequest(Omitted::Field, $reason === '' ? Omitted::Field : $reason, $way, $account);
        $approved = $this->api->approveReimbursementRequest($reimbursementRequestId, $body, $etag);
        if ($approved instanceof Refusal) {
            return $this->outcome->refused($request, $approved, 'approveReimbursementRequest', $form, $backTo, ['reimbursementRequestId' => $reimbursementRequestId]);
        }

        return $this->outcome->done($request, $this->urls->route(ShowReimbursementAnswer::tab('approve', $request)), 'Reimbursement approved');
    }
}
