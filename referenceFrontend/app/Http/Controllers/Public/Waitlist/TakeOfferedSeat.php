<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Waitlist;

use App\ApiClient\AcceptWaitlistOfferRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\CompletePurchaseRequest;
use App\ApiClient\MoneyInput;
use App\ApiClient\Omitted;
use App\ApiClient\Purchase;
use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Enums\PageReason;
use App\Http\Controllers\Public\Sessions\HeldPurchases;
use App\Http\Controllers\Public\Sessions\NonmemberSide;
use App\Http\Controllers\Public\Sessions\PayForSessionPurchase;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\OfferedPlugins;
use App\Services\Checkout\PurchaseCheckouts;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Services\Purchases\KeptPurchase;
use App\Support\Addresses\Addresses;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Payments\AmountShown;
use App\Support\Sessions\PricingLevelChoices;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /waitlist/{sessionWaitlistEntryId}/purchases`: "Take the seat" on the page a waiting list's link
 * opens, for a place joined without signing in (docs/design.md EVT-31, EVT-4, `acceptWaitlistOffer`). With
 * the link's token, the name typed and the date of birth where the session asks it, the pricing level chosen
 * for each seat where the page offered a choice (EVT-43; a place in a level's list is taken at its level
 * and sends none), and the form's
 * idempotency key, the server opens a purchase of the seat with the place's address, which holds it. From
 * there it goes on as the member's Take the seat and the nonmember's side of the session do: the purchase is
 * kept in this browser's session for the session ({@see HeldPurchases}), whose page offers each agreement
 * that is not signed before anything is paid; else, where there is something to pay, the browser goes to
 * the checkout page for the total the server answered, which comes back to the session's page once it is
 * paid; else the purchase is completed and the session's page says they are registered. The seat is the
 * person's only once its purchase is paid or completed, and nothing here says otherwise.
 *
 * Every call carries the link's token or no token at all, never a signed-in person's: the purchase's own
 * calls are made with its secret. Each call after the first carries a key made from the form's, so a press
 * sent again after an answer lost on the way is answered as the first, and opens one purchase, one checkout
 * and one completion. A refusal of taking it, the offer having ended among them, goes back to the place's
 * page in the server's words, which draws the place again; a refusal of the checkout or of completing it
 * is drawn on the held step of the session's page. Where this browser holds no token for the place, it goes
 * back to the place's page, which says the link no longer works.
 *
 * The plugin chosen to pay through is checked against those offered now before the offer is taken
 * ({@see CheckoutStarts::checkChoice()}): taking it ends the place, so a choice no longer offered, or none
 * where several are, takes nothing, and the place's page is drawn again with the ways offered now.
 */
#[RespondsWith(PageReason::Payment)]
final readonly class TakeOfferedSeat
{
    /**
     * @param  LinkApi  $links  The API with the link's token, and with none for the purchase's own calls.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  HeldPurchases  $held  Where the purchase is kept.
     * @param  PurchaseCheckouts  $checkouts  The start of its checkout.
     * @param  FormOutcome  $outcome  Back to a page with the server's refusal.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The place's page and the session's.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     * @param  CheckoutStarts  $starts  The check of the plugin chosen.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private HeldPurchases $held,
        private PurchaseCheckouts $checkouts,
        private FormOutcome $outcome,
        private ClockInterface $clock,
        private UrlGenerator $urls,
        private Addresses $addresses,
        private CheckoutStarts $starts,
    ) {}

    /**
     * Take the seat.
     *
     * @param  Request  $request  The form: its idempotency key, the name and the date of birth.
     * @param  string  $sessionWaitlistEntryId  The place, from the path.
     */
    public function __invoke(Request $request, string $sessionWaitlistEntryId): RedirectResponse
    {
        $place = $this->urls->route('waitlistLinks.show', ['sessionWaitlistEntryId' => $sessionWaitlistEntryId], false);
        $token = $this->tokens->tokenFor($sessionWaitlistEntryId, SinglePurposeLinkType::WaitlistEntry->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return new RedirectResponse($place, 303);
        }
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $api = $this->links->client(null);
        $offered = $this->starts->offered($api);
        $choice = $this->starts->checkChoice($offered, $request);
        if ($choice !== null) {
            return $this->outcome->refused($request, $choice, 'listPaymentPlugins', ShowWaitlistPlace::FORM, $place);
        }
        $started = $this->links->client($token)->acceptWaitlistOffer($sessionWaitlistEntryId, new AcceptWaitlistOfferRequest(
            name: FormInput::text($request, 'name'),
            dateOfBirth: FormInput::filled($request, 'dateOfBirth') ?? Omitted::Field,
            pricingLevelIds: ShowWaitlistPlace::levelsSent($request->input(PricingLevelChoices::OF_FIELD)) ?: Omitted::Field,
        ), $key);
        if ($started instanceof Refusal) {
            return $this->outcome->refused($request, $started, 'acceptWaitlistOffer', ShowWaitlistPlace::FORM, $place);
        }
        $purchase = $started->purchase;
        $sessionId = $purchase->subject->id;
        $this->held->keep($sessionId, $purchase->id, $started->secret, 0, null);

        // Straight on from the seat held, as the nonmember's side goes on: to the session's page, whose held step
        // offers an agreement not signed; else to the checkout page where there is something to pay; else the
        // purchase completed, from the purchase as the offer's taking answered it, with its version tag, and the
        // session's page.
        $session = $this->addresses->sessionById($sessionId, false);
        foreach ($purchase->agreements as $agreement) {
            if (! $agreement->signed) {
                return new RedirectResponse($session, 303);
            }
        }
        if ($purchase->price->total->amount > 0) {
            $checkout = $this->checkout($api, $request, $purchase->id, $started->secret, AmountShown::answered($purchase->price->total), $session, self::keyFor($key, 'checkout'), $offered);

            return is_string($checkout)
                ? new RedirectResponse($checkout, 303)
                : $this->outcome->refused($request, $checkout, 'startPurchaseCheckout', NonmemberSide::HELD_FORM, $session);
        }
        $completed = $api->completePurchase($started->purchase->id, new CompletePurchaseRequest($started->secret), $started->purchase->etag, self::keyFor($key, 'completion'));
        if ($completed instanceof Refusal) {
            return $this->outcome->refused($request, $completed, 'completePurchase', NonmemberSide::HELD_FORM, $session);
        }

        return new RedirectResponse($session, 303);
    }

    /**
     * Start the checkout of the purchase for the total the answer that opened it gave, as the nonmember's
     * side starts it ({@see PayForSessionPurchase::pay()}), with no person's token: the purchase is read for
     * whether it saves the card entered, and the checkout comes back to the session's page.
     *
     * @param  ApiClient  $api  The API with no token.
     * @param  Request  $request  The press.
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  Its secret.
     * @param  MoneyInput  $shown  The total the answer that opened the purchase gave, sent back as it is.
     * @param  string  $session  The session's page.
     * @param  string  $key  The checkout's idempotency key.
     * @param  OfferedPlugins  $offered  The plugins the press read before it took the offer.
     * @return string|Refusal The checkout page's path; the refusal of reading the purchase or of the start.
     */
    private function checkout(ApiClient $api, Request $request, string $purchaseId, #[\SensitiveParameter] string $secret, MoneyInput $shown, string $session, string $key, OfferedPlugins $offered): string|Refusal
    {
        $read = $api->readPurchase($purchaseId, $secret);
        if (! $read instanceof Purchase) {
            return $read;
        }

        return $this->checkouts->start($api, $request, new KeptPurchase($purchaseId, $secret, false), $shown, $read, $session, PayForSessionPurchase::BACK_LABEL, $key, $offered);
    }

    /**
     * A key for a call that follows the form's press, made from the form's own key.
     *
     * @param  string  $key  The form's idempotency key.
     * @param  string  $call  Which call follows.
     */
    private static function keyFor(string $key, string $call): string
    {
        return substr(hash('sha256', $key.$call), 0, 32);
    }
}
