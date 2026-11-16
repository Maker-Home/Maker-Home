<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/invoices/{invoiceId}/charge`: charge what the invoice still owes to its payer's saved
 * card (docs/design.md PAY-19, PAY-16, D197, D268, payInvoiceWithSavedMethod), the second step after an
 * invoice is raised by hand, from the "are you sure" box on its page, which names the amount and the
 * person. The charge is carried out afterwards, so the browser goes on to the charge's page, which says
 * where it stands and is read again until it settles. The API asks an admin a recent reauthentication,
 * so the dialog may be drawn over the invoice's page; a role that may not charge for this matter is
 * refused in the API's words, beside the box.
 */
final readonly class ChargeInvoice
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The invoice's and the charge's pages.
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
     * @param  Request  $request  The press, with its idempotency key.
     * @param  string  $invoiceId  The invoice's id, from the path.
     */
    public function __invoke(Request $request, string $invoiceId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.invoices.show', ['invoiceId' => $invoiceId]);
        $charge = $this->api->payInvoiceWithSavedMethod($invoiceId, MoneyForms::key($request));
        if ($charge instanceof Refusal) {
            return $this->outcome->refused($request, $charge, 'payInvoiceWithSavedMethod', ShowInvoice::CHARGE_FORM, $backTo, ['invoiceId' => $invoiceId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.charges.show', ['chargeId' => $charge->id]),
            'The saved card is being charged. This page says when the payment company has answered.');
    }
}
