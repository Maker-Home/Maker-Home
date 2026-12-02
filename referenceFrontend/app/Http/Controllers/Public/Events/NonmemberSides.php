<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\AgeLine;
use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\Money;
use App\ApiClient\PricingQuoteLine;
use App\ApiClient\Purchase;
use App\ApiClient\PurchaseAgreement;
use App\ApiClient\PurchaseState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\ChallengePages;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\PaymentChoice;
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
use App\Support\Payments\ShownChallenge;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Reads what the nonmember's side of an event's panel draws for a visitor ({@see NonmemberSide}), from
 * the event as readEvent answered it and, where this browser holds seats at the event
 * ({@see HeldPurchases}), from the purchase as readPurchase answers it. Every fact is the server's:
 *
 * - **The form:** what the event asks of a person who registers without signing in, `dateOfBirthAsked`,
 *   and whether children may come, which its age lines say: some band under 18 that may come at all.
 *   Nothing of a child is drawn until "Add a child" is pressed; the date of birth is then asked of the
 *   parent too, since a guardian is an adult.
 * - **The held seats:** how many, until when (`expiresAt`, in the organization's time), each agreement
 *   the purchase asks, for whom and whether it is signed, the total it was priced at, and each line a
 *   rule changed with its adjustments, and a donation added. While no payment is under way, the donation line
 *   under the code (PAY-18), where a donation is offered, and the discount code, applied or not
 *   as `discountCodeApplied` says, with the refusal of its last press beside it; where it is not drawn,
 *   or the seats are no longer held, that refusal is drawn at the top of the side.
 * - **How it stands:** an open purchase whose time is past is one whose payment is still going through; a
 *   completed one is the confirmation, and one paid and not given says the server's words, each drawn so
 *   for a while and then forgotten ({@see HeldPurchases::stillShown()}); one that ran out or was let go is
 *   forgotten and the form drawn again, saying so where it ran out.
 * - **The address:** the held step shows back the email address typed, where the confirmation goes.
 * - **The waiting list:** where the event's seats say its waiting list is open (`seats.waitlistOpen`),
 *   the form joins it in place of registering (EVT-31).
 * - **An event walk-in** (EVT-40): for a person an instructor lets in with a code, the form registers
 *   whatever the waiting list says, and brings no guest; it offers "Add a child" and its rows as without a
 *   code, and the held step shows the total before Pay. Whether there is something to pay is the code's
 *   read's own amount ({@see WalkInCodes::amount()}). Where the page is drawn from the event's short form,
 *   which says neither its price nor whether a date of birth is asked, the date of birth is asked and the
 *   button goes on to payment, and the server decides both.
 */
final readonly class NonmemberSides
{
    /** The age from which a person is an adult, below which they come as a child. */
    private const int ADULT = 18;

    /** How a time of day is written on the side. */
    private const string TIME = 'g:i a';

    /** The words for a child by their place, where a purchase registers more than one. */
    private const array ORDINALS = [1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth', 5 => 'fifth', 6 => 'sixth', 7 => 'seventh', 8 => 'eighth'];

    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  The seats this browser holds.
     * @param  RefusalsForPeople  $refusals  A refusal as the side shows it.
     * @param  IdempotencyKeys  $keys  The keys of the side's forms.
     * @param  OrganizationTime  $organization  The organization's time zone.
     * @param  ClockInterface  $clock  Now, for whether the hold's time is past.
     * @param  UrlGenerator  $urls  The page that signs an agreement.
     * @param  DonationLine  $donations  The donations the held step offers.
     * @param  CheckoutStarts  $starts  The ways to pay the first step's button and the held step's Pay offer.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private UrlGenerator $urls,
        private DonationLine $donations,
        private CheckoutStarts $starts,
    ) {}

    /**
     * The side for a visitor.
     *
     * @param  Request  $request  The page's request, with what the last press left.
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     * @param  FormFaults  $faults  What the last press left: its refusal, or what it did.
     * @param  bool  $walkIn  Whether an event walk-in code is kept for the event.
     * @param  ?Money  $walkInAmount  What registering with that code costs, as its read says; null where it
     *                                says nothing, or none is kept.
     */
    public function of(Request $request, CalendarEvent $event, FormFaults $faults, bool $walkIn = false, ?Money $walkInAmount = null): NonmemberSide
    {
        $paid = $walkIn && $walkInAmount !== null ? $walkInAmount->amount > 0 : self::paid($event);
        $closing = $event->terms === null ? '' : TermsWords::closingLine($event->terms, self::firstStart($event), $paid);
        $codeRefusal = $faults->refusalFor(NonmemberSide::CODE_FORM);
        $donationRefusal = $faults->refusalFor(NonmemberSide::DONATION_FORM);
        $held = $faults->refusalFor(NonmemberSide::START_FORM) ?? $faults->refusalFor(NonmemberSide::HELD_FORM) ?? $faults->refusalFor(NonmemberSide::WAITLIST_FORM);
        $refusal = $held ?? $codeRefusal ?? $donationRefusal;
        $kept = $this->held->find($event->id);
        if ($kept === null) {
            return $this->form($request, $event, $closing, $refusal, $faults->done, walkIn: $walkIn, walkInAmount: $walkInAmount);
        }
        $purchase = $this->api->readPurchase($kept['purchaseId'], $kept['secret']);
        if ($purchase instanceof Refusal) {
            $shown = $this->refusals->forPerson($purchase, 'readPurchase');
            if ($shown->knownCode() === RefusalCode::NotFound) {
                $this->held->forget($event->id);

                return $this->form($request, $event, $closing, $refusal, $faults->done, walkIn: $walkIn, walkInAmount: $walkInAmount);
            }

            return new NonmemberSide(NonmemberSide::UNKNOWN, $closing, $shown, null);
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        $settled = in_array($purchase->state, [PurchaseState::Completed, PurchaseState::Unfulfilled], true);
        if ($settled && ! $this->held->stillShown($event->id, $now->getTimestamp())) {
            return $this->form($request, $event, $closing, $refusal, $faults->done, walkIn: $walkIn, walkInAmount: $walkInAmount);
        }

        return match ($purchase->state) {
            PurchaseState::Open => $purchase->expiresAt > $now
                ? $this->heldStep($request, $event, $purchase, $kept['email'], $closing, $held, $codeRefusal, $faults->done, $donationRefusal)
                : new NonmemberSide(NonmemberSide::PAYING, $closing, $refusal, null, purchaseId: $purchase->id),
            PurchaseState::Completed => new NonmemberSide(NonmemberSide::DONE, $closing, null, null, purchaseId: $purchase->id, email: $kept['email']),
            PurchaseState::Unfulfilled => new NonmemberSide(NonmemberSide::UNFULFILLED, $closing, null, null, purchaseId: $purchase->id, reason: $purchase->unfulfilledReason, refund: RefundWords::of($purchase)),
            PurchaseState::Expired => $this->ended($event, $this->form($request, $event, $closing, $refusal, $faults->done, NonmemberSide::RAN_OUT, $walkIn, $walkInAmount)),
            default => $this->ended($event, $this->form($request, $event, $closing, $refusal, $faults->done, walkIn: $walkIn, walkInAmount: $walkInAmount)),
        };
    }

    /**
     * Forget the purchase of an event, which is over, and give the side.
     *
     * @param  CalendarEvent  $event  The event.
     * @param  NonmemberSide  $side  The side to draw.
     */
    private function ended(CalendarEvent $event, NonmemberSide $side): NonmemberSide
    {
        $this->held->forget($event->id);

        return $side;
    }

    /**
     * The form, for exactly what the event asks, with the form that joins a sold-out level's waiting list
     * under it where the event waits by level; or, where the event's waiting list is open, the form that
     * joins it, with that the event is full where its seats stand full.
     *
     * @param  Request  $request  The page's request.
     * @param  CalendarEvent  $event  The event.
     * @param  string  $closing  The closing line.
     * @param  ?ShownRefusal  $refusal  The refusal of the last press.
     * @param  ?string  $done  What the last press did.
     * @param  ?string  $notice  One sentence above the form; null for none.
     * @param  bool  $walkIn  Whether an event walk-in code is kept for the event: the form registers the buyer and the children they add, and no guest.
     * @param  ?Money  $walkInAmount  What registering with that code costs, as its read says; null where it says nothing.
     */
    private function form(Request $request, CalendarEvent $event, string $closing, ?ShownRefusal $refusal, ?string $done, ?string $notice = null, bool $walkIn = false, ?Money $walkInAmount = null): NonmemberSide
    {
        if ($walkIn) {
            return new NonmemberSide(
                NonmemberSide::FORM, $closing, $refusal, $done, $notice,
                key: $this->keys->forForm($request, NonmemberSide::START_FORM),
                asksDateOfBirth: $event->dateOfBirthAsked ?? true,
                takesChildren: self::takesChildren($event),
                childRows: self::takesChildren($event) ? self::childRows($request) : 0,
                attends: self::attends($request),
                paid: $paid = $walkInAmount !== null ? $walkInAmount->amount > 0 : $event->pricingLevels === null || self::paid($event),
                challenge: $this->challenge($request, $paid),
                payChoice: $paid ? EventPaymentChoice::of($this->starts->offered($this->api), $event) : PaymentChoice::none(),
            );
        }
        if ($event->seats->waitlistOpen ?? false) {
            return new NonmemberSide(NonmemberSide::WAITLIST, $closing, $refusal, $done, WaitlistWords::full($event), key: $this->keys->forForm($request, NonmemberSide::WAITLIST_FORM));
        }

        return new NonmemberSide(
            NonmemberSide::FORM, $closing, $refusal, $done, $notice,
            key: $this->keys->forForm($request, NonmemberSide::START_FORM),
            asksDateOfBirth: $event->dateOfBirthAsked === true,
            takesChildren: self::takesChildren($event),
            childRows: self::takesChildren($event) ? self::childRows($request) : 0,
            attends: self::attends($request),
            paid: self::paid($event),
            challenge: $this->challenge($request, self::paid($event)),
            payChoice: self::paid($event) ? EventPaymentChoice::of($this->starts->offered($this->api), $event) : PaymentChoice::none(),
            joinKey: PricingLevelChoices::waitable($event) === [] ? null : $this->keys->forForm($request, NonmemberSide::WAITLIST_FORM),
        );
    }

    /**
     * The held step.
     *
     * @param  Request  $request  The page's request.
     * @param  CalendarEvent  $event  The event.
     * @param  Purchase  $purchase  The purchase, open and within its time.
     * @param  ?string  $email  The email address typed, which the confirmation goes to.
     * @param  string  $closing  The closing line.
     * @param  ?ShownRefusal  $refusal  The refusal of the last press of the step's other forms.
     * @param  ?ShownRefusal  $codeRefusal  The refusal of the last press of the discount code.
     * @param  ?string  $done  What the last press did.
     * @param  ?ShownRefusal  $donationRefusal  The refusal of the last press of the donation line.
     */
    private function heldStep(Request $request, CalendarEvent $event, Purchase $purchase, ?string $email, string $closing, ?ShownRefusal $refusal, ?ShownRefusal $codeRefusal, ?string $done, ?ShownRefusal $donationRefusal = null): NonmemberSide
    {
        $total = $purchase->price->total;
        $until = $purchase->expiresAt->setTimezone($this->organization->zone())->format(self::TIME);
        $code = $purchase->paymentUnderWay ? null : new DiscountCodePart(
            $this->urls->route('events.purchaseDiscountCode', ['eventId' => $event->id, 'purchaseId' => $purchase->id], false),
            $purchase->discountCodeApplied,
            $this->keys->forForm($request, NonmemberSide::CODE_FORM),
            $codeRefusal,
            DiscountCodeWords::doneOf($done),
        );
        $offered = $code === null ? [] : $this->donations->choices();
        $donation = $offered === [] ? null : new DonationLinePart(
            $this->urls->route('events.purchaseDonation', ['eventId' => $event->id, 'purchaseId' => $purchase->id], false),
            $offered,
            null,
            DonationLine::given($purchase->price->lines),
            $this->keys->forForm($request, NonmemberSide::DONATION_FORM),
            $donationRefusal,
        );

        return new NonmemberSide(
            NonmemberSide::HELD, $closing, $refusal ?? ($code === null ? $codeRefusal : null) ?? ($donation === null ? $donationRefusal : null), $code?->done === null ? $done : null,
            key: $this->keys->forForm($request, NonmemberSide::HELD_FORM),
            paid: $total->amount > 0,
            purchaseId: $purchase->id,
            seats: $purchase->quantity,
            heldUntil: 'Until '.$until.'. After that it is released for someone else.',
            agreements: array_map(fn (PurchaseAgreement $agreement): array => [
                'label' => $agreement->title.', '.self::forWhomAmong($agreement->attendee, $purchase->agreements),
                'href' => $this->urls->route('events.purchaseAgreement', [
                    'eventId' => $event->id, 'purchaseId' => $purchase->id, 'documentId' => $agreement->documentId,
                    'versionNumber' => $agreement->versionNumber, 'attendee' => $agreement->attendee,
                ], false),
                'signed' => $agreement->signed,
                'required' => $agreement->required,
                'guardianSigns' => $agreement->guardianSigns,
                'title' => $agreement->title,
            ], $purchase->agreements),
            total: $total->amount > 0 ? MoneyAmount::shown($total->amount, $total->currency) : 'Free',
            email: $email,
            lines: array_values(array_filter($purchase->price->lines, static fn (PricingQuoteLine $line): bool => $line->adjustments !== [] || DonationLine::isDonation($line))),
            code: $code,
            donation: $donation,
            shown: AmountShown::field($purchase->amountDue),
            challenge: $this->challenge($request, $total->amount > 0),
            etag: $purchase->etag,
            payChoice: $total->amount > 0 && ! self::mustSign($purchase) ? $this->starts->offered($this->api)->choice($purchase->checkoutUse, $purchase->savesMethod) : PaymentChoice::none(),
        );
    }

    /**
     * Whether an agreement the purchase must have signed is not signed yet, which holds Pay back
     * ({@see NonmemberSide::mustSign()}), so its ways to pay are read only where Pay is drawn.
     *
     * @param  Purchase  $purchase  The purchase held.
     */
    private static function mustSign(Purchase $purchase): bool
    {
        foreach ($purchase->agreements as $agreement) {
            if ($agreement->required && ! $agreement->signed) {
                return true;
            }
        }

        return false;
    }

    /**
     * The check the side's form draws, where it pays and public checkout asks one of this visitor; null
     * otherwise. How public checkout stands is read only where the form pays and the organization's answer
     * says a check is asked ({@see ChallengePages::asked()}).
     *
     * @param  Request  $request  The page's request, which the check's host is allowed on.
     * @param  bool  $pays  Whether the side's form pays.
     */
    private function challenge(Request $request, bool $pays): ?ShownChallenge
    {
        return $pays && ChallengePages::asked($this->organization->organization()) ? ChallengePages::shown($request, $this->api->readCheckoutState()) : null;
    }

    /**
     * For whom an agreement of a purchase is signed, among those it asks: the buyer, or one of the children
     * whose agreements it asks, by their place among them. A purchase asks nothing of another adult a member
     * registers (docs/design.md AGR-5), so an adult among the people registered takes no place.
     *
     * @param  int  $attendee  The attendee, as the purchase numbers them.
     * @param  list<PurchaseAgreement>  $agreements  Every agreement the purchase asks.
     */
    public static function forWhomAmong(int $attendee, array $agreements): string
    {
        $children = array_values(array_unique(array_filter(array_map(static fn (PurchaseAgreement $agreement): int => $agreement->attendee, $agreements), static fn (int $one): bool => $one > 0)));
        sort($children);
        $place = array_search($attendee, $children, true);

        return self::forWhom($attendee === 0 || $place === false ? $attendee : $place + 1, count($children));
    }

    /**
     * For whom an agreement is signed: the buyer, or one of the children they register, by their place.
     *
     * @param  int  $attendee  The attendee, 0 for the buyer and 1 on for each child in the order sent.
     * @param  int  $children  How many children the purchase registers.
     */
    public static function forWhom(int $attendee, int $children): string
    {
        if ($attendee === 0) {
            return 'for you';
        }
        if ($children <= 1) {
            return 'for your child';
        }

        return 'for your '.(self::ORDINALS[$attendee] ?? (string) $attendee).' child';
    }

    /**
     * Whether children may come: some band of the event's age lines under 18 may come at all.
     *
     * @param  CalendarEvent  $event  The event.
     */
    public static function takesChildren(CalendarEvent $event): bool
    {
        foreach ($event->whoCanCome->ageLines as $line) {
            if ($line->fromAge < self::ADULT && $line->line !== AgeLine::NotAtAll) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many rows for children the form draws: what the last press asked, from none to the most a
     * registration brings. None until "Add a child" is pressed.
     *
     * @param  Request  $request  The page's request, whose old input carries the rows asked.
     */
    public static function childRows(Request $request): int
    {
        $asked = $request->old(StartEventPurchase::ROWS_FIELD);

        return max(0, min(NonmemberSide::MOST_CHILDREN, is_numeric($asked) ? (int) $asked : 0));
    }

    /**
     * Whether the tick that the buyer attends too is ticked: as the last press left it where it drew
     * children, and ticked otherwise.
     *
     * @param  Request  $request  The page's request, whose old input carries the last press.
     */
    private static function attends(Request $request): bool
    {
        $rows = $request->old(StartEventPurchase::ROWS_FIELD);
        if (! is_numeric($rows) || (int) $rows < 1) {
            return true;
        }

        return $request->old(StartEventPurchase::ATTENDS_FIELD) === '1';
    }

    /**
     * Whether a nonmember has anything to pay: of any pricing level the event offers, the nonmember's
     * price or the materials fee is more than nothing.
     *
     * @param  CalendarEvent  $event  The event.
     */
    public static function paid(CalendarEvent $event): bool
    {
        foreach (PricingLevelChoices::offered($event) as $level) {
            if (($level->nonmemberPrice !== null && $level->nonmemberPrice->amount > 0) || ($level->materialsFee !== null && $level->materialsFee->amount > 0)) {
                return true;
            }
        }

        return false;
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
}
