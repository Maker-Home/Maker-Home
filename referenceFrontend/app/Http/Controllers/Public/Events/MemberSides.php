<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\CalendarMissing;
use App\ApiClient\CalendarOther;
use App\ApiClient\CurrentToken;
use App\ApiClient\EventPriceFor;
use App\ApiClient\EventWalkInCode;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\LinkedRegistration;
use App\ApiClient\Money;
use App\ApiClient\Omitted;
use App\ApiClient\PaymentMethodType;
use App\ApiClient\PaymentsSavedMethod;
use App\ApiClient\Person;
use App\ApiClient\PricingQuoteWithCredit;
use App\ApiClient\PurchaseState;
use App\ApiClient\QuotePriceRequest;
use App\ApiClient\QuotePriceRequestItems;
use App\ApiClient\QuotePriceRequestItemsAmount;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RegistrationNoShow;
use App\ApiClient\RegistrationRestsOn;
use App\ApiClient\RegistrationState;
use App\ApiClient\WaitlistEntry;
use App\ApiClient\WaitlistEntryState;
use App\Http\Controllers\Portal\Registrations\LinkedCancels;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\PaymentChoice;
use App\Services\Events\EventToSign;
use App\Services\Portal\PortalPerson;
use App\Services\Purchases\DiscountCodePart;
use App\Services\Purchases\DiscountCodeWords;
use App\Services\Purchases\DonationLine;
use App\Services\Purchases\DonationLinePart;
use App\Services\Purchases\RefundWords;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MoneyAmount;
use App\Support\Api\ShownRefusal;
use App\Support\Events\PricingLevelChoices;
use App\Support\Payments\AmountShown;
use App\Support\Portal\AttendanceWords;
use App\Support\Portal\NoShowAppealWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Reads what the member's side of an event's panel draws for the person signed in ({@see MemberSide}),
 * from the event as readEvent answered it and from what the server answers beside it. Every fact is the
 * server's:
 *
 * - **What the event is to them:** `yours`: registered, how it stands and whether they may cancel it
 *   now; free to register; or what is missing, in the words registering would refuse with.
 * - **The amount on the button:** quotePrice, for the seat and for the materials fee where each is more
 *   than nothing, priced together, since one invoice holds both lines: what the card is charged, its
 *   `amountDue`, with "Credit" and "You pay" under the price where the quote says some of the person's credit
 *   comes off (PAY-32). The form carries that amount back ({@see MemberSide::SHOWN_FIELD}), and the press that
 *   registers the person alone sends it as `expectedTotal`, so the saved card is charged only that.
 * - **A discount code and a donation** (PAY-17, PAY-18): where there is something to pay and no event
 *   walk-in code, the code applied and the donation chosen on this panel ({@see PanelChoices}) are quoted
 *   with the seats, the code as the quote's `code` and the donation as one more item, and the side draws the
 *   quote's lines and total. Where the quote now refuses a code kept (`codeRefused`, `overLimit`), the code
 *   is forgotten and the server's words drawn under its field; where it refuses with a donation kept, the
 *   donation is forgotten and the words drawn under the line; either way the side is quoted again without
 *   it. The donations offered are those the Donate page lists, given once ({@see DonationLine}).
 * - **The saved card:** listPersonPaymentMethods, the one their payments are charged to; beside it, or
 *   alone where they have none, another card, typed at the checkout (R524).
 * - **A seat held for another card:** where the last press paid with a card that is not saved
 *   ({@see HeldPurchases}), the purchase is read once: its payment still going through, the side says so
 *   and checks again; paid, it says they are registered; not given, the server's words.
 * - **What is to sign:** each agreement the server names as still to sign, `yours.toSign` in its order, by
 *   its document id and the number of its current version, which is the one they sign now, and by its
 *   title ({@see EventToSign::of()}): the side offers to sign each now, on its own page, which comes back
 *   here, or to register and sign later. It never holds the button back, and
 *   once they have signed the side says nothing of it. Registered, the confirmation reminds them, and
 *   after it the side says "Still to sign:" with each, while anything is left.
 * - **The charge of the last press:** where the press that registered left its charge still being
 *   settled ({@see ChargeWait}), it is read once: still not settled, the side says so and checks again;
 *   settled, the side says what came of it, registered or the card not charged, and forgets it.
 * - **Who is attending** (EVT-3, EVT-12, AGE-6): wherever the server names other people the person may
 *   register (`yours.others`, or the code's read's), "Me" first and ticked, then each of them in the
 *   server's order, adults first: a child with "Under 18", or "Under 18. Comes with a guardian." where the
 *   event takes them only with one (`guardianNeeded`, which keeps the tick); anyone else the server says
 *   cannot be registered now drawn disabled with its words, never left out. Under the list, where it holds
 *   another adult and the event asks something to be signed, that each adult signs their own. Where it
 *   names nobody and the person is on a family account with no date of birth on record, the side asks them
 *   to add it to their profile.
 * - **The waiting list:** `yours.waitlistEntry` and the event's `seats` (EVT-31): a place with a seat
 *   offered, a place still waiting, or, where everyone waiting is told and the server says they may
 *   register, the seat open to them. Where they hold no place, the server says registering is refused as
 *   full, and its waiting list is open, they may join it; any other thing missing is said as it is.
 * - **A missed class** (EVT-21, EVT-22): `yours.registration.noShow`, the registration's own no-show: "No-show" or
 *   "Excused", Appeal while it may be appealed and no appeal is on file, or the appeal's status.
 * - **A block** (EVT-21): where what is missing is `registrationBlocked`, from the event's `yours` or the
 *   code's read's, the side draws "Register" disabled with the server's words under it. A walk-in code
 *   never lifts a block.
 *
 * - **An event walk-in** (EVT-40): for a person an instructor lets in with a code, whether they may
 *   register, what is missing and the agreements still to sign are the code's read's `yours`, which counts
 *   what the code lifts; nothing of the waiting list, the discount code, the donation or guests is drawn.
 *   Where the event takes a child and their record names children, the side is the one that registers
 *   without a code: who is coming, the person ticked and each child a tick, and the amount on the button
 *   quotePrice's for whoever is ticked, carried back with whom it is for, as without a code; where the
 *   quote is refused, as for a class already over, no amount is drawn, the saved card is not offered, and
 *   the press goes to the checkout, which shows its own total. Anyone else registers alone: the amount on
 *   the button is the code's read's own `price`, the seat and the materials fee together
 *   ({@see WalkInCodes::amount()}), with no quote, and the form carries it back, so the press charges the
 *   saved card only an amount this page showed ({@see RegisterForEvent}). Where the read gives the event
 *   and no amount that can be shown, no amount is drawn, the saved card is not offered, and the press goes
 *   to the checkout, which shows its own total; where it gives no event, the side says it cannot tell now.
 *
 * - **The ways to pay** (PAY-4): where the side registers with something to pay, the plugins offered for
 *   the checkout the event says a purchase of its seats asks, drawn while "Another card" is chosen, and
 *   in "Take the seat" where a seat is offered that costs the person something ({@see EventPaymentChoice}).
 *
 * Nothing is read that the side does not draw: a person registered is asked for no card, and an event
 * with nothing to pay for no quote. Cancel carries the version tag of the registration as `yours` gives it,
 * with no read of its own; Leave the waiting list carries the place's, as `yours` answers it.
 */
final readonly class MemberSides
{
    /** What the side says where the server says the person may not register and gives no words. */
    public const string CANNOT = 'You cannot register for this event now.';

    /** What the side says under another person the server says cannot be registered now and gives no words. */
    public const string CANNOT_THEM = 'They cannot be registered for this event now.';

    /** A seat held for a card that is not saved whose payment is still going through. */
    private const string GOING_THROUGH = 'goingThrough';

    /** What the purchase this browser holds is while a charge for it is not settled. */
    private const string UNDER_WAY = 'underWay';

    /** A seat held for a card that is not saved, paid and registered. */
    private const string PAID = 'paid';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is signed in: their id and record.
     * @param  RefusalsForPeople  $refusals  A refusal as the side shows it.
     * @param  IdempotencyKeys  $keys  The key of the side's form.
     * @param  UrlGenerator  $urls  Where the discount code and the donation line send.
     * @param  ClockInterface  $clock  Now, for what canceling now gives back.
     * @param  ChargeWait  $charges  The charge the last press left still being settled.
     * @param  HeldPurchases  $held  The seat held where the person pays with a card that is not saved.
     * @param  LinkedCancels  $linkedCancels  The linked registrations a cancel takes with it.
     * @param  OrganizationTime  $organization  The time zone an offer's time is shown in.
     * @param  PanelChoices  $choices  The discount code and the donation chosen on the panel.
     * @param  DonationLine  $donations  The donations the side offers.
     * @param  EventToSign  $toSign  What is still to sign, with the page that signs each.
     * @param  CheckoutStarts  $starts  The ways to pay another card or a seat offered is paid through.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private PortalPerson $person,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private ClockInterface $clock,
        private ChargeWait $charges,
        private HeldPurchases $held,
        private LinkedCancels $linkedCancels,
        private OrganizationTime $organization,
        private PanelChoices $choices,
        private DonationLine $donations,
        private EventToSign $toSign,
        private CheckoutStarts $starts,
    ) {}

    /**
     * The side for the person signed in.
     *
     * @param  Request  $request  The page's request, with what the last press left.
     * @param  CalendarEvent  $event  The event, as readEvent answered it to them.
     * @param  EventPanel  $panel  The panel's words, whose facts say when and where.
     * @param  FormFaults  $faults  What the last press left: its refusal, or what it did.
     * @param  ?EventWalkInCode  $code  The event walk-in code kept for the event, as its read answers it
     *                                  to them; null where none is kept.
     */
    public function of(Request $request, CalendarEvent $event, EventPanel $panel, FormFaults $faults, ?EventWalkInCode $code = null): MemberSide
    {
        $walkIn = $code?->yours;
        // What the card is charged: the code's price less the person's credit, as its read says (PAY-32).
        $amount = $code === null ? null : WalkInCodes::due($code);
        $credit = $code?->creditApplied !== null && $code->creditApplied->amount > 0 && $amount !== null ? [MoneyAmount::shown($code->creditApplied->amount, $code->creditApplied->currency), MoneyAmount::shown($amount->amount, $amount->currency)] : null;
        $refusal = $faults->refusalFor(MemberSide::REGISTER_FORM) ?? $faults->refusalFor(MemberSide::CANCEL_FORM) ?? $faults->refusalFor(MemberSide::WAITLIST_FORM);
        $terms = $event->terms;
        $registration = $event->yours?->registration;
        if ($terms !== null && $registration !== null) {
            $terms = TermsWords::forRegistration($terms, $registration->fullRefundUntil);
        }
        $paid = $code === null ? self::paid($event) : $amount === null || $amount->amount > 0;
        $closing = $terms === null ? '' : TermsWords::closingLine($terms, self::firstStart($event), $paid);
        $done = $faults->done;
        // A press of the discount code is said by the page's notice alone: the side's own done is a registration's.
        $done = DiscountCodeWords::doneOf($done) === null ? $done : null;
        $chargeId = $this->charges->remembered($event->id);
        if ($chargeId !== null) {
            $outcome = $this->charges->check($chargeId);
            if ($outcome->waiting()) {
                return new MemberSide(MemberSide::WAITING, null, null, null, [], null, [], $closing, null, null, $refusal, $done, '', $chargeId);
            }
            $this->charges->forget($event->id);
            if ($outcome->words !== null) {
                $refusal = new ShownRefusal(RegisterForEvent::NOT_CHARGED, $outcome->words);
            } elseif ($outcome->state === ChargeOutcome::TAKEN_STATE) {
                $done = RegisterForEvent::DONE;
            }
        }
        $held = $this->heldPurchase($event->id);
        if ($held === self::GOING_THROUGH) {
            return new MemberSide(MemberSide::WAITING, null, null, null, [], null, [], $closing, null, null, $refusal, $done, '', $event->id);
        }
        if ($held === self::UNDER_WAY || (($event->yours->paymentUnderWay ?? false) && $registration === null)) {
            return self::side(MemberSide::MISSING, '', $closing, $refusal, $done, MemberSide::UNDER_WAY_WORDS);
        }
        if ($held instanceof ShownRefusal) {
            $refusal = $held;
        } elseif ($held === self::PAID && $registration !== null) {
            $done = RegisterForEvent::DONE;
        }
        $yours = $event->yours;
        if ($code !== null ? $walkIn === null : ($yours === null || $terms === null)) {
            return self::side(MemberSide::UNKNOWN, '', $closing, $refusal, $done);
        }
        // Each of what is left to sign is offered, in the server's order.
        $toSign = $this->toSign->of($event, $walkIn !== null ? $walkIn->toSign : $yours->toSign);
        if ($terms !== null && $registration !== null) {
            $paying = $registration->state === RegistrationState::AwaitingPayment;
            $now = \DateTimeImmutable::createFromInterface($this->clock->now());

            return self::side(
                $paying ? MemberSide::PAYING : MemberSide::REGISTERED,
                $this->keys->forForm($request, MemberSide::CANCEL_FORM), $closing, $refusal, $done,
                givenBack: $paying || ! $registration->mayCancel ? null : TermsWords::withFee(TermsWords::givenBack($terms, $now, $paid), TermsWords::feeKept($registration, $event, $now, $this->organization->zone())),
                // Where the event offers several pricing levels, the line names the one they registered as (EVT-43).
                registeredLine: PricingLevelChoices::several($event) && $registration->pricingLevel?->name !== null
                    ? implode(' · ', array_filter([self::whenAndWhere($panel), $registration->pricingLevel->name], static fn (?string $part): bool => $part !== null && $part !== ''))
                    : self::whenAndWhere($panel),
                registrationId: $registration->id,
                toSign: $toSign,
                mayCancel: $registration->mayCancel,
                restsOn: $paying ? [] : $registration->restsOn,
                linked: $paying ? [] : $registration->linked,
                linkedCancel: $this->linkedCancels->of($registration->id, $paying ? [] : $registration->linked),
                noShow: $registration->noShow,
                now: $now,
                registrationTag: $registration->etag,
            );
        }
        $key = $this->keys->forForm($request, MemberSide::REGISTER_FORM);
        if ($walkIn !== null) {
            if (! $walkIn->mayRegister) {
                return self::side(self::missingState($walkIn->missing), $key, $closing, $refusal, $done, $walkIn->missing->words ?? self::CANNOT);
            }
            $who = $this->who($walkIn->others);
            if ($code->event !== null && $who !== []) {
                // The person brings the people the code's read names with them, the party priced as without a code.
                $party = self::paid($event);

                return $this->registering($event, $key, $closing, $refusal, $done, $party, $toSign, $who, walkInAmount: $party ? null : $amount, people: self::party($request, $who), walkInParty: true,
                    adultsSign: self::adultsSign($event, $walkIn->others), levelsSent: $request->old(PricingLevelChoices::OF_FIELD));
            }
            if ($amount === null && $code->event !== null) {
                // The price cannot be said: no amount and no saved card, so the press goes to the checkout, which shows its own total.
                return self::side(MemberSide::REGISTER, $key, $closing, $refusal, $done, button: 'Register and pay', toSign: $toSign, paid: true, payChoice: $this->payChoice($event, true));
            }
            if ($amount === null) {
                return self::side(MemberSide::UNKNOWN, '', $closing, $refusal, $done);
            }

            return $this->registering($event, $key, $closing, $refusal, $done, $paid, $toSign, [], walkInAmount: $amount, walkInCredit: $credit, askDateOfBirth: $this->asksDateOfBirth($walkIn->others));
        }
        $entry = WaitlistWords::standing($yours->waitlistEntry) ? $yours->waitlistEntry : null;
        if ($entry !== null && ($entry->state === WaitlistEntryState::Offered || ! $yours->mayRegister)) {
            $waitlistKey = $this->keys->forForm($request, MemberSide::WAITLIST_FORM);
            $words = WaitlistWords::place($entry, $this->organization->zone(), \DateTimeImmutable::createFromInterface($this->clock->now()));

            $offered = WaitlistWords::offered($entry);
            // Taking the seat offered registers the people ticked along with the person, as registering does.
            $others = $offered ? ($yours->others ?? []) : [];

            return new MemberSide(MemberSide::WAITLISTED, null, null, null, [], null, $this->who($others), $closing, null, null, $refusal, $done, $waitlistKey,
                waitlistWords: $words, waitlistEntryId: $entry->id, waitlistEntryTag: $entry->etag, offered: $offered, payChoice: $offered && self::paid($event) ? $this->payChoice($event, false) : PaymentChoice::none(),
                adultsSign: self::adultsSign($event, $others), waitlistLevelId: $entry->pricingLevel?->id);
        }
        if (! $yours->mayRegister) {
            if (($event->seats->waitlistOpen ?? false) && ($yours->missing->code ?? null) === RefusalCode::EventFull->value) {
                return new MemberSide(MemberSide::JOIN, null, null, null, [], null, [], $closing, null, null, $refusal, $done,
                    $this->keys->forForm($request, MemberSide::WAITLIST_FORM), waitlistWords: WaitlistWords::full($event));
            }

            return self::side(self::missingState($yours->missing), $key, $closing, $refusal, $done, $yours->missing->words ?? self::CANNOT);
        }

        $others = $yours->others ?? [];
        $who = $this->who($others);

        return $this->registering($event, $key, $closing, $refusal, $done, $paid, $toSign, $who, $entry?->id, people: $who !== [] ? self::party($request, $who) : null,
            waitlistEntryTag: $entry?->etag, choosing: $request, waitlistPlace: $entry,
            joinKey: $entry === null && PricingLevelChoices::waitable($event) !== [] ? $this->keys->forForm($request, MemberSide::WAITLIST_FORM) : null, codeRefusal: $faults->refusalFor(MemberSide::CODE_FORM), donationRefusal: $faults->refusalFor(MemberSide::DONATION_FORM),
            adultsSign: self::adultsSign($event, $others), askDateOfBirth: $this->asksDateOfBirth($others), levelsSent: $request->old(PricingLevelChoices::OF_FIELD));
    }

    /**
     * The side that registers: the saved card and the amount the server quotes where there is something
     * to pay, who is attending where the server names others the person may register, and the waiting
     * list's seat open to them.
     * Where the side is drawn for choosing ({@see $choosing}), it offers the discount code and the
     * donation line too, quotes what is kept of them, and draws the quote's lines where either is kept.
     * Where it draws neither, as for an event with nothing to pay, what is kept of both is forgotten, so
     * the press that registers sends no choice the side did not show.
     *
     * @param  CalendarEvent  $event  The event.
     * @param  string  $key  The idempotency key of the side's form.
     * @param  string  $closing  The closing line.
     * @param  ?ShownRefusal  $refusal  The refusal of the last press.
     * @param  ?string  $done  What the last press did.
     * @param  bool  $paid  Whether registering has something to pay.
     * @param  list<array{documentId: string, title: string, href: string}>  $toSign  Each agreement still to sign, with the page that signs it ({@see EventToSign::of()}); empty for none offered.
     * @param  list<array{id: string, name: string, own: bool, disabled: bool, words: ?string}>  $who  Who may attend ({@see who()}); empty for the person alone.
     * @param  ?string  $waitlistEntryId  Their place on the waiting list whose seat is open to them; null for none.
     * @param  ?Money  $walkInAmount  For a person let in with an event walk-in code, what registering charges
     *                                their card as the code's read says, in place of a quote; null otherwise.
     * @param  ?array{0: string, 1: string}  $walkInCredit  For that person, the credit that comes off the code's
     *                                                      price and what they pay, in words; null where none comes off.
     *                                                      For anyone else, the quote's is drawn.
     * @param  ?list<string>  $people  Whom the quote prices a seat for: the people ticked when the last
     *                                 press was drawn back ({@see party()}); null for the person alone.
     * @param  ?Request  $choosing  The page's request, where the side offers the discount code and the
     *                              donation line; null where it does not, as for an event walk-in code.
     * @param  ?ShownRefusal  $codeRefusal  The refusal of the last press of the discount code.
     * @param  ?ShownRefusal  $donationRefusal  The refusal of the last press of the donation line.
     * @param  ?string  $waitlistEntryTag  The version tag of that place, as `yours` answers it; null for none.
     * @param  bool  $walkInParty  Whether the person registers others with an event walk-in code, so a quote
     *                             refused draws the press to the checkout, which shows its own total, in
     *                             place of the server's words.
     * @param  bool  $adultsSign  Whether the side says that each adult signs their own agreements ({@see adultsSign()}).
     * @param  bool  $askDateOfBirth  Whether the side asks the person to add their date of birth ({@see asksDateOfBirth()}).
     * @param  array<array-key, mixed>|string|null  $levelsSent  What the last press chose of each person's pricing level, by key; null where nothing was sent back (EVT-43).
     * @param  ?WaitlistEntry  $waitlistPlace  Their place on a waiting list, where they hold one; a place in a pricing level's list is said with its level and position (EVT-31).
     * @param  ?string  $joinKey  The idempotency key of joining a sold-out pricing level's waiting list; null where none is offered.
     */
    private function registering(CalendarEvent $event, string $key, string $closing, ?ShownRefusal $refusal, ?string $done, bool $paid, array $toSign, array $who, ?string $waitlistEntryId = null, ?Money $walkInAmount = null, ?array $walkInCredit = null, ?array $people = null, ?Request $choosing = null, ?ShownRefusal $codeRefusal = null, ?ShownRefusal $donationRefusal = null, ?string $waitlistEntryTag = null, bool $walkInParty = false, bool $adultsSign = false, bool $askDateOfBirth = false, mixed $levelsSent = null, ?WaitlistEntry $waitlistPlace = null, ?string $joinKey = null): MemberSide
    {
        $method = null;
        $button = 'Register';
        $quoted = null;
        $choices = null;
        if ($paid) {
            $saved = $this->savedMethod();
            if ($saved instanceof ShownRefusal) {
                return self::side(MemberSide::MISSING, $key, $closing, $refusal, $done, $saved->message);
            }
            if ($walkInAmount === null) {
                $choices = $choosing === null ? null : $this->kept($event, $people, $codeRefusal, $donationRefusal, $levelsSent);
                $quoted = $choices === null ? $this->quoted($event, $people, levelsSent: $levelsSent) : $choices['quoted'];
            }
            if ($quoted instanceof ShownRefusal && $walkInParty) {
                return self::side(MemberSide::REGISTER, $key, $closing, $refusal, $done, button: 'Register and pay', who: $who, toSign: $toSign, paid: true, payChoice: $this->payChoice($event, true), adultsSign: $adultsSign);
            }
            if ($quoted instanceof ShownRefusal) {
                return self::side(MemberSide::MISSING, $key, $closing, $refusal, $done, $quoted->message);
            }
            $method = $saved === null ? null : self::methodWords($saved);
            $button = 'Register and pay '.($walkInAmount !== null ? MoneyAmount::shown($walkInAmount->amount, $walkInAmount->currency) : $quoted['words']);
        }
        $quotedDue = $quoted['due'] ?? null;
        $party = $people ?? [];
        $code = null;
        $donation = null;
        if ($choices !== null) {
            $code = new DiscountCodePart(
                $this->urls->route('events.discountCode', ['eventId' => $event->id], false),
                $choices['code'] !== null,
                $this->keys->forForm($choosing, MemberSide::CODE_FORM),
                $choices['codeRefusal'],
            );
            $offered = $this->donations->choices();
            $donation = $offered === [] ? null : new DonationLinePart(
                $this->urls->route('events.donation', ['eventId' => $event->id], false),
                $offered,
                $choices['donation']['priceId'] ?? null,
                $choices['donation'] !== null,
                $this->keys->forForm($choosing, MemberSide::DONATION_FORM),
                $choices['donationRefusal'],
                $party === [] ? [] : ['whoAsked' => '1', 'who' => $party],
            );
        }
        if ($choices === null) {
            // Neither the code nor the donation is drawn, so neither is kept: a press never sends a choice the person was not shown.
            $this->choices->forget($event->id);
        }
        // A discount that applies by itself, as for a person with an affiliation, is named where no code is kept, and the
        // lines under the price say what it took off (PAY-17, MEM-23).
        $byItself = is_array($quoted) && ($choices === null || $choices['code'] === null) ? self::byItself($quoted['quote']) : null;
        $lines = ($choices !== null && ($choices['code'] !== null || $choices['donation'] !== null)) || $byItself !== null ? ($quoted['quote'] ?? null) : null;

        return self::side(MemberSide::REGISTER, $key, $closing, $refusal, $done, method: $method, button: $button, who: $who, toSign: $toSign, paid: $paid,
            waitlistWords: $waitlistEntryId === null ? null : ($waitlistPlace?->pricingLevel !== null ? WaitlistWords::place($waitlistPlace, $this->organization->zone(), \DateTimeImmutable::createFromInterface($this->clock->now())) : WaitlistWords::OPEN), waitlistEntryId: $waitlistEntryId, waitlistEntryTag: $waitlistEntryTag, walkInAmount: $walkInAmount === null ? null : WalkInCodes::shownAs($walkInAmount),
            walkInCredit: $walkInCredit ?? ($quoted['credit'] ?? null), shown: $quotedDue === null ? null : AmountShown::field($quotedDue), shownFor: implode(',', $party),
            code: $code, donation: $donation, quote: $lines, party: $party, payChoice: $paid ? $this->payChoice($event, true) : PaymentChoice::none(),
            adultsSign: $adultsSign, askDateOfBirth: $askDateOfBirth, joinKey: $joinKey, priceNote: $byItself);
    }

    /**
     * The words of the discount that applied by itself to a quote with no code typed, as a person with an affiliation
     * is given: its first line's first discount; null where nothing came off.
     *
     * @param  ?PricingQuoteWithCredit  $quote  The quote; null for none.
     */
    private static function byItself(?PricingQuoteWithCredit $quote): ?string
    {
        foreach ($quote === null ? [] : $quote->lines as $line) {
            foreach ($line->adjustments as $adjustment) {
                if ($adjustment->amount->amount < 0) {
                    return $adjustment->reason;
                }
            }
        }

        return null;
    }

    /**
     * The ways to pay for the seats, as the event says their checkout asks ({@see EventPaymentChoice}).
     * Drawn under the choice of the card, whose own legend is "Pay with", they carry a legend of their own
     * ({@see MemberSide::PLUGIN_LEGEND}).
     *
     * @param  CalendarEvent  $event  The event.
     * @param  bool  $anotherCard  Whether it is drawn under the choice of the card, shown while "Another card" is chosen.
     */
    private function payChoice(CalendarEvent $event, bool $anotherCard): PaymentChoice
    {
        $choice = EventPaymentChoice::of($this->starts->offered($this->api), $event, $anotherCard ? 'method:'.MemberSide::ANOTHER : null);

        return $anotherCard ? new PaymentChoice(array_map(static fn (array $set): array => [...$set, 'legend' => MemberSide::PLUGIN_LEGEND], $choice->sets)) : $choice;
    }

    /**
     * What is kept of the panel's discount code and donation for the event, quoted with the seats: where
     * the quote refuses a code kept, it is forgotten with the server's words for its field and the side
     * quoted again without it; where it then refuses with a donation kept, so is the donation.
     *
     * @param  CalendarEvent  $event  The event.
     * @param  ?list<string>  $people  Whom the seats are for; null for the person alone.
     * @param  ?ShownRefusal  $codeRefusal  The refusal of the last press of the code.
     * @param  ?ShownRefusal  $donationRefusal  The refusal of the last press of the donation line.
     * @param  array<array-key, mixed>|string|null  $levelsSent  What the last press chose of each person's pricing level, by key; null for none.
     * @return array{quoted: array{words: string, due: ?Money, credit: ?array{0: string, 1: string}, quote: ?PricingQuoteWithCredit}|ShownRefusal, code: ?string, donation: ?array{priceId: string, amount: ?int, currency: ?string}, codeRefusal: ?ShownRefusal, donationRefusal: ?ShownRefusal}
     */
    private function kept(CalendarEvent $event, ?array $people, ?ShownRefusal $codeRefusal, ?ShownRefusal $donationRefusal, mixed $levelsSent = null): array
    {
        $code = $this->choices->code($event->id);
        $donation = $this->choices->donation($event->id);
        $quoted = $this->quoted($event, $people, $code, $donation, $levelsSent);
        if ($quoted instanceof ShownRefusal && $code !== null && in_array($quoted->knownCode(), [RefusalCode::CodeRefused, RefusalCode::OverLimit], true)) {
            $this->choices->forgetCode($event->id);
            [$code, $codeRefusal] = [null, $quoted];
            $quoted = $this->quoted($event, $people, null, $donation, $levelsSent);
        }
        if ($quoted instanceof ShownRefusal && $donation !== null) {
            $this->choices->forgetDonation($event->id);
            [$donation, $donationRefusal] = [null, $quoted];
            $quoted = $this->quoted($event, $people, $code, null, $levelsSent);
        }

        return ['quoted' => $quoted, 'code' => $code, 'donation' => $donation, 'codeRefusal' => $codeRefusal, 'donationRefusal' => $donationRefusal];
    }

    /**
     * How the seat this browser holds at the event stands, where the person paid with a card that is not
     * saved: a charge for it not yet settled, which holds the panel to saying so with no button; its time
     * past with its payment still going through; paid; or, where it ran out, was let go or the server no
     * longer knows it, nothing, and it is forgotten. A seat still held within its time is kept, and is never
     * paid by a later press, which opens a purchase of its own. One paid, or paid and not given with the
     * server's words, is drawn so for a while from its first such draw and then forgotten
     * ({@see HeldPurchases::stillShown()}).
     *
     * @param  string  $eventId  The event.
     * @return string|ShownRefusal|null {@see UNDER_WAY} while its charge is not settled, {@see GOING_THROUGH}
     *                                  past its time, {@see PAID}, the words of one not given with where its
     *                                  money is ({@see RefundWords}), or null.
     */
    private function heldPurchase(string $eventId): string|ShownRefusal|null
    {
        $kept = $this->held->find($eventId);
        if ($kept === null) {
            return null;
        }
        $purchase = $this->pool->readPurchase($kept['purchaseId'], $kept['secret'])->answer();
        if ($purchase instanceof Refusal) {
            $this->held->forget($eventId);

            return null;
        }
        if ($purchase->state === PurchaseState::Open) {
            if ($purchase->paymentUnderWay) {
                return self::UNDER_WAY;
            }

            return $purchase->expiresAt > \DateTimeImmutable::createFromInterface($this->clock->now()) ? null : self::GOING_THROUGH;
        }
        $settled = in_array($purchase->state, [PurchaseState::Completed, PurchaseState::Unfulfilled], true);
        if (! $settled || ! $this->held->stillShown($eventId, $this->clock->now()->getTimestamp())) {
            $this->held->forget($eventId);

            return null;
        }

        if ($purchase->state === PurchaseState::Completed) {
            return self::PAID;
        }
        $refund = RefundWords::of($purchase);
        $reason = $purchase->unfulfilledReason ?? NonmemberSide::UNFULFILLED_WORDS;

        return new ShownRefusal(PurchaseState::Unfulfilled->value, $refund === null ? $reason : $reason.' '.$refund);
    }

    /**
     * The state of a side that may not register: {@see MemberSide::BLOCKED} where what is missing is a
     * block from registering, {@see MemberSide::REFUSED} where it is who the person is, a certification
     * the class's course requires, their age or an event for members, so Register is drawn disabled with
     * the server's words (D312), and {@see MemberSide::MISSING} for anything else.
     *
     * @param  ?CalendarMissing  $missing  What is missing, as the server answers it; null where it says nothing.
     */
    private static function missingState(?CalendarMissing $missing): string
    {
        return match ($missing->code ?? null) {
            RefusalCode::RegistrationBlocked->value => MemberSide::BLOCKED,
            RefusalCode::CertificationRequired->value, RefusalCode::AgeLineExcludes->value, RefusalCode::GuardianNeeded->value, RefusalCode::AudienceExcludes->value => MemberSide::REFUSED,
            default => MemberSide::MISSING,
        };
    }

    /**
     * The side in one state, with the closing line and what the last press left.
     *
     * @param  string  $state  One of MemberSide's states.
     * @param  string  $key  The idempotency key of the side's form; empty where it has none.
     * @param  string  $closing  The closing line.
     * @param  ?ShownRefusal  $refusal  The refusal of the last press.
     * @param  ?string  $done  What the last press did.
     * @param  ?string  $missing  What keeps the person from registering, in the server's words.
     * @param  ?string  $method  The saved card's row.
     * @param  ?string  $button  What the button says.
     * @param  list<array{id: string, name: string, own: bool, disabled: bool, words: ?string}>  $who  Who may attend.
     * @param  ?string  $givenBack  What canceling now gives back.
     * @param  ?string  $registeredLine  When and where, for a person registered.
     * @param  ?string  $registrationId  The person's registration.
     * @param  list<array{documentId: string, title: string, href: string}>  $toSign  Each agreement still to sign, with the page that signs it, coming back here; empty for none offered.
     * @param  bool  $mayCancel  Whether the server says the person may cancel their registration now.
     * @param  bool  $paid  Whether registering has something to pay.
     * @param  list<RegistrationRestsOn>  $restsOn  What their confirmed registration rests on, as `yours` answers it.
     * @param  list<LinkedRegistration>  $linked  Their registrations linked to it, as `yours` answers them.
     * @param  array{linked: list<array{id: string, title: string, day: string, link: string}>, refused: bool}  $linkedCancel  The linked registrations its cancel takes with it.
     * @param  ?string  $waitlistWords  What the waiting list is to them; null for nothing.
     * @param  ?string  $waitlistEntryId  Their place on the waiting list; null for none.
     * @param  ?string  $walkInAmount  The amount drawn from an event walk-in code's read, as the form carries it back; null for none.
     * @param  ?array{0: string, 1: string}  $walkInCredit  The credit that comes off the price, the code's or the quote's, and what is paid, in words; null for none.
     * @param  ?RegistrationNoShow  $noShow  Their registration as a no-show, as `yours` answers it; null for none.
     * @param  ?\DateTimeImmutable  $now  Now, for whether it may still be appealed; null where no no-show is given.
     * @param  ?string  $shown  The amount the quote gave for the card, as the form carries it back ({@see AmountShown}); null for none.
     * @param  string  $shownFor  Whom that amount is for, as the form carries it back: their ids, or nothing for the person alone.
     * @param  ?DiscountCodePart  $code  The discount code; null where it is not drawn.
     * @param  ?DonationLinePart  $donation  The donation line; null where it is not drawn.
     * @param  ?PricingQuoteWithCredit  $quote  The quote whose lines the side draws; null for the amount alone.
     * @param  list<string>  $party  Whom the quote is for, where the person chose; empty for the person alone.
     * @param  PaymentChoice  $payChoice  The ways to pay offered for the seats' checkout; none where it is not drawn.
     * @param  ?string  $waitlistEntryTag  The version tag of their place on the waiting list; null for none.
     * @param  ?string  $registrationTag  The version tag of their registration, as `yours` gives it; null for none.
     * @param  bool  $adultsSign  Whether the side says that each adult signs their own agreements.
     * @param  bool  $askDateOfBirth  Whether the side asks the person to add their date of birth.
     * @param  ?string  $joinKey  The idempotency key of joining a sold-out pricing level's waiting list; null where none is offered.
     * @param  ?string  $priceNote  The words of a discount that applied by itself, drawn under the price in place of "member price"; null for none.
     */
    private static function side(string $state, string $key, string $closing, ?ShownRefusal $refusal, ?string $done, ?string $missing = null, ?string $method = null, ?string $button = null, array $who = [], ?string $givenBack = null, ?string $registeredLine = null, ?string $registrationId = null, array $toSign = [], bool $mayCancel = false, bool $paid = false, array $restsOn = [], array $linked = [], array $linkedCancel = ['linked' => [], 'refused' => false], ?string $waitlistWords = null, ?string $waitlistEntryId = null, ?string $walkInAmount = null, ?RegistrationNoShow $noShow = null, ?\DateTimeImmutable $now = null, ?array $walkInCredit = null, ?string $shown = null, string $shownFor = '', ?DiscountCodePart $code = null, ?DonationLinePart $donation = null, ?PricingQuoteWithCredit $quote = null, array $party = [], PaymentChoice $payChoice = new PaymentChoice([]), ?string $waitlistEntryTag = null, ?string $registrationTag = null, bool $adultsSign = false, bool $askDateOfBirth = false, ?string $joinKey = null, ?string $priceNote = null): MemberSide
    {
        return new MemberSide($state, $missing, $registrationId, $method, $toSign, $button, $who, $closing, $givenBack, $registeredLine, $refusal, $done, $key, mayCancel: $mayCancel, paid: $paid, restsOn: $restsOn, linked: $linked, linkedCancel: $linkedCancel, waitlistWords: $waitlistWords, waitlistEntryId: $waitlistEntryId, waitlistEntryTag: $waitlistEntryTag, registrationTag: $registrationTag, walkInAmount: $walkInAmount, walkInCredit: $walkInCredit, shown: $shown, shownFor: $shownFor,
            code: $code, donation: $donation, quote: $quote, party: $party, payChoice: $payChoice,
            noShowWords: $noShow === null ? null : AttendanceWords::noShow($noShow), appealOffered: $now !== null && NoShowAppealWords::offered($noShow, $now), appealStatus: NoShowAppealWords::status($noShow),
            adultsSign: $adultsSign, askDateOfBirth: $askDateOfBirth, joinKey: $joinKey, priceNote: $priceNote);
    }

    /**
     * Whether registering has anything to pay: of any level the event offers, the price the server says
     * the person pays, or the materials fee, is more than nothing.
     *
     * @param  CalendarEvent  $event  The event.
     */
    public static function paid(CalendarEvent $event): bool
    {
        foreach (PricingLevelChoices::offered($event) as $level) {
            $price = $event->priceFor === EventPriceFor::Member ? $level->memberPrice : $level->nonmemberPrice;
            $fee = $level->materialsFee;
            if (($price !== null && $price->amount > 0) || ($fee !== null && $fee->amount > 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The people a choice of pricing level is drawn for on the member's side, each by its key and the
     * words that name it (public.events.levelChoice): the person who registers first, as "Me", then each
     * other person the server names who may be ticked, in its order.
     *
     * @param  list<array{id: string, name: string, own: bool, disabled: bool, words: ?string}>  $who  Who may attend ({@see who()}); empty for the person alone.
     * @return list<array{0: string, 1: string}>
     */
    public static function levelPeople(array $who): array
    {
        $people = [[PricingLevelChoices::SELF, 'me']];
        foreach ($who as $coming) {
            if (! $coming['own'] && ! $coming['disabled']) {
                $people[] = [$coming['id'], $coming['name']];
            }
        }

        return $people;
    }

    /**
     * When its first meeting starts; null where it has none.
     *
     * @param  CalendarEvent  $event  The event.
     */
    private static function firstStart(CalendarEvent $event): ?\DateTimeImmutable
    {
        $starts = array_map(static fn (CalendarMeeting $meeting): \DateTimeImmutable => $meeting->startsAt, $event->meetings);

        return $starts === [] ? null : min($starts);
    }

    /**
     * When and where, for a person registered, from the panel's own facts: "Wed 18 November · 6:30 pm to
     * 9:00 pm · Area one".
     *
     * @param  EventPanel  $panel  The panel's words.
     */
    private static function whenAndWhere(EventPanel $panel): ?string
    {
        $parts = [];
        foreach ($panel->facts as $fact) {
            if (in_array($fact['label'], ['When', 'Location'], true)) {
                array_push($parts, ...(is_array($fact['value']) ? $fact['value'] : [$fact['value']]));
            }
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * The person's saved method, the one their payments are charged to.
     *
     * @return PaymentsSavedMethod|ShownRefusal|null Null where they have none; the server's refusal where
     *                                               it could not be read.
     */
    private function savedMethod(): PaymentsSavedMethod|ShownRefusal|null
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return new ShownRefusal(RefusalCode::Unexpected->value, MemberSide::UNKNOWN_WORDS);
        }
        $methods = $this->pool->listPersonPaymentMethods($token->person->id)->answer();
        if ($methods instanceof Refusal) {
            return $this->refusals->forPerson($methods, 'listPersonPaymentMethods');
        }

        return $methods->items[0] ?? null;
    }

    /**
     * A saved method as its row says it: "Visa ending 4242", "Card ending 4242", "Bank account ending 6789".
     *
     * @param  PaymentsSavedMethod  $method  The method.
     */
    public static function methodWords(PaymentsSavedMethod $method): string
    {
        $what = $method->brand !== null && trim($method->brand) !== '' ? ucfirst(trim($method->brand)) : match ($method->type) {
            PaymentMethodType::BankAccount => 'Bank account',
            PaymentMethodType::PaymentAccount => 'Saved account',
            default => 'Card',
        };

        return $method->lastFour === null ? $what : $what.' ending '.$method->lastFour;
    }

    /**
     * What registering costs the person, as the server quotes it ({@see quote()}), as the side draws it.
     *
     * @param  CalendarEvent  $event  The event.
     * @param  ?list<string>  $people  Who is registered: the people ticked, the person among them or not;
     *                                 null for the person alone.
     * @param  ?string  $code  The discount code applied on the panel; null for none.
     * @param  ?array{priceId: string, amount: ?int, currency: ?string}  $donation  The donation chosen on the panel; null for none.
     * @param  array<array-key, mixed>|string|null  $levelsSent  What the last press chose of each person's pricing level, by key; null for none.
     * @return array{words: string, due: ?Money, credit: ?array{0: string, 1: string}, quote: ?PricingQuoteWithCredit}|ShownRefusal
     *                                                                                                                              What the button says ("$60", or "Free"), the amount the card is charged, which the
     *                                                                                                                              form carries back, null where nothing was quoted, the credit that comes off and
     *                                                                                                                              what is paid, in words, null where none comes off, and the quote itself; the
     *                                                                                                                              server's refusal where it would not quote.
     */
    private function quoted(CalendarEvent $event, ?array $people = null, ?string $code = null, ?array $donation = null, mixed $levelsSent = null): array|ShownRefusal
    {
        $quote = $this->quote($event, $people, $code, $donation, $levelsSent);
        if ($quote === null) {
            return ['words' => 'Free', 'due' => null, 'credit' => null, 'quote' => null];
        }
        if ($quote instanceof Refusal) {
            return $this->refusals->forPerson($quote, 'quotePrice');
        }
        $due = $quote->amountDue;
        $credit = $quote->creditApplied->amount > 0 ? [MoneyAmount::shown($quote->creditApplied->amount, $quote->creditApplied->currency), MoneyAmount::shown($due->amount, $due->currency)] : null;

        return ['words' => MoneyAmount::shown($due->amount, $due->currency), 'due' => $due, 'credit' => $credit, 'quote' => $quote];
    }

    /**
     * The server's quote of what registering costs the person: the seat and the materials fee, each
     * where it is more than nothing, for each person registered, priced together as the invoice prices them,
     * with what of their credit comes off and what the card is charged (PAY-32). The server prices each
     * seat for whom it is, the person or another named by `personId`, as registering charges it. People
     * brought along take a seat and are charged nothing, so they are not priced. A discount code applied
     * on the panel is sent as the quote's `code`, and a donation chosen as one more item after the seats,
     * by its price and, for a price with no amount of its own, the amount chosen (PAY-17, PAY-18).
     *
     * @param  CalendarEvent  $event  The event.
     * @param  ?list<string>  $people  Who is registered; null for the person alone.
     * @param  ?string  $code  The discount code; null for none.
     * @param  ?array{priceId: string, amount: ?int, currency: ?string}  $donation  The donation; null for none.
     * @param  array<array-key, mixed>|string|null  $levelsSent  What the form chose of each person's pricing level, by key ({@see PricingLevelChoices::OF_FIELD}); null for none, so each starts on the first not sold out.
     * @return PricingQuoteWithCredit|Refusal|null Null where nothing is to pay, so nothing is quoted.
     */
    public function quote(CalendarEvent $event, ?array $people = null, ?string $code = null, ?array $donation = null, mixed $levelsSent = null): PricingQuoteWithCredit|Refusal|null
    {
        if (PricingLevelChoices::several($event)) {
            return $this->quoteLevels($event, $people, $code, $donation, $levelsSent);
        }
        $level = PricingLevelChoices::first($event);
        $price = $event->priceFor === EventPriceFor::Member ? $level?->memberPrice : $level?->nonmemberPrice;
        $fee = $level?->materialsFee;
        $asks = [];
        // A party's seats may each be at another price, so a seat is asked where either price is above nothing.
        $anyPrice = $people === null ? ($price !== null && $price->amount > 0) : (($level?->memberPrice->amount ?? 0) > 0 || ($level?->nonmemberPrice->amount ?? 0) > 0);
        if ($anyPrice) {
            $asks[] = InvoiceLineType::ClassSeat;
        }
        if ($fee !== null && $fee->amount > 0) {
            $asks[] = InvoiceLineType::MaterialsFee;
        }
        if ($asks === []) {
            return null;
        }
        if ($people === null && count($asks) === 1 && $code === null && $donation === null) {
            return $this->api->quotePrice(new QuotePriceRequest($asks[0], $event->id));
        }
        // The person's own seat names nobody, so it is priced for the caller; another's names them.
        $token = $this->person->token();
        $own = $token instanceof CurrentToken ? $token->person->id : null;
        $items = [];
        foreach ($people ?? [$own] as $id) {
            foreach ($asks as $type) {
                $items[] = new QuotePriceRequestItems($type, $event->id, personId: $id === null || $id === $own ? Omitted::Field : $id);
            }
        }
        if ($donation !== null) {
            $items[] = new QuotePriceRequestItems(InvoiceLineType::Donation, $donation['priceId'],
                amount: $donation['amount'] === null || $donation['currency'] === null ? Omitted::Field : new QuotePriceRequestItemsAmount($donation['amount'], $donation['currency']));
        }

        return $this->api->quotePrice(new QuotePriceRequest(items: $items, code: $code ?? Omitted::Field));
    }

    /**
     * The quote of an event that offers several pricing levels: each person's seat and materials fee at
     * the level chosen for them (EVT-43), where the level has a price or a fee above nothing, as
     * {@see quote()} asks it of one level, with the code and the donation.
     *
     * @param  CalendarEvent  $event  The event.
     * @param  ?list<string>  $people  Who is registered; null for the person alone.
     * @param  ?string  $code  The discount code; null for none.
     * @param  ?array{priceId: string, amount: ?int, currency: ?string}  $donation  The donation; null for none.
     * @param  array<array-key, mixed>|string|null  $levelsSent  What the form sent of each person's level, by key ({@see PricingLevelChoices::OF_FIELD}); null where nothing was sent, so each starts on the first not sold out.
     */
    private function quoteLevels(CalendarEvent $event, ?array $people, ?string $code, ?array $donation, mixed $levelsSent): PricingQuoteWithCredit|Refusal|null
    {
        $token = $this->person->token();
        $own = $token instanceof CurrentToken ? $token->person->id : null;
        $ids = $people ?? [$own];
        $keys = array_map(static fn (?string $id): string => $id === null || $id === $own ? PricingLevelChoices::SELF : $id, $ids);
        $chosen = PricingLevelChoices::chosenFor($event, $levelsSent, $keys);
        $levels = [];
        foreach (PricingLevelChoices::offered($event) as $level) {
            $levels[$level->id] = $level;
        }
        $items = [];
        foreach ($ids as $place => $id) {
            $level = $levels[$chosen[$place] ?? ''] ?? null;
            if ($level === null) {
                continue;
            }
            $person = $id === null || $id === $own ? Omitted::Field : $id;
            if (($level->memberPrice->amount ?? 0) > 0 || ($level->nonmemberPrice->amount ?? 0) > 0) {
                $items[] = new QuotePriceRequestItems(InvoiceLineType::ClassSeat, $event->id, personId: $person, pricingLevelId: $level->id);
            }
            if (($level->materialsFee->amount ?? 0) > 0) {
                $items[] = new QuotePriceRequestItems(InvoiceLineType::MaterialsFee, $event->id, personId: $person, pricingLevelId: $level->id);
            }
        }
        if ($items === []) {
            return null;
        }
        if ($donation !== null) {
            $items[] = new QuotePriceRequestItems(InvoiceLineType::Donation, $donation['priceId'],
                amount: $donation['amount'] === null || $donation['currency'] === null ? Omitted::Field : new QuotePriceRequestItemsAmount($donation['amount'], $donation['currency']));
        }

        return $this->api->quotePrice(new QuotePriceRequest(items: $items, code: $code ?? Omitted::Field));
    }

    /**
     * Whom the last press, drawn back, had ticked of those who may attend ({@see who()}), in the order of
     * that list, so the quote prices everyone it would register; null where nothing was drawn back or
     * nobody was ticked, for the person alone.
     *
     * @param  Request  $request  The page's request, with what the last press left.
     * @param  list<array{id: string, name: string, own: bool, disabled: bool, words: ?string}>  $who  Who may attend.
     * @return ?list<string>
     */
    private static function party(Request $request, array $who): ?array
    {
        $ticked = $request->old('who');

        return is_array($ticked) ? self::chosen($who, $ticked) : null;
    }

    /**
     * Whom a press ticked of those who may attend the event, as its read names them ({@see who()}), in the
     * order of that list; null where nobody who may attend was ticked, for the person alone.
     *
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     * @param  array<array-key, mixed>  $ticked  The ids ticked, as the form sent them.
     * @return ?list<string>
     */
    public function partyOf(CalendarEvent $event, array $ticked): ?array
    {
        return self::chosen($this->who($event->yours->others ?? []), $ticked);
    }

    /**
     * The ids ticked of those who may attend and are not drawn disabled, in the order of the list; null
     * where none is.
     *
     * @param  list<array{id: string, name: string, own: bool, disabled: bool, words: ?string}>  $who  Who may attend.
     * @param  array<array-key, mixed>  $ticked  The ids ticked.
     * @return ?list<string>
     */
    private static function chosen(array $who, array $ticked): ?array
    {
        $party = [];
        foreach ($who as $coming) {
            if (! $coming['disabled'] && in_array($coming['id'], $ticked, true)) {
                $party[] = $coming['id'];
            }
        }

        return $party === [] ? null : $party;
    }

    /**
     * Who may attend: the person first, then each other person the server says they may register, in its
     * order, adults first (`others`, docs/design.md EVT-3, EVT-12). A child says "Under 18", or "Under 18.
     * Comes with a guardian." where the event takes them only with one, and keeps the tick; anyone else the
     * server says cannot be registered now is drawn disabled with the server's words. Empty where the
     * server names nobody, for the person alone.
     *
     * @param  list<CalendarOther>  $others  The other people, as the server answers them.
     * @return list<array{id: string, name: string, own: bool, disabled: bool, words: ?string}>
     */
    private function who(array $others): array
    {
        $record = $this->person->record();
        if ($others === [] || ! $record instanceof Person) {
            return [];
        }
        $who = [['id' => $record->id, 'name' => $record->displayName, 'own' => true, 'disabled' => false, 'words' => null]];
        foreach ($others as $other) {
            $withGuardian = ($other->missing->code ?? null) === RefusalCode::GuardianNeeded->value;
            $disabled = ! $other->mayRegister && ! $withGuardian;
            $who[] = [
                'id' => $other->person->id,
                'name' => $other->person->name,
                'own' => false,
                'disabled' => $disabled,
                'words' => $disabled ? ($other->missing->words ?? self::CANNOT_THEM) : ($other->under18 ? ($withGuardian ? MemberSide::WITH_GUARDIAN : MemberSide::UNDER_18) : null),
            ];
        }

        return $who;
    }

    /**
     * Whether the side says that each adult signs their own agreements: the people named hold an adult
     * and the event asks something to be signed (docs/design.md AGR-5).
     *
     * @param  CalendarEvent  $event  The event.
     * @param  list<CalendarOther>  $others  The other people the server names.
     */
    private static function adultsSign(CalendarEvent $event, array $others): bool
    {
        return ($event->agreements ?? []) !== [] && array_any($others, static fn (CalendarOther $other): bool => ! $other->under18);
    }

    /**
     * Whether the side asks the person to add their date of birth to register others: the server names
     * nobody else they may register, they are on a family account, and their record has no date of birth
     * (docs/design.md PRM-15).
     *
     * @param  list<CalendarOther>  $others  The other people the server names.
     */
    private function asksDateOfBirth(array $others): bool
    {
        if ($others !== []) {
            return false;
        }
        $token = $this->person->token();
        $record = $this->person->record();

        return $token instanceof CurrentToken && $token->onFamilyAccount && $record instanceof Person && $record->dateOfBirth === null;
    }
}
