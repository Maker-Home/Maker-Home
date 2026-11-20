<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\MoneyInput;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RegisterForEventRequest;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationState;
use App\ApiClient\StartEventPurchaseRequest;
use App\ApiClient\WalkInCodeInput;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Payments\AmountShown;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /events/{eventId}/registrations`: the person signed in registers for an event from its panel
 * (docs/design.md EVT-3, EVT-12, AGE-6, `registerForEvent`), themselves, or, as a guardian, the children
 * they tick, with or without themselves; with the saved card, or with another card typed at the checkout
 * page ({@see self::withAnotherCard()}). Nothing is signed here: whether they have signed the waiver
 * holds nothing back, and it is signed on its own page (docs/design.md AGR-5). Where there is something
 * to pay, the server charges their saved card; the frontend sends no amount and no card.
 *
 * The form carries the idempotency key its page drew, so a second press registers once, and a press sent
 * again is answered the first charge. Where the server orders a charge, the press waits for it
 * ({@see ChargeWait}): it reads the charge a few times, a short pause apart, and answers only once it is
 * settled, so no page goes on as if the card were charged while it is not yet. Every answer goes back to
 * the event's page: registered; the card not charged and what to do, drawn on the panel; the payment
 * taking longer than usual, which the page then reads again until it is settled; or the server's refusal,
 * drawn on the panel in its own words with who was ticked put back.
 *
 * Where this browser keeps an event walk-in code for the event ({@see WalkInCodes}), each call that
 * registers carries it, and the person registers alone (docs/design.md EVT-40). The saved card is charged
 * only where the form carries back the amount its page drew from the code's read and the code's read
 * still gives that amount; in every other case the press goes the way of another card, whatever method the
 * form names, so the checkout shows the amount before anything is charged. So does a press that carries
 * such an amount where no code is kept any more, since its page drew an amount no quote stands behind. A
 * press that goes through marks the code kept, which time then no longer drops ({@see WalkInCodes::pressed()}). The server's refusal of the
 * code forgets it, and the page is then drawn as it is for anybody. The call sends the amount the page
 * drew as `expectedTotal`; where the server refuses it as `priceChanged`, the page is drawn again from a
 * fresh read, with the server's words at the top of the side and the code kept.
 */
final readonly class RegisterForEvent
{
    /** What the panel says once the server has registered everyone and nothing is left to pay. */
    public const string DONE = 'You are registered.';

    /** The code the panel's refusal carries where the card was not charged. */
    public const string NOT_CHARGED = 'cardNotCharged';

    /** What the panel says where nobody is ticked. */
    public const string NOBODY = 'Choose who is attending.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who registers, and their children.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     * @param  ChargeWait  $charges  The wait for the charge ordered.
     * @param  AdminFeedback  $feedback  Where the panel's words of the charge are kept for the page.
     * @param  HeldPurchases  $held  The seat held for a card that is not saved.
     * @param  PayForEventPurchase  $pay  The checkout of that seat.
     * @param  WalkInCodes  $walkIns  The event walk-in code kept for the event, which the calls carry.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private ChargeWait $charges,
        private AdminFeedback $feedback,
        private HeldPurchases $held,
        private PayForEventPurchase $pay,
        private WalkInCodes $walkIns,
    ) {}

    /**
     * Register.
     *
     * @param  Request  $request  The form: its idempotency key, and who is coming.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $backTo = $this->urls->route('events.event', ['eventId' => $eventId]);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token instanceof Refusal ? $token : PortalRefusals::unreadable(), 'readCurrentToken', MemberSide::REGISTER_FORM, $backTo);
        }
        $coming = $this->coming($request, $token->personId);
        if ($coming === []) {
            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::Malformed->value, self::NOBODY, 'No one who may be registered was ticked.', ['who' => self::NOBODY], null, null, null, null, null, null, null, null, null, null, null, null)), 'registerForEvent', MemberSide::REGISTER_FORM, $backTo);
        }
        $walkIn = $this->walkIns->find($eventId);
        $amountSent = FormInput::text($request, MemberSide::AMOUNT_FIELD) !== '';
        $expected = $walkIn === null ? null : $this->amountShown($request, $walkIn);
        if (FormInput::text($request, 'method') === MemberSide::ANOTHER || ($walkIn !== null && $expected === null) || ($walkIn === null && $amountSent)) {
            return $this->withAnotherCard($request, $eventId, $token->personId, $coming, $backTo);
        }
        if ($walkIn !== null) {
            $coming = [$token->personId];
        }
        $personId = in_array($token->personId, $coming, true) ? $token->personId : $coming[0];
        $childIds = array_values(array_filter($coming, static fn (string $id): bool => $id !== $personId));
        $made = $this->api->registerForEvent(
            $personId,
            new RegisterForEventRequest($eventId, $childIds === [] ? Omitted::Field : $childIds, $personId === $token->personId && $walkIn === null ? Guests::chosen($request) : Omitted::Field, $walkIn ?? Omitted::Field, $expected ?? Omitted::Field),
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        if ($made instanceof Refusal) {
            $this->walkIns->forgetWhereRefused($eventId, $made);

            return $this->outcome->refused($request, $made, 'registerForEvent', MemberSide::REGISTER_FORM, $backTo);
        }
        $this->walkIns->pressed($eventId);
        $paying = array_filter($made->registrations, static fn (Registration $registration): bool => $registration->state === RegistrationState::AwaitingPayment);
        if ($made->charge === null) {
            return $this->outcome->done($request, $backTo, $paying === [] ? self::DONE : MemberSide::PAYING_WORDS);
        }

        return $this->answer($request, $eventId, $this->charges->settle($made->charge), $backTo);
    }

    /**
     * Register with a card that is not saved (docs/design.md R524, `startEventPurchase`): the seats of who is
     * ticked now are held as a purchase at the member's price, and the browser goes to the checkout page,
     * which comes back to the event's page once it is paid. A purchase this browser kept is never paid in
     * its place: the server lets the member's own earlier one go, or refuses while one is being paid, and
     * that refusal is drawn on the panel with what is kept left as it is. The saved card is left as it is.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $ownId  The person signed in.
     * @param  list<string>  $coming  Who is coming: the person and each child ticked.
     * @param  string  $backTo  The event's page.
     */
    private function withAnotherCard(Request $request, string $eventId, string $ownId, array $coming, string $backTo): RedirectResponse
    {
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $checkoutKey = substr(hash('sha256', $key.'checkout'), 0, 32);
        $page = $this->urls->route('events.event', ['eventId' => $eventId], false);
        $walkIn = $this->walkIns->find($eventId);
        if ($walkIn !== null) {
            $coming = [$ownId];
        }
        $childIds = array_values(array_filter($coming, static fn (string $id): bool => $id !== $ownId));
        $purchase = $this->api->startEventPurchase($eventId, new StartEventPurchaseRequest(
            attends: in_array($ownId, $coming, true) ? Omitted::Field : false,
            childIds: $childIds === [] ? Omitted::Field : $childIds,
            guestCount: in_array($ownId, $coming, true) && $walkIn === null ? Guests::chosen($request) : Omitted::Field,
            walkInCode: $walkIn ?? Omitted::Field,
        ), $key);
        if ($purchase instanceof Refusal) {
            $this->walkIns->forgetWhereRefused($eventId, $purchase);

            return $this->outcome->refused($request, $purchase, 'startEventPurchase', MemberSide::REGISTER_FORM, $backTo);
        }
        $this->walkIns->pressed($eventId);
        $this->held->keep($eventId, $purchase->purchase->id, $purchase->secret, count($childIds), null);
        $started = $this->pay->pay($request, $purchase->purchase->id, $purchase->secret, AmountShown::answered($purchase->purchase->price->total), $page, $checkoutKey);
        if (! is_string($started)) {
            return $this->outcome->refused($request, $started, 'startPurchaseCheckout', MemberSide::REGISTER_FORM, $backTo);
        }

        return new RedirectResponse($started, 303);
    }

    /**
     * The amount the page the press was made on drew from the event walk-in code's read, where the code's
     * read gives it now, as the call sends it back (`expectedTotal`), so the server charges the saved card
     * that amount or refuses with `priceChanged`: the form carries back the amount its page drew
     * ({@see MemberSide::AMOUNT_FIELD}), and the code is read again with its secret. Null where the form
     * carries none, the read fails or gives no amount, or the amount is not the one drawn.
     *
     * @param  Request  $request  The form.
     * @param  WalkInCodeInput  $walkIn  The code kept for the event.
     */
    private function amountShown(Request $request, WalkInCodeInput $walkIn): ?MoneyInput
    {
        $shown = FormInput::text($request, MemberSide::AMOUNT_FIELD);
        if ($shown === '') {
            return null;
        }
        $code = $this->api->readEventWalkInCode($walkIn->id, $walkIn->secret);
        $amount = $code instanceof Refusal ? null : WalkInCodes::amount($code);

        return $amount !== null && WalkInCodes::shownAs($amount) === $shown ? WalkInCodes::expected($amount) : null;
    }

    /**
     * Back to the event's page with what the charge came to: registered; the card not charged, drawn on
     * the panel as the press's refusal; still being settled, the charge kept for the page to read again;
     * or, where the server no longer gives the charge, the page as the server then answers it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The event.
     * @param  ChargeOutcome  $outcome  What the charge came to.
     * @param  string  $backTo  The event's page.
     */
    private function answer(Request $request, string $eventId, ChargeOutcome $outcome, string $backTo): RedirectResponse
    {
        if ($outcome->waiting() && $outcome->chargeId !== null) {
            $this->charges->remember($eventId, $outcome->chargeId);

            return new RedirectResponse($backTo, 303);
        }
        $this->charges->forget($eventId);
        if ($outcome->words !== null) {
            $this->feedback->refused(new ShownRefusal(self::NOT_CHARGED, $outcome->words), MemberSide::REGISTER_FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }

        if ($outcome->state === ChargeOutcome::TAKEN_STATE) {
            return $this->outcome->done($request, $backTo, self::DONE);
        }

        return new RedirectResponse($backTo, 303);
    }

    /**
     * Who is coming: the person alone where the form asks no one, else each one ticked who is the person
     * or one of their children, in the order ticked. Anyone else named is left out.
     *
     * @param  Request  $request  The form.
     * @param  string  $ownId  The person's own id.
     * @return list<string>
     */
    private function coming(Request $request, string $ownId): array
    {
        if (! FormInput::ticked($request, 'whoAsked')) {
            return [$ownId];
        }
        $coming = [];
        foreach (FormInput::values($request, 'who') as $id) {
            if (($id === $ownId || $this->person->isGuardianOf($id)) && ! in_array($id, $coming, true)) {
                $coming[] = $id;
            }
        }

        return $coming;
    }
}
