<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/payments/invoices/{invoiceId}/savedMethodCharges`: pay one of the member's own invoices
 * with their saved card (docs/design.md POR-6, PAY-16, D222, `payInvoiceWithSavedMethod`). The charge is
 * ordered and carried out by a worker, so the browser goes on to the charge's page, which waits for it and
 * says what came of it before the person moves on. The form's key is sent once: a second press, and an
 * invoice a charge is already paying, are answered with that charge and charge nothing more.
 */
final readonly class PayWithSavedMethod
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is paying.
     * @param  FormOutcome  $outcome  Back to the Billing page with a refusal.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * Order the charge.
     *
     * @param  Request  $request  The form.
     * @param  string  $invoiceId  The invoice's id.
     */
    public function __invoke(Request $request, string $invoiceId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.payments', [], false);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowPayments::savedMethodPayForm($invoiceId), $backTo);
        }
        $charge = $this->api->payInvoiceWithSavedMethod($invoiceId, PaymentForms::keyOf($request, $this->keys));
        if ($charge instanceof Refusal) {
            return $this->outcome->refused($request, $charge, 'payInvoiceWithSavedMethod', ShowPayments::savedMethodPayForm($invoiceId), $backTo, ['invoiceId' => $invoiceId]);
        }

        return new RedirectResponse($this->urls->route('portal.payments.charge', ['chargeId' => $charge->id], false), 303);
    }
}
