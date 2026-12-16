<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\VoidPersonPaymentRequest;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/instructor-pay/payments/{personPaymentId}/void`: Void's save (docs/design.md INS-6,
 * voidPersonPayment): the reason, with the key the form carries, and back to the Paid tab at the
 * filter and the page it was opened from, where the payment then reads as voided and its lines are owed
 * again. No reason is marked and nothing is sent. The API asks a recent reauthentication, so the dialog
 * may be drawn over the form's page; a refusal goes back to the form in the API's words.
 */
final readonly class VoidPersonPayment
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
     * @param  string  $personPaymentId  The payment, from the path.
     */
    public function __invoke(Request $request, string $personPaymentId): RedirectResponse
    {
        $kept = ShowVoidPersonPayment::keptOf($request);
        $backTo = $this->urls->route('admin.instructorPay.payments.voidForm', ['personPaymentId' => $personPaymentId, ...$kept]);
        $reason = FormInput::text($request, 'reason');
        if ($reason === '') {
            return $this->forms->notSent($request, ShowVoidPersonPayment::FORM, $backTo, ['reason' => 'Give the reason.']);
        }
        $voided = $this->api->voidPersonPayment($personPaymentId, new VoidPersonPaymentRequest($reason), MoneyForms::key($request));
        if ($voided instanceof Refusal) {
            return $this->outcome->refused($request, $voided, 'voidPersonPayment', ShowVoidPersonPayment::FORM, $backTo, ['personPaymentId' => $personPaymentId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.instructorPay.paid', $kept), 'Payment voided');
    }
}
