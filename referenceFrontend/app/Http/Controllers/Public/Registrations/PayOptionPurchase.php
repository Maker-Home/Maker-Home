<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\Purchase;
use App\Http\Controllers\Portal\Registrations\OptionPayments;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\PurchaseCheckouts;
use App\Services\Purchases\KeptPurchase;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Payments\AmountShown;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /option-payment/{purchaseId}/checkouts`: Pay, on the page that pays for a dearer option
 * (docs/design.md EVT-44, PAY-24, `startPurchaseCheckout`). It starts the checkout of the purchase for the
 * total the page drew, with the press's idempotency key, and sends the browser to the checkout page, which
 * comes back to the purchase's page once it is paid. A refusal goes back to that page in the server's words.
 */
final readonly class PayOptionPurchase
{
    /** What the checkout page's way back says. */
    public const string BACK_LABEL = 'Back to the change';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OptionPayments  $payments  The purchase's secret.
     * @param  PurchaseCheckouts  $checkouts  The start of the checkout.
     * @param  FormOutcome  $outcome  Back to the page with a refusal.
     * @param  UrlGenerator  $urls  The purchase's page.
     */
    public function __construct(
        private ApiClient $api,
        private OptionPayments $payments,
        private PurchaseCheckouts $checkouts,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Start the checkout.
     *
     * @param  Request  $request  The press: the total drawn and its idempotency key.
     * @param  string  $purchaseId  The purchase, from the path.
     */
    public function __invoke(Request $request, string $purchaseId): RedirectResponse
    {
        $backTo = $this->urls->route('optionPayment.show', ['purchaseId' => $purchaseId], false);
        $secret = $this->payments->secretOf($purchaseId);
        $shown = AmountShown::sent(FormInput::filled($request, ShowOptionPayment::SHOWN));
        if ($secret === null || $shown === null) {
            return $this->outcome->to($backTo);
        }
        $purchase = $this->api->readPurchase($purchaseId, $secret);
        if (! $purchase instanceof Purchase) {
            return $this->outcome->refused($request, $purchase, 'readPurchase', ShowOptionPayment::FORM, $backTo);
        }
        $started = $this->checkouts->start($this->api, $request, new KeptPurchase($purchaseId, $secret, false), $shown, $purchase, $backTo, self::BACK_LABEL, FormInput::text($request, IdempotencyKeys::FIELD));

        return is_string($started) ? $this->outcome->to($started) : $this->outcome->refused($request, $started, 'startPurchaseCheckout', ShowOptionPayment::FORM, $backTo);
    }
}
