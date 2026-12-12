<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Donations;

use App\ApiClient\ApiClient;
use App\ApiClient\CompletePurchaseRequest;
use App\ApiClient\Purchase;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\PurchaseCheckouts;
use App\Services\Purchases\PurchaseSessions;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use App\Support\Payments\AmountShown;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /donate/{purchaseId}/checkouts`: the press on a donation's page that pays it once more, as the
 * joining's page does (docs/design.md PAY-18, PAY-2): it reads the purchase again, for whether it saves
 * the card entered, starts its checkout ({@see PurchaseCheckouts}) and sends the browser to the checkout
 * page, which comes back to the donation's page once it is paid. Where the giver's credit now covers the
 * whole gift (PAY-32), its `amountDue` is nothing and the press completes it with no card
 * (`completePurchase`), back to the donation's page, which thanks them. A refusal goes back to the donation's
 * page in the server's words. A purchase this session did not start goes to Donate.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
#[RespondsWith(PageReason::Payment)]
final readonly class PayForDonation
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PurchaseSessions  $purchases  The purchases this session started.
     * @param  PurchaseCheckouts  $checkouts  The start of its checkout.
     * @param  FormOutcome  $outcome  Back to the donation's page with a refusal.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private PurchaseSessions $purchases,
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
    public function __invoke(Request $request, string $purchaseId): RedirectResponse
    {
        $kept = $this->purchases->find($purchaseId);
        if ($kept === null) {
            return new RedirectResponse($this->urls->route('donate', [], false), 303);
        }
        $page = ShowDonation::page($this->urls, $purchaseId);
        $purchase = $this->api->readPurchase($kept->id, $kept->secret);
        if (! $purchase instanceof Purchase) {
            return new RedirectResponse($page, 303);
        }
        if ($purchase->amountDue->amount === 0) {
            // The credit covers it: completed with no card, as the page offered.
            $etag = RecordTags::sent($request);
            if ($etag === null) {
                return $this->outcome->untagged($request, 'completePurchase', ShowDonation::FORM, $page);
            }
            $completed = $this->api->completePurchase($kept->id, new CompletePurchaseRequest($kept->secret), $etag, FormInput::text($request, IdempotencyKeys::FIELD));

            return $completed instanceof Refusal ? $this->outcome->refused($request, $completed, 'completePurchase', ShowDonation::FORM, $page) : new RedirectResponse($page, 303);
        }
        // The total the page drew, sent as it is: the server begins the checkout for it or refuses it. A form
        // that carries none is drawn again from a fresh read, and nothing is called.
        $shown = AmountShown::sent(FormInput::filled($request, PurchaseCheckouts::SHOWN));
        if ($shown === null) {
            return new RedirectResponse($page, 303);
        }
        $started = $this->checkouts->start($this->api, $request, $kept, $shown, $purchase, $page, ShowDonation::BACK_LABEL, FormInput::text($request, IdempotencyKeys::FIELD));
        if (! is_string($started)) {
            return $this->outcome->refused($request, $started, 'startPurchaseCheckout', ShowDonation::FORM, $page);
        }

        return new RedirectResponse($started, 303);
    }
}
