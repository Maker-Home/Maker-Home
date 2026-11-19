<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\VoidInstructorPaymentRequest;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/instructorPay/payments/{instructorPaymentId}/void`: Void's save (docs/design.md INS-6,
 * voidInstructorPayment): the reason, with the key the form carries, and back to the Paid tab at the
 * filter and the page it was opened from, where the payment then reads as voided and its lines are owed
 * again. No reason is marked and nothing is sent. The API asks a recent reauthentication, so the dialog
 * may be drawn over the form's page; a refusal goes back to the form in the API's words.
 */
final readonly class VoidInstructorPayment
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
     * @param  Request  $request  The form, with `reason`, the idempotency key, and the tab's filter and page.
     * @param  string  $instructorPaymentId  The payment, from the path.
     */
    public function __invoke(Request $request, string $instructorPaymentId): RedirectResponse
    {
        $kept = ShowVoidInstructorPayment::keptOf($request);
        $backTo = $this->urls->route('admin.instructorPay.payments.voidForm', ['instructorPaymentId' => $instructorPaymentId, ...$kept]);
        $reason = FormInput::text($request, 'reason');
        if ($reason === '') {
            return $this->forms->notSent($request, ShowVoidInstructorPayment::FORM, $backTo, ['reason' => 'Give the reason.']);
        }
        $voided = $this->api->voidInstructorPayment($instructorPaymentId, new VoidInstructorPaymentRequest($reason), MoneyForms::key($request));
        if ($voided instanceof Refusal) {
            return $this->outcome->refused($request, $voided, 'voidInstructorPayment', ShowVoidInstructorPayment::FORM, $backTo, ['instructorPaymentId' => $instructorPaymentId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.instructorPay.paid', $kept), 'The payment to '.$voided->instructor->name.' is voided.');
    }
}
