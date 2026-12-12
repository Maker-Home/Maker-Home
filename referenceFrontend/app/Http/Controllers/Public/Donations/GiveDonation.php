<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Donations;

use App\ApiClient\ApiClient;
use App\ApiClient\CompletePurchaseRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\StartItemPurchaseRequest;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\PaymentChoice;
use App\Services\Checkout\PurchaseCheckouts;
use App\Services\Purchases\KeptPurchase;
use App\Services\Purchases\PurchaseSessions;
use App\Services\SignIn\SignedInSession;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\RespondsWith;
use App\Support\Payments\AmountShown;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /donate`: a press on the Donate page (docs/design.md PAY-18, SEC-14, `startItemPurchase`), sent
 * once under the form's idempotency key. A button of a price with an amount set sends the item and the
 * price's id ({@see self::PRICE}); Give, where the giver chooses, sends the item ({@see self::CHOSEN})
 * with the amount typed for it, in whole units of the organization's one currency, and the id of the
 * price, with no amount of its own, of the term chosen ({@see self::CHOSEN_PRICE}). A
 * visitor's name and email address go as typed; a person signed in sends neither and gives as
 * themselves. The purchase and its secret are kept in this browser's session ({@see PurchaseSessions}),
 * and the browser goes straight on to the checkout page, where the card is entered, which comes back to
 * the donation's own page ({@see ShowDonation}). A refusal, of the start or of the checkout, goes back to
 * Donate in the server's words, with what was typed put back.
 *
 * The plugin chosen to pay through, in the set the form says pays the price chosen ({@see self::PLUGIN_SET}),
 * is checked against those offered now before the gift is opened ({@see CheckoutStarts::checkChoice()}): a
 * choice no longer offered, or none where several are, opens nothing, and Donate is drawn again with the
 * ways offered now and what was typed put back.
 */
#[RespondsWith(PageReason::FlowStep)]
final readonly class GiveDonation
{
    /** The button of a price with an amount set: its value is the item's id and the price's, as `itemId:priceId`. */
    public const string PRICE = 'price';

    /** Give, where the giver chooses the amount: its value is the item's id. */
    public const string CHOSEN = 'chosen';

    /** The field of an amount typed, by the item's id: `amount[itemId]`. */
    public const string AMOUNT = 'amount';

    /** The field of how often, by the item's id, whose value is the id of that term's price: `chosenPrice[itemId]`. */
    public const string CHOSEN_PRICE = 'chosenPrice';

    /** The field of which set of the ways to pay pays a price's gift, by the price's id: `pluginSet[itemPriceId]` ({@see ShowDonate::setOf()}). */
    public const string PLUGIN_SET = 'pluginSet';

    /** What the page says where the press cannot be read. */
    private const string NOT_SENT = 'Some of what you entered is not right.';

    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor and the person's own when signed in.
     * @param  SignedInSession  $signedIn  Whether a person is signed in here.
     * @param  OrganizationTime  $organization  The currency an amount is typed in.
     * @param  PurchaseSessions  $purchases  Where the purchase is kept.
     * @param  PurchaseCheckouts  $checkouts  The start of its checkout.
     * @param  FormOutcome  $outcome  Back to Donate with a refusal.
     * @param  UrlGenerator  $urls  The pages.
     * @param  CheckoutStarts  $starts  The check of the plugin chosen.
     */
    public function __construct(
        private ApiClient $api,
        private SignedInSession $signedIn,
        private OrganizationTime $organization,
        private PurchaseSessions $purchases,
        private PurchaseCheckouts $checkouts,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private CheckoutStarts $starts,
    ) {}

    /**
     * Start the donation, and go on to pay.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('donate', [], false);
        $chosen = $this->chosen($request);
        if ($chosen instanceof Refusal) {
            return $this->outcome->refused($request, $chosen, 'startItemPurchase', ShowDonate::FORM, $backTo);
        }
        [$itemId, $itemPriceId, $amount] = $chosen;
        $offered = $this->starts->offered($this->api);
        $set = FormInput::group($request, self::PLUGIN_SET)[$itemPriceId] ?? null;
        $choice = $set === PaymentChoice::PAYS || $set === PaymentChoice::SAVES ? $this->starts->checkChoice($offered, $request, $set) : null;
        if ($choice !== null) {
            return $this->outcome->refused($request, $choice, 'listPaymentPlugins', ShowDonate::FORM, $backTo);
        }
        $onRecord = $this->signedIn->isSignedIn();
        $email = trim(FormInput::text($request, 'email'));
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $started = $this->api->startItemPurchase($itemId, new StartItemPurchaseRequest(
            itemPriceId: $itemPriceId,
            amount: $amount ?? Omitted::Field,
            name: $onRecord ? Omitted::Field : FormInput::text($request, 'name'),
            email: $onRecord ? Omitted::Field : $email,
        ), $key);
        if ($started instanceof Refusal) {
            return $this->outcome->refused($request, $started, 'startItemPurchase', ShowDonate::FORM, $backTo);
        }
        $kept = new KeptPurchase($started->purchase->id, $started->secret, $onRecord, $onRecord ? null : $email);
        $this->purchases->keep($kept);
        $page = ShowDonation::page($this->urls, $kept->id);
        if ($started->purchase->amountDue->amount === 0) {
            // The giver's credit covers it: it is completed, with no card, and its page thanks them (PAY-32), from
            // the purchase as the start answered it, with its version tag.
            $completed = $this->api->completePurchase($started->purchase->id, new CompletePurchaseRequest($started->secret), $started->purchase->etag, self::keyFor($key, 'completion'));

            return $completed instanceof Refusal ? $this->outcome->refused($request, $completed, 'completePurchase', ShowDonate::FORM, $backTo) : new RedirectResponse($page, 303);
        }
        $checkout = $this->checkouts->start($this->api, $request, $kept, AmountShown::answered($started->purchase->amountDue), $started->purchase, $page, ShowDonation::BACK_LABEL, self::keyFor($key, 'checkout'), $offered);
        if (! is_string($checkout)) {
            return $this->outcome->refused($request, $checkout, 'startPurchaseCheckout', ShowDonate::FORM, $backTo);
        }

        return new RedirectResponse($checkout, 303);
    }

    /**
     * What the press chose: the item, the price and, where the giver chose it, the amount in minor units.
     *
     * @param  Request  $request  The form.
     * @return array{0: string, 1: string, 2: ?int}|Refusal The choice; a refusal, in plain words, of a press
     *                                                      that names no item or no price, or an amount
     *                                                      that is none.
     */
    private function chosen(Request $request): array|Refusal
    {
        $price = FormInput::text($request, self::PRICE);
        if ($price !== '') {
            [$itemId, $itemPriceId] = array_pad(explode(':', $price, 2), 2, '');

            return $itemId === '' || $itemPriceId === '' ? self::notSent([]) : [$itemId, $itemPriceId, null];
        }
        $itemId = FormInput::text($request, self::CHOSEN);
        if ($itemId === '') {
            return self::notSent([]);
        }
        $currency = $this->organization->organization()?->currency;
        if ($currency === null) {
            return PortalRefusals::unreadable();
        }
        $prices = FormInput::group($request, self::CHOSEN_PRICE);
        $amounts = FormInput::group($request, self::AMOUNT);
        $itemPriceId = is_string($prices[$itemId] ?? null) && $prices[$itemId] !== '' ? $prices[$itemId] : null;
        $amount = is_string($amounts[$itemId] ?? null) ? MoneyAmount::minorUnits($amounts[$itemId], $currency) : null;
        if ($itemPriceId === null || $amount === null || $amount <= 0) {
            return self::notSent(array_filter([
                self::AMOUNT => $amount === null || $amount <= 0 ? MoneyForms::amountFault($currency) : null,
                self::CHOSEN_PRICE => $itemPriceId === null ? 'Choose how often.' : null,
            ]));
        }

        return [$itemId, $itemPriceId, $amount];
    }

    /**
     * The refusal of a press that could not be sent.
     *
     * @param  array<string, string>  $faults  What is wrong, by field.
     */
    private static function notSent(array $faults): Refusal
    {
        return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, self::NOT_SENT, 'The frontend could not send the gift: no item, no price, or an amount it cannot read.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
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
