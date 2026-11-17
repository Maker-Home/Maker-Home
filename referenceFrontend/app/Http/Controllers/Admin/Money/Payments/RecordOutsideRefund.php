<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\RecordOutsideRefundRequest;
use App\ApiClient\RecordOutsideRefundRequestAmount;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/payments/{paymentId}/outsideRefunds`: record money given back outside the system
 * (docs/design.md PAY-10, W-15 step 4, recordOutsideRefund), from its form, and go back to the payment.
 * The dispute it answers is sent only where one was chosen. An amount or a day that cannot be read is
 * marked on its field and nothing is sent. The API asks a recent reauthentication, so the dialog may be
 * drawn over the form's page.
 */
final readonly class RecordOutsideRefund
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the payment's page.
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
     * @param  Request  $request  The form, with `amount`, `givenBackOn`, `reason`, `disputeId`, the
     *                            currency and the idempotency key.
     * @param  string  $paymentId  The payment's id, from the path.
     */
    public function __invoke(Request $request, string $paymentId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.payments.outsideRefund', ['paymentId' => $paymentId]);
        $currency = MoneyForms::currency($request);
        $amount = MoneyForms::amount($request, 'amount', $currency);
        $day = MoneyForms::day($request, 'givenBackOn');
        $faults = array_filter([
            'amount' => $amount === null ? MoneyForms::amountFault($currency) : null,
            'givenBackOn' => $day === null ? 'Enter the day the money was refunded.' : null,
        ]);
        if ($amount === null || $day === null) {
            return $this->forms->notSent($request, ShowOutsideRefundForm::FORM, $backTo, $faults);
        }
        $dispute = FormInput::filled($request, 'disputeId');
        $recorded = $this->api->recordOutsideRefund($paymentId, new RecordOutsideRefundRequest(
            new RecordOutsideRefundRequestAmount($amount, $currency),
            $day,
            FormInput::text($request, 'reason'),
            $dispute ?? Omitted::Field,
        ), MoneyForms::key($request));
        if ($recorded instanceof Refusal) {
            return $this->outcome->refused($request, $recorded, 'recordOutsideRefund', ShowOutsideRefundForm::FORM, $backTo, ['paymentId' => $paymentId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.payments.show', ['paymentId' => $paymentId]), 'The refund made outside the system is recorded.');
    }
}
