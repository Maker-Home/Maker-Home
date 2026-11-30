<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/payments/methods/{paymentMethodId}`: remove the member's saved card (docs/design.md
 * POR-6, PAY-36, `removePaymentMethod`), which asks a recent reauthentication, asked as for any portal form
 * ({@see FormOutcome}). It is not charged from now on; renewals then wait for the member to pay by hand.
 */
final readonly class RemoveMethod
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose card it is.
     * @param  FormOutcome  $outcome  Back to the Billing page, or on to give a reauthentication.
     * @param  UrlGenerator  $urls  The Billing page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Remove the card.
     *
     * @param  Request  $request  The form.
     * @param  string  $paymentMethodId  The card's id.
     */
    public function __invoke(Request $request, string $paymentMethodId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.payments', [], false);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowPayments::METHOD_FORM, $backTo);
        }
        $removed = $this->api->removePaymentMethod($token->person->id, $paymentMethodId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removePaymentMethod', ShowPayments::METHOD_FORM, $backTo, ['personId' => $token->person->id, 'paymentMethodId' => $paymentMethodId]);
        }

        return $this->outcome->done($request, $backTo, 'Your saved card was removed. Renewals are no longer charged to it, so pay them here when they fall due.');
    }
}
