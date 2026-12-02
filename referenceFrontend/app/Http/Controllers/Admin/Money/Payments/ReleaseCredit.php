<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\ReleasePaymentCreditRequest;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/payments/{paymentId}/creditRelease`: keep the credit of a payment that could not be
 * applied as credit its payer can spend (docs/design.md PAY-24, W-123 step 3, releasePaymentCredit), with
 * the treasurer's reason, from the "are you sure" box on the payment's page, which names the amount and
 * the person. The next invoice the payer owes spends it, and the payment leaves the queue. The API asks
 * a recent reauthentication, so the dialog may be drawn over the payment's page. Back on that page,
 * where it was opened from kept as the press carries it ({@see OpenedFrom::keptOrSent()}), so its way back and its stepping stand.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ReleaseCredit
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The payment's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box, with `reason` and the idempotency key.
     * @param  string  $paymentId  The payment's id, from the path.
     */
    public function __invoke(Request $request, string $paymentId): RedirectResponse
    {
        // Back to the page as it was opened, its way back and its stepping kept.
        $backTo = $this->urls->route('admin.payments.show', ['paymentId' => $paymentId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('releasePaymentCredit')) {
            return $this->outcome->notPermitted($request, ShowPayment::RELEASE_FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'releasePaymentCredit', ShowPayment::RELEASE_FORM, $backTo);
        }
        $released = $this->api->releasePaymentCredit($paymentId, new ReleasePaymentCreditRequest(FormInput::text($request, 'reason')), $etag, MoneyForms::key($request));
        if ($released instanceof Refusal) {
            return $this->outcome->refused($request, $released, 'releasePaymentCredit', ShowPayment::RELEASE_FORM, $backTo, ['paymentId' => $paymentId]);
        }

        return $this->outcome->done($request, $backTo, 'The money is kept as credit. '.$released->payer->name.' spends it on the next invoice they owe.');
    }
}
