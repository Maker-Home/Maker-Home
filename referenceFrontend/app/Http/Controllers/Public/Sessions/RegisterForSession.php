<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\CompletePurchaseRequest;
use App\ApiClient\CurrentToken;
use App\ApiClient\MoneyInput;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RegisterForSessionRequest;
use App\ApiClient\RegisterForSessionRequestDonation;
use App\ApiClient\RegisterForSessionRequestDonationAmount;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationState;
use App\ApiClient\SetPurchaseDiscountCodeRequest;
use App\ApiClient\SetPurchaseDonationRequest;
use App\ApiClient\SetPurchaseDonationRequestAmount;
use App\ApiClient\StartSessionPurchaseRequest;
use App\ApiClient\WalkInCodeInput;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\Payments\AmountShown;
use App\Support\Portal\PortalRefusals;
use App\Support\Sessions\PricingLevelChoices;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /sessions/{sessionId}/registrations`: the person signed in registers for a session from its panel
 * (docs/design.md EVT-3, EVT-12, AGE-6, `registerForSession`), themselves and the people they tick of those
 * the server names (`yours.others`: the people on their family account and their children), with or
 * without themselves; where they do not attend, the call is made on the path of the first person ticked,
 * an adult where one is, and the others go as its `attendeeIds`. Whom they may register is the server's
 * alone: an id it does not give the caller is refused in its words, and nothing is charged. With the saved card, or with another card typed at the checkout
 * page ({@see self::withAnotherCard()}). Nothing is signed here: whether they have signed what the session
 * asks holds nothing back, and each is signed on its own page (docs/design.md AGR-5). Where there is something
 * to pay, the server charges their saved card; the frontend sends no amount and no card.
 *
 * The form carries the idempotency key its page drew, so a second press registers once, and a press sent
 * again is answered the first charge. Where the server orders a charge, the press waits for it
 * ({@see ChargeWait}): it reads the charge a few times, a short pause apart, and answers only once it is
 * settled, so no page goes on as if the card were charged while it is not yet. Every answer goes back to
 * the session's page: registered; the card not charged and what to do, drawn on the panel; the payment
 * taking longer than usual, which the page then reads again until it is settled; or the server's refusal,
 * drawn on the panel in its own words with who was ticked put back.
 *
 * Where this browser keeps a session walk-in code for the session ({@see WalkInCodes}), each call that
 * registers carries it, with whoever is ticked: the person and the people they tick, and never a guest (docs/design.md EVT-40). The saved card is charged only where the form carries back the
 * amount its page drew: the price quote's for whoever was ticked, held to whom it was for as without a
 * code, or, for a person alone, the code's read's, where the code's read still gives that amount; in every
 * other case the press goes the way of another card, whatever method the form names, so the checkout
 * shows the amount before anything is charged. So does a press that carries
 * such an amount where no code is kept any more, since its page drew an amount no quote stands behind. A
 * press that goes through marks the code kept, which time then no longer drops ({@see WalkInCodes::pressed()}). The server's refusal of the
 * code forgets it, and the page is then drawn as it is for anybody. The call sends the amount the page
 * drew as `expectedTotal`; where the server refuses it as `priceChanged`, the page is drawn again from a
 * fresh read, with the server's words at the top of the side and the code kept.
 *
 * Without a code, a press with the saved card sends back the amount the price quote gave for the card,
 * their credit taken off (PAY-32, {@see MemberSide::SHOWN_FIELD}), as `expectedTotal`, so the saved card is
 * charged only what the page showed; where the server refuses it as `priceChanged`, the page is drawn again
 * with the server's words. The quote is for everyone the page had ticked, each seat priced for its person,
 * and the form says whom ({@see MemberSide::SHOWN_FOR_FIELD}); people brought along are charged nothing. A
 * press that ticks other people than the page priced registers nobody: the page is drawn again with who
 * was ticked, its amount quoted for them, and {@see PARTY_PRICED} at the top of the side, so the next press
 * sends the amount for the whole party.
 *
 * Without a code, the press also sends the discount code applied and the donation chosen on the panel
 * ({@see PanelChoices}, docs/design.md PAY-17, PAY-18), so the saved card is charged the amount the side
 * drew from the quote of both. Where the server refuses the code (`codeRefused`, a code used up since it
 * was applied), the code is forgotten and the server's words are drawn under its field; nothing was
 * charged and no seat is held. Once a registration goes through, both are forgotten. With another card,
 * the code and the donation are set on the purchase before its checkout, and the checkout is for the
 * `amountDue` of the last answer ({@see self::withAnotherCard()}).
 */
#[RespondsWith(PageReason::Payment)]
final readonly class RegisterForSession
{
    /** What the panel says once the server has registered everyone and nothing is left to pay. */
    public const string DONE = 'Registration confirmed';

    /** The code the panel's refusal carries where the card was not charged. */
    public const string NOT_CHARGED = 'cardNotCharged';

    /** What the panel says where nobody is ticked. */
    public const string NOBODY = 'Choose who is attending.';

    /** What the panel says where the press ticked other people than the amount it showed was for. */
    public const string PARTY_PRICED = 'Check the amount for everyone you chose, then register again.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who registers.
     * @param  FormOutcome  $outcome  Back to the session's page.
     * @param  UrlGenerator  $urls  The session's page.
     * @param  ChargeWait  $charges  The wait for the charge ordered.
     * @param  HeldPurchases  $held  The seat held for a card that is not saved.
     * @param  PayForSessionPurchase  $pay  The checkout of that seat.
     * @param  WalkInCodes  $walkIns  The session walk-in code kept for the session, which the calls carry.
     * @param  PanelChoices  $choices  The discount code and the donation chosen on the panel, which the calls carry.
     * @param  CheckoutStarts  $starts  The check of the plugin chosen with another card.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private ChargeWait $charges,
        private HeldPurchases $held,
        private PayForSessionPurchase $pay,
        private WalkInCodes $walkIns,
        private PanelChoices $choices,
        private CheckoutStarts $starts,
    ) {}

    /**
     * Register.
     *
     * @param  Request  $request  The form: its idempotency key, and who is coming.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $backTo = $this->urls->route('sessions.show', ['sessionId' => $sessionId]);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token instanceof Refusal ? $token : PortalRefusals::unreadable(), 'readCurrentToken', MemberSide::REGISTER_FORM, $backTo);
        }
        $coming = self::coming($request, $token->person->id);
        if ($coming === []) {
            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, self::NOBODY, 'No one who may be registered was ticked.', ['who' => self::NOBODY], null, null, null, null, null, null, null, null, null, null, null, null)), 'registerForSession', MemberSide::REGISTER_FORM, $backTo);
        }
        $walkIn = $this->walkIns->find($sessionId);
        $amountSent = FormInput::text($request, MemberSide::AMOUNT_FIELD) !== '';
        $shown = FormInput::filled($request, MemberSide::SHOWN_FIELD);
        $expected = $walkIn === null || $shown !== null ? null : $this->amountShown($request, $walkIn);
        if (FormInput::text($request, 'method') === MemberSide::ANOTHER || ($walkIn !== null && $expected === null && $shown === null) || ($walkIn === null && $amountSent)) {
            return $this->withAnotherCard($request, $sessionId, $token->person->id, $coming, $backTo);
        }
        $personId = in_array($token->person->id, $coming, true) ? $token->person->id : $coming[0];
        $attendeeIds = array_values(array_filter($coming, static fn (string $id): bool => $id !== $personId));
        $guests = $personId === $token->person->id && $walkIn === null ? Guests::chosen($request) : Omitted::Field;
        // The quote's amount, sent back where it is for everyone the press registers; where it was for
        // other people, the page is drawn again with the amount for them, and nothing is sent.
        if ($shown !== null) {
            if ($this->pricedFor($request, $token->person->id) !== self::sorted($coming)) {
                return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::PriceChanged->value, self::PARTY_PRICED), MemberSide::REGISTER_FORM, $backTo);
            }
            $expected = AmountShown::sent($shown);
        }
        $code = $walkIn === null ? $this->choices->code($sessionId) : null;
        $donation = $walkIn === null ? $this->choices->donation($sessionId) : null;
        $made = $this->api->registerForSession(
            $personId,
            new RegisterForSessionRequest($sessionId, $attendeeIds === [] ? Omitted::Field : $attendeeIds, $guests,
                pricingLevelIds: $this->levels($request, $sessionId, [$personId === $token->person->id ? PricingLevelChoices::SELF : $personId, ...$attendeeIds]),
                walkInCode: $walkIn ?? Omitted::Field, expectedTotal: $expected ?? Omitted::Field,
                code: $code ?? Omitted::Field,
                donation: $donation === null ? Omitted::Field : new RegisterForSessionRequestDonation($donation['priceId'],
                    $donation['amount'] === null || $donation['currency'] === null ? Omitted::Field : new RegisterForSessionRequestDonationAmount($donation['amount'], $donation['currency']))),
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        if ($made instanceof Refusal) {
            $this->walkIns->forgetWhereRefused($sessionId, $made);

            return $this->refusedChoosing($request, $sessionId, $made, 'registerForSession', $backTo);
        }
        $this->walkIns->pressed($sessionId);
        $this->choices->forget($sessionId);
        $paying = array_filter($made->registrations, static fn (Registration $registration): bool => $registration->state === RegistrationState::AwaitingPayment);
        if ($made->charge === null) {
            return $this->outcome->done($request, $backTo, $paying === [] ? self::DONE : MemberSide::PAYING_WORDS);
        }

        return $this->respond($request, $sessionId, $this->charges->settle($made->charge), $backTo);
    }

    /**
     * Register with a card that is not saved (docs/design.md R524, `startSessionPurchase`): the seats of who is
     * ticked now are held as a purchase at the member's price, and the browser goes to the checkout page,
     * which comes back to the session's page once it is paid. A purchase this browser kept is never paid in
     * its place: the server lets the member's own earlier one go, or refuses while one is being paid, and
     * that refusal is drawn on the panel with what is kept left as it is. The saved card is left as it is.
     * The plugin chosen to pay through is checked against those offered now before the seats are held
     * ({@see CheckoutStarts::checkChoice()}): a choice no longer offered, or none where several are,
     * holds nothing, and the panel is drawn again with the ways offered now.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session.
     * @param  string  $ownId  The person signed in.
     * @param  list<string>  $coming  Who is coming: each person ticked, in the order ticked.
     * @param  string  $backTo  The session's page.
     */
    private function withAnotherCard(Request $request, string $sessionId, string $ownId, array $coming, string $backTo): RedirectResponse
    {
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $checkoutKey = substr(hash('sha256', $key.'checkout'), 0, 32);
        $page = $this->urls->route('sessions.show', ['sessionId' => $sessionId], false);
        $walkIn = $this->walkIns->find($sessionId);
        $attendeeIds = array_values(array_filter($coming, static fn (string $id): bool => $id !== $ownId));
        $offered = $this->starts->offered($this->api);
        $choice = $this->starts->checkChoice($offered, $request);
        if ($choice !== null) {
            return $this->outcome->refused($request, $choice, 'listPaymentPlugins', MemberSide::REGISTER_FORM, $backTo);
        }
        $purchase = $this->api->startSessionPurchase($sessionId, new StartSessionPurchaseRequest(
            attends: in_array($ownId, $coming, true) ? Omitted::Field : false,
            attendeeIds: $attendeeIds === [] ? Omitted::Field : $attendeeIds,
            guestCount: in_array($ownId, $coming, true) && $walkIn === null ? Guests::chosen($request) : Omitted::Field,
            walkInCode: $walkIn ?? Omitted::Field,
            pricingLevelIds: $this->levels($request, $sessionId, [...(in_array($ownId, $coming, true) ? [PricingLevelChoices::SELF] : []), ...$attendeeIds]),
        ), $key);
        if ($purchase instanceof Refusal) {
            $this->walkIns->forgetWhereRefused($sessionId, $purchase);

            return $this->outcome->refused($request, $purchase, 'startSessionPurchase', MemberSide::REGISTER_FORM, $backTo);
        }
        $this->walkIns->pressed($sessionId);
        $this->held->keep($sessionId, $purchase->purchase->id, $purchase->secret, count($attendeeIds), null);
        $due = $purchase->purchase->amountDue;
        // Each call on the purchase goes with the version tag the call before it answered, from the start's on,
        // so nothing is read again for it: the code and the donation chosen on the panel first, the code first,
        // then the completion where nothing is left to pay.
        $etag = $purchase->purchase->etag;
        $code = $walkIn === null ? $this->choices->code($sessionId) : null;
        if ($code !== null) {
            $set = $this->api->setPurchaseDiscountCode($purchase->purchase->id, new SetPurchaseDiscountCodeRequest($purchase->secret, $code), $etag);
            if ($set instanceof Refusal) {
                return $this->refusedChoosing($request, $sessionId, $set, 'setPurchaseDiscountCode', $backTo);
            }
            $due = $set->amountDue;
            $etag = $set->etag;
        }
        $donation = $walkIn === null ? $this->choices->donation($sessionId) : null;
        if ($donation !== null) {
            $set = $this->api->setPurchaseDonation($purchase->purchase->id, new SetPurchaseDonationRequest($purchase->secret, $donation['priceId'],
                $donation['amount'] === null || $donation['currency'] === null ? Omitted::Field : new SetPurchaseDonationRequestAmount($donation['amount'], $donation['currency'])), $etag);
            if ($set instanceof Refusal) {
                return $this->refusedChoosing($request, $sessionId, $set, 'setPurchaseDonation', $backTo);
            }
            $due = $set->amountDue;
            $etag = $set->etag;
        }
        if ($due->amount === 0) {
            // The member's credit covers it: it is completed, with no card (PAY-32).
            $completed = $this->api->completePurchase($purchase->purchase->id, new CompletePurchaseRequest($purchase->secret), $etag, substr(hash('sha256', $key.'completion'), 0, 32));

            if ($completed instanceof Refusal) {
                return $this->outcome->refused($request, $completed, 'completePurchase', MemberSide::REGISTER_FORM, $backTo);
            }
            $this->choices->forget($sessionId);

            return $this->outcome->done($request, $backTo, self::DONE);
        }
        $started = $this->pay->pay($request, $purchase->purchase->id, $purchase->secret, AmountShown::answered($due), $page, $checkoutKey, $offered);
        if (! is_string($started)) {
            return $this->outcome->refused($request, $started, 'startPurchaseCheckout', MemberSide::REGISTER_FORM, $backTo);
        }
        $this->choices->forget($sessionId);

        return new RedirectResponse($started, 303);
    }

    /**
     * Back to the session's page with a refusal of a call that carried the panel's choices: a code the
     * server refuses (`codeRefused`) is forgotten, and its words drawn under the code's field; any other
     * refusal at the top of the side, with both choices kept.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session.
     * @param  Refusal  $refusal  The server's refusal.
     * @param  string  $operation  The operation that refused, for the log.
     * @param  string  $backTo  The session's page.
     */
    private function refusedChoosing(Request $request, string $sessionId, Refusal $refusal, string $operation, string $backTo): RedirectResponse
    {
        if ($refusal->error->code === RefusalCode::CodeRefused->value && $this->choices->code($sessionId) !== null) {
            $this->choices->forgetCode($sessionId);

            return $this->outcome->refused($request, $refusal, $operation, MemberSide::CODE_FORM, $backTo);
        }

        return $this->outcome->refused($request, $refusal, $operation, MemberSide::REGISTER_FORM, $backTo);
    }

    /**
     * The amount the page the press was made on drew from the session walk-in code's read, where the code's
     * read gives it now, as the call sends it back (`expectedTotal`), so the server charges the saved card
     * that amount or refuses with `priceChanged`: the form carries back the amount its page drew
     * ({@see MemberSide::AMOUNT_FIELD}), and the code is read again with its secret, at the pricing level
     * the form chose where it offered a choice (EVT-43). Null where the form carries none, the read fails or
     * gives no amount, or the amount is not the one drawn, as where another level was chosen than the one
     * the page priced: the press then goes to the checkout, which shows its own total.
     *
     * @param  Request  $request  The form.
     * @param  WalkInCodeInput  $walkIn  The code kept for the session.
     */
    private function amountShown(Request $request, WalkInCodeInput $walkIn): ?MoneyInput
    {
        $shown = FormInput::text($request, MemberSide::AMOUNT_FIELD);
        if ($shown === '') {
            return null;
        }
        $level = $request->input(PricingLevelChoices::OF_FIELD.'.'.PricingLevelChoices::SELF);
        $code = $this->api->readWalkInCode($walkIn->id, $walkIn->secret, is_string($level) && $level !== '' ? $level : null);
        $amount = $code instanceof Refusal ? null : WalkInCodes::due($code);

        return $amount !== null && WalkInCodes::shownAs($amount) === $shown ? WalkInCodes::expected($amount) : null;
    }

    /**
     * Whom the amount the form carries back was quoted for ({@see MemberSide::SHOWN_FOR_FIELD}), in order
     * of their ids: the person alone where the form names nobody.
     *
     * @param  Request  $request  The form.
     * @param  string  $ownId  The person signed in.
     * @return list<string>
     */
    private function pricedFor(Request $request, string $ownId): array
    {
        $sent = array_values(array_filter(explode(',', FormInput::text($request, MemberSide::SHOWN_FOR_FIELD)), static fn (string $id): bool => $id !== ''));

        return self::sorted($sent === [] ? [$ownId] : $sent);
    }

    /**
     * Some ids, each once, in order.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * Back to the session's page with what the charge came to: registered; the card not charged, drawn on
     * the panel as the press's refusal; still being settled, the charge kept for the page to read again;
     * or, where the server no longer gives the charge, the page as the server then answers it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $sessionId  The session.
     * @param  ChargeOutcome  $outcome  What the charge came to.
     * @param  string  $backTo  The session's page.
     */
    private function respond(Request $request, string $sessionId, ChargeOutcome $outcome, string $backTo): RedirectResponse
    {
        if ($outcome->waiting() && $outcome->chargeId !== null) {
            $this->charges->remember($sessionId, $outcome->chargeId);

            return $this->outcome->to($backTo);
        }
        $this->charges->forget($sessionId);
        if ($outcome->words !== null) {
            return $this->outcome->refusedShown($request, new ShownRefusal(self::NOT_CHARGED, $outcome->words), MemberSide::REGISTER_FORM, $backTo);
        }

        if ($outcome->state === ChargeOutcome::TAKEN_STATE) {
            return $this->outcome->done($request, $backTo, self::DONE);
        }

        return $this->outcome->to($backTo);
    }

    /**
     * Who is coming: the person alone where the form asks no one, else each one ticked, once, in the
     * order ticked. Whether the person may register each is the server's to answer.
     *
     * @param  Request  $request  The form.
     * @param  string  $ownId  The person's own id.
     * @return list<string>
     */
    public static function coming(Request $request, string $ownId): array
    {
        if (! FormInput::ticked($request, 'whoAsked')) {
            return [$ownId];
        }

        return array_values(array_unique(FormInput::values($request, 'who')));
    }

    /**
     * The pricing level of each person registered, in the order they are seated, as the form chose them
     * (docs/design.md EVT-43); left out where the session offers one level, or cannot be read, so the server
     * gives its one level or says a choice is needed.
     *
     * @param  Request  $request  The form, with each person's choice by key.
     * @param  string  $sessionId  The session.
     * @param  list<string>  $keys  Each person's key, in the order they are seated.
     * @return list<string>|Omitted
     */
    private function levels(Request $request, string $sessionId, array $keys): array|Omitted
    {
        $sent = $request->input(PricingLevelChoices::OF_FIELD);
        if (! is_array($sent) || $sent === []) {
            return Omitted::Field;
        }
        $session = $this->api->readSession($sessionId);
        if ($session instanceof Refusal) {
            return Omitted::Field;
        }
        $chosen = PricingLevelChoices::chosenFor($session, $sent, $keys);

        return $chosen === [] ? Omitted::Field : $chosen;
    }
}
