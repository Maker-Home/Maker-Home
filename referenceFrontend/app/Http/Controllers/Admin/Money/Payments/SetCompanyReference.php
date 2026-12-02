<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetPaymentCompanyReferenceRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/payments/{paymentId}/companyReference`: give the payment company's own id for the charge
 * of a payment the import brought (docs/design.md PAY-10, D217, setPaymentCompanyReference), from the box
 * on the payment's page, so it can be given back from here. The server reads that charge from the payment
 * company and keeps the id only where it matches the payment; a refusal names what does not match, and
 * the page then offers to refund it at the company and record that here. The API asks a recent
 * reauthentication, so the dialog may be drawn over the payment's page. Back on that page,
 * where it was opened from kept as the press carries it ({@see OpenedFrom::keptOrSent()}), so its way back and its stepping stand.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class SetCompanyReference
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
     * @param  Request  $request  The box, with `companyReference`.
     * @param  string  $paymentId  The payment's id, from the path.
     */
    public function __invoke(Request $request, string $paymentId): RedirectResponse
    {
        // Back to the page as it was opened, its way back and its stepping kept.
        $backTo = $this->urls->route('admin.payments.show', ['paymentId' => $paymentId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('setPaymentCompanyReference')) {
            return $this->outcome->notPermitted($request, ShowPayment::COMPANY_REFERENCE_FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setPaymentCompanyReference', ShowPayment::COMPANY_REFERENCE_FORM, $backTo);
        }
        $set = $this->api->setPaymentCompanyReference($paymentId, new SetPaymentCompanyReferenceRequest(trim(FormInput::text($request, 'companyReference'))), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setPaymentCompanyReference', ShowPayment::COMPANY_REFERENCE_FORM, $backTo, ['paymentId' => $paymentId]);
        }

        return $this->outcome->done($request, $backTo, 'The charge matches this payment, so it can be refunded from here.');
    }
}
