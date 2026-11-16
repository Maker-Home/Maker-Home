<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\ReleasePaymentCreditRequest;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/payments/{paymentId}/creditRelease`: keep the credit of a payment that could not be
 * applied as credit its payer can spend (docs/design.md PAY-24, W-123 step 3, releasePaymentCredit), with
 * the treasurer's reason, from the "are you sure" box on the payment's page, which names the amount and
 * the person. The next invoice the payer owes spends it, and the payment leaves the queue. The API asks
 * a recent reauthentication, so the dialog may be drawn over the payment's page. Back on that page.
 */
final readonly class ReleaseCredit
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The payment's page.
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
     * @param  Request  $request  The box, with `reason` and the idempotency key.
     * @param  string  $paymentId  The payment's id, from the path.
     */
    public function __invoke(Request $request, string $paymentId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.payments.show', ['paymentId' => $paymentId]);
        $released = $this->api->releasePaymentCredit($paymentId, new ReleasePaymentCreditRequest(FormInput::text($request, 'reason')), MoneyForms::key($request));
        if ($released instanceof Refusal) {
            return $this->outcome->refused($request, $released, 'releasePaymentCredit', ShowPayment::RELEASE_FORM, $backTo, ['paymentId' => $paymentId]);
        }

        return $this->outcome->done($request, $backTo, 'The money is kept as credit. '.$released->payer->name.' spends it on the next invoice they owe.');
    }
}
