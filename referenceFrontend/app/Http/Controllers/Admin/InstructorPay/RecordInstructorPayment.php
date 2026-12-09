<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\LedgerOutsideMethod;
use App\ApiClient\Omitted;
use App\ApiClient\RecordInstructorPaymentRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Http\Controllers\Admin\Reimbursements\ReimbursementsTabs;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/instructorPay/instructors/{personId}/payments`: Record payment's Record (docs/design.md
 * INS-6, recordInstructorPayment): the lines the form carries, how it was paid, its reference, the day it
 * was paid and a note, with the key the form carries, and back to the Approved tab, which the lines
 * then leave, saying the amount the server answers for the payment. The reference and the note are sent only where typed. No line, a method not chosen, or a
 * day that cannot be read is marked and nothing is sent. The API asks a recent reauthentication, so the
 * dialog may be drawn over the form's page; a refusal goes back to the form in the API's words, a fault
 * of a field beside it.
 */
final readonly class RecordInstructorPayment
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
     * @param  Request  $request  The form, with `earningIds`, `method`, `reference`, `paidOn`, `note` and the idempotency key.
     * @param  string  $personId  The instructor, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $lines = FormInput::values($request, 'earningIds');
        $fromReimbursements = ReimbursementsTabs::fromReimbursements($request);
        $backTo = $this->urls->route('admin.instructorPay.payment', ['personId' => $personId, ShowRecordInstructorPayment::LINES => $lines, ...($fromReimbursements ? [ReimbursementsTabs::FROM => ReimbursementsTabs::FROM_REIMBURSEMENTS] : [])]);
        $method = LedgerOutsideMethod::tryFrom(FormInput::text($request, 'method'));
        $day = MoneyForms::day($request, 'paidOn');
        $faults = array_filter([
            'earningIds' => $lines === [] ? 'Tick at least one line to pay.' : null,
            'method' => $method === null ? 'Choose how it was paid.' : null,
            'paidOn' => $day === null ? 'Enter the day it was paid.' : null,
        ]);
        if ($lines === [] || $method === null || $day === null) {
            return $this->forms->notSent($request, ShowRecordInstructorPayment::FORM, $backTo, $faults);
        }
        $recorded = $this->api->recordInstructorPayment(new RecordInstructorPaymentRequest(
            $personId,
            $lines,
            $method,
            $day,
            FormInput::filled($request, 'reference') ?? Omitted::Field,
            FormInput::filled($request, 'note') ?? Omitted::Field,
        ), MoneyForms::key($request));
        if ($recorded instanceof Refusal) {
            return $this->outcome->refused($request, $recorded, 'recordInstructorPayment', ShowRecordInstructorPayment::FORM, $backTo, []);
        }

        return $this->outcome->done($request, $this->urls->route($fromReimbursements ? 'admin.reimbursements.toPay' : 'admin.instructorPay.approved'), 'Payment recorded');
    }
}
