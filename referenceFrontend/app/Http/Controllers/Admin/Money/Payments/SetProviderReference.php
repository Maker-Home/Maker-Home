<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetPaymentProviderReferenceRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/payments/{paymentId}/provider-reference`: give the payment company's own id for the charge
 * of a payment the import brought (docs/design.md PAY-10, D217, setPaymentProviderReference), from its form
 * ({@see ShowProviderReferenceForm}), so it can be given back from here. The server reads that charge from the
 * payment company and keeps the id only where it matches the payment; a refusal names what does not match,
 * and goes back to the form, which then offers to refund it at the company and record that here. The API
 * asks a recent reauthentication. Once saved, back on the payment's page,
 * where it was opened from kept as the press carries it ({@see OpenedFrom::keptOrSent()}), so its way back and its stepping stand.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class SetProviderReference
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
     * @param  Request  $request  The box, with `providerReference`.
     * @param  string  $paymentId  The payment's id, from the path.
     */
    public function __invoke(Request $request, string $paymentId): RedirectResponse
    {
        // Back to the page as it was opened, its way back and its stepping kept.
        $page = $this->urls->route('admin.payments.show', ['paymentId' => $paymentId, ...OpenedFrom::keptOrSent($request)]);
        $backTo = $this->urls->route('admin.payments.providerReferenceForm', ['paymentId' => $paymentId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('setPaymentProviderReference')) {
            return $this->outcome->notPermitted($request, ShowPayment::PROVIDER_REFERENCE_FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setPaymentProviderReference', ShowPayment::PROVIDER_REFERENCE_FORM, $backTo);
        }
        $set = $this->api->setPaymentProviderReference($paymentId, new SetPaymentProviderReferenceRequest(trim(FormInput::text($request, 'providerReference'))), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setPaymentProviderReference', ShowPayment::PROVIDER_REFERENCE_FORM, $backTo, ['paymentId' => $paymentId]);
        }

        return $this->outcome->done($request, $page, 'Reference saved');
    }
}
