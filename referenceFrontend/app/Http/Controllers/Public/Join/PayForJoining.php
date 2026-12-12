<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\Purchase;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\PurchaseCheckouts;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Payments\AmountShown;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /join/purchases/{purchaseId}/checkouts`: the press that pays for joining (docs/design.md MEM-4,
 * PAY-2). It reads the purchase again, for whether it saves the card entered, starts its checkout
 * ({@see PurchaseCheckouts}) and sends the browser to the checkout page, which comes back to the
 * purchase's own page once it is paid. A refusal goes back to the purchase's page in the server's words.
 * A purchase this session did not start is the page that says so.
 */
#[RespondsWith(PageReason::Payment)]
final readonly class PayForJoining
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  JoiningPurchase  $joining  The purchase, read with its secret.
     * @param  PurchaseCheckouts  $checkouts  The start of its checkout.
     * @param  FormOutcome  $outcome  Back to the purchase's page with a refusal.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private JoiningPurchase $joining,
        private PurchaseCheckouts $checkouts,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Start the checkout.
     *
     * @param  Request  $request  The press.
     * @param  string  $purchaseId  The purchase's id.
     */
    public function __invoke(Request $request, string $purchaseId): RedirectResponse|Response
    {
        $kept = $this->joining->kept($purchaseId);
        if ($kept === null) {
            return $this->joining->notHere();
        }
        $purchase = $this->joining->read($kept);
        if ($purchase === null) {
            return $this->joining->notHere();
        }
        $page = JoinSteps::purchasePage($this->urls, $purchaseId);
        if (! $purchase instanceof Purchase) {
            return new RedirectResponse($page, 303);
        }
        // The total the page drew, sent as it is: the server begins the checkout for it or refuses it. A form
        // that carries none is drawn again from a fresh read, and nothing is called.
        $shown = AmountShown::sent(FormInput::filled($request, PurchaseCheckouts::SHOWN));
        if ($shown === null) {
            return new RedirectResponse($page, 303);
        }
        $started = $this->checkouts->start($this->api, $request, $kept, $shown, $purchase, $page, JoinSteps::BACK_LABEL, FormInput::text($request, IdempotencyKeys::FIELD));
        if (! is_string($started)) {
            return $this->outcome->refused($request, $started, 'startPurchaseCheckout', ShowJoining::FORM, $page);
        }

        return new RedirectResponse($started, 303);
    }
}
