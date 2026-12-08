<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\Donations\DonationOffers;
use App\Contracts\HookAnnouncer;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventPriceFor;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Pricing\ClaimingOrderType;
use App\Enums\Registrations\RegistrationLink;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Models\Events\Event;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Hooks\OutboxHookAnnouncer;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\PaymentReports\RefundOrderedByColumn;
use App\Services\PaymentReports\RefundOrders;
use App\Services\Payments\Charger;
use App\Services\Pricing\DiscountCodeRule;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\EventGround\RegistrationTerms;
use App\Support\Events\GuestRule;
use App\Support\Events\PricingLevelFacts;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PaidLine;
use App\Support\Ledger\PayerNoLongerStands;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\ShownTotal;
use App\Support\Memberships\Money;
use App\Support\Money\Allocation;
use App\Support\Money\Rounding;
use App\Support\Payments\ChargeOrder;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Refusal;
use App\Support\Registrations\ClassSeat;
use App\Support\Registrations\LinkedSeat;
use App\Support\Registrations\MaterialsFeeKept;
use App\Support\Registrations\RegistrationAsk;
use App\Support\Registrations\RegistrationCanceled;
use App\Support\Registrations\RegistrationRefused;
use App\Support\Registrations\RegistrationsMade;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * Registrations for events (docs/design.md EVT-3, EVT-6, EVT-7, AGE-6, PAY-16; proposals N1, N2, N4 to N7
 * of the plan): the one place a registration is made, confirmed, canceled, and undone when its payment
 * did not go through. Who may do each is the permission function's and the operation's; each change is
 * audited.
 *
 * Registering locks the event's row, so two calls that want its last seat take turns: the checks of
 * proposal N5 run under that lock, the seat is taken the moment the registration is written, and the
 * invoice is raised and the charge of the registrar's saved method ordered in the same transaction, so of
 * two people wanting the last seat one holds it and the other is refused before any invoice. The ledger's
 * and the charger's payer lock come after, the order every path keeps. One registration for a person and
 * an event that is not canceled is held by the database as well. Before the checks, each open purchase of
 * seats there that would seat a person registered is canceled, after the event and in the order placing
 * locks them, or the call is refused while a charge for one is not settled. Registering with nothing to pay confirms
 * at once; otherwise the payment of every line of a registration confirms it. A charge that fails or is
 * dropped cancels the registrations it was for, frees their seats and voids their lines, and the person
 * is told; a charge not yet settled fails nothing, and its seats stay taken. A cancel gives back what the
 * event's terms give, through the refunds part, ordered and confirmed by whoever cancels, with no admin
 * and no reauthentication. Anything refused part way undoes the whole call ({@see RegistrationRefused}),
 * except a refused refund of the event's own cancel, which undoes the refund alone and leaves the money
 * for the treasurer (EVT-8).
 *
 * A person let in at the door registers with an event walk-in code (EVT-40), for themselves and the
 * people they register with them, as any registration seats them, and never with a guest: under the
 * event's lock, once their own open purchases there are let go, the code must still be open, and the
 * checks are asked of each person with what it lifts. Each registration names its code, and is confirmed
 * as any is: at once where nothing is paid, otherwise when its charge is paid. A charge that fails cancels it as any,
 * and the code is open again for what is left of its time.
 *
 * A person's own registration may carry a discount code and a donation (PAY-17, PAY-18). The code is sent
 * with the call's lines to the one price quote, as a purchase's is, so it takes its share off every seat and
 * materials fee by the rule already built, and the donation is one more line after them, which no code takes
 * anything off. The code's use is claimed for the order of the call's first registration whose own lines
 * are charged, or its first where none is ({@see claimingOrderOf()}), in the transaction
 * that orders the charge, after the invoice is raised and before the charge, under the code's lock, so of
 * two calls wanting its last use one is refused `codeRefused` and nothing of it is written or charged. The
 * claim counts while that registration is confirmed or awaits its charge ({@see claimingLive()}): a charge
 * that fails frees the use, and a confirmed registration canceled later keeps it. A registration whose own
 * lines cost nothing is confirmed at once, though a donation beside it is charged; a charge that fails
 * voids what is owed of its donation lines, so nothing is owed.
 */
final readonly class Registrations
{
    /** The beginning of the origin key of a registration's invoice and charge, unique across the parts. */
    public const string ORIGIN_KEY_PREFIX = 'eventRegistration:';

    /** The field of the amount the caller was shown, named by the refusal of a call that must send it. */
    private const string EXPECTED_TOTAL = 'expectedTotal';

    /**
     * The refusals of a refund of a person's own cancel that make its share credit, since the money cannot
     * go back to the method that paid: a payment made outside, a plugin that is gone or off, and a company
     * that gives back only the whole. Every other refusal refuses the cancel.
     *
     * @var list<RefusalCode>
     */
    public const array CREDITED_REFUSALS = [RefusalCode::NotRefundableHere, RefusalCode::PluginNotOffered, RefusalCode::PartRefundNotOffered];

    /** Why a registration an import brought is given at no charge here, as an admin and the person read it. */
    public const string BROUGHT_REASON = 'Registered in the old member system, and paid or owed there.';

    /** Why a registration an import brought was canceled, where the source canceled it. */
    public const string BROUGHT_CANCEL_REASON = 'Canceled in the old member system.';

    /** The most characters of an event's title a line or a charge repeats. */
    private const int TITLE_LENGTH = 150;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  RegistrationChecks  $checks  The checks of registering.
     * @param  RegistrationReader  $reader  The registrations as they stand.
     * @param  EventBook  $events  An event's meetings.
     * @param  RegistrationTermsReader  $terms  The terms that hold for a registration, for canceling it.
     * @param  EventPurchases  $purchases  Lets go the open purchases of seats of the people registered.
     * @param  PriceQuotes  $quotes  Prices the lines.
     * @param  Ledger  $ledger  Raises the invoice, and voids its lines when it is undone or canceled.
     * @param  LedgerReader  $ledgerReader  The lines of an invoice, and what each owes.
     * @param  Charger  $charger  Orders the charge.
     * @param  RefundOrders  $refunds  Orders and confirms what a cancel gives back.
     * @param  HookAnnouncer  $hooks  Announces a registration confirmed or canceled.
     * @param  Dispatcher  $jobs  Pushes the notices.
     * @param  MembershipDays  $days  Today, and the moment now.
     * @param  LoggerInterface  $log  The log.
     * @param  WaitlistReader  $waitlist  The offer a registrar holds.
     * @param  Waitlists  $waitlists  Ends the place whose offered seat registering takes.
     * @param  WaitlistOpenings  $openings  Whether a seat open is for the people waiting alone.
     * @param  CertificationsOnTheWay  $onItsWay  What rests on a registration, and whether one is taken with a certification on its way.
     * @param  OnItsWayAnswers  $onItsWayAnswers  What rests on a registration, as a refusal carries it.
     * @param  EventWalkInCodes  $walkInCodes  Whether an event walk-in code still lets a person in.
     * @param  RegistrationFullRefundColumn  $fullRefundColumn  Whether a registration keeps the moment its full refund ran to when it was canceled yet.
     * @param  RefundOrderedByColumn  $orderedByColumn  Whether a refund order may name nobody as its orderer yet.
     * @param  KeyColumns  $keyColumns  Writes who did it, the integration key's column once it is there.
     * @param  DiscountRedemptions  $redemptions  Claims the use of a discount code.
     * @param  DonationOffers  $donations  The thing to bill for a donation.
     * @param  ActorContext  $actors  Who acts, since only an import run brings a registration.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RegistrationChecks $checks,
        private RegistrationReader $reader,
        private EventBook $events,
        private RegistrationTermsReader $terms,
        private EventPurchases $purchases,
        private PriceQuotes $quotes,
        private Ledger $ledger,
        private LedgerReader $ledgerReader,
        private Charger $charger,
        private RefundOrders $refunds,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private MembershipDays $days,
        private LoggerInterface $log,
        private WaitlistReader $waitlist,
        private Waitlists $waitlists,
        private WaitlistOpenings $openings,
        private CertificationsOnTheWay $onItsWay,
        private OnItsWayAnswers $onItsWayAnswers,
        private EventWalkInCodes $walkInCodes,
        private RegistrationFullRefundColumn $fullRefundColumn,
        private RefundOrderedByColumn $orderedByColumn,
        private KeyColumns $keyColumns,
        private DiscountRedemptions $redemptions,
        private DonationOffers $donations,
        private ActorContext $actors,
    ) {}

    /**
     * Register people for an event: a registration for each, its seat taken at once, and, where there is
     * something to pay, one invoice with a line for each seat and each materials fee, its charge ordered to
     * the registrar's saved method; an admin's registration is given at no charge or leaves its invoice to
     * pay, and charges nobody.
     *
     * @param  RegistrationAsk  $ask  The call.
     * @return RegistrationsMade|Refusal A refusal: `malformed` for a guest with an event walk-in code; what {@see RegistrationChecks::firstRefusal()} refuses, in
     *                                   its order, after `paymentUnderWay` while a charge for an
     *                                   open purchase of seats for one of the people is not settled and
     *                                   `walkInCodeRefused` for a code that no longer lets them in;
     *                                   what the price quote, the ledger or the charger
     *                                   refuses, `noSavedMethod` among them; `codeRefused` for a
     *                                   discount code that cannot be used, or whose last use another
     *                                   order took; what the donation's offer refuses, its fields
     *                                   named under `donation`. Nothing is written where it
     *                                   refuses. Whether anyone has signed what it asks holds it back in
     *                                   nothing: that is signed on its own.
     */
    public function register(RegistrationAsk $ask): RegistrationsMade|Refusal
    {
        try {
            return $this->connections->connection()->transaction(fn (): RegistrationsMade => $this->registering($ask));
        } catch (RegistrationRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Confirm the registration a line paid in full belongs to, where every line of it is now paid. Run by
     * the ledger's handler, inside the payment's transaction; it writes rows, announces and pushes, and
     * never refuses. A registration canceled or confirmed already is left as it is.
     *
     * @param  PaidLine  $paid  The line paid in full.
     */
    public function recordPaid(PaidLine $paid): void
    {
        $registration = $this->reader->find($paid->line->for_record);
        if ($registration === null || $registration->canceled_at !== null || $registration->confirmed_at !== null) {
            return;
        }
        if ($registration->invoice_id === null && $registration->purchase_id !== null) {
            // A purchase's invoice is raised after its registrations are made, so the first line paid names it.
            $registration->invoice_id = $paid->line->invoice_id;
            $registration->save();
        }
        $lines = $this->reader->linesOf($registration);
        if ($lines === []) {
            return;
        }
        foreach ($this->ledgerReader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines)) as $figures) {
            if (! $figures->paidInFull) {
                return;
            }
        }
        $this->confirm($registration);
    }

    /**
     * Make a registration a purchase bought, as completing the purchase places it (EVT-4, R524): its seat
     * is taken from then on, and it awaits the payment, which confirms it, or is confirmed by
     * {@see confirmPlaced()} where nothing is paid. It is written inside the purchase's transaction, under
     * the event's lock, and charges nobody: the purchase's invoice and charge are its own.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  Who is registered.
     * @param  Person  $registrar  The buyer, who registered them.
     * @param  int  $levelKey  The row key of the pricing level the seat is of.
     * @param  EventPriceFor  $for  Whether the seat was priced as a member's or a nonmember's.
     * @param  Money  $price  The seat's price the purchase gave.
     * @param  int  $purchaseKey  The purchase's row key.
     * @param  int  $guestCount  How many guests the person brings: the buyer's, and none for a child.
     */
    public function makeForPurchase(Event $event, Person $person, Person $registrar, int $levelKey, EventPriceFor $for, Money $price, int $purchaseKey, int $guestCount = 0): Registration
    {
        $registration = new Registration([
            'event_id' => $event->id,
            'pricing_level_id' => $levelKey,
            'person_id' => $person->id,
            'registered_by_person_id' => $registrar->id,
            'price_for' => $for,
            'price_amount' => $price->amount,
            'price_currency' => $price->currency,
            'invoice_id' => null,
            'without_charge' => false,
            'reason' => null,
            'purchase_id' => $purchaseKey,
            'guest_count' => $guestCount,
        ]);
        $registration->save();
        $this->log->info('Registration made by a purchase', ['eventRegistrationId' => $registration->public_id]);

        return $registration;
    }

    /**
     * Confirm a registration a purchase made with nothing to pay. Its confirming is announced; the
     * purchase's own confirmation tells the buyer, so no notice of its own is pushed.
     *
     * @param  Registration  $registration  The registration.
     */
    public function confirmPlaced(Registration $registration): void
    {
        $this->confirm($registration);
    }

    /**
     * Bring a registration an import source holds (docs/design.md MIG-2, MIG-6, MIG-22, MIG-23): a real
     * registration here, given at no charge with its reason ({@see BROUGHT_REASON}), as an admin gives one,
     * since it was paid or is owed in the old member system and what was paid there is in the ledger
     * already, brought as that system's invoice and payment. Under the event's lock it writes one row: the
     * person registered, by themselves, since the source does not say who made it and a registration names
     * one registrar; priced as {@see RegistrationChecks::priceFor()} prices the person, at 0 in the
     * organization's currency, with no invoice; their guests, none below none and at most
     * {@see GuestRule::MOST}; confirmed at once, with whether a certification it needs is on its way worked
     * out as {@see confirm()} works it out. It takes a seat, and one for each guest, as any registration does,
     * whatever the seats left: the person holds that seat at the source, so an event may stand full here, and
     * nobody's seat here is taken. None of the checks of registering is asked, no waiting list is opened, no
     * purchase is let go and no price is quoted: the registration exists at the source and is brought as it
     * is. A place its person holds on the event's waitlist ends as accepted, by the system, as an admin's
     * registration ends it.
     *
     * By being brought it does nothing else:
     * - It messages nobody. {@see confirm()} is not called, so no notice of it is pushed and nothing is
     *   announced, and the import's actor announces no hook ({@see OutboxHookAnnouncer}),
     *   so no notification, chat post or webhook follows. Its person is told later only of what tells every
     *   person registered for its event: a move, the event's cancel, a certification not earned that a later
     *   registration needed.
     * - It charges nobody: no invoice, no line, no charge, no credit and no refund, so nothing is owed here of
     *   it, and the ledger is untouched (P7).
     * - It is no no-show: a no-show exists only once attendance is submitted here ({@see AttendanceReader}),
     *   which an import never does; an event that had ended before the import first brought it is passed
     *   over and is never due ({@see AttendanceDueAnnouncements::passOver()}); where a person submits its
     *   attendance all the same, a brought registration not checked in is still none ({@see AttendanceReader}).
     * - It is never a certification on its way where its event was passed over ({@see ClassSeat::gives()}).
     * - It grants no certification: it is never marked completed and nothing is earned of it. A
     *   certification comes only from a mark of completion a person sets, given effect when attendance is
     *   submitted ({@see Completions}).
     * - It writes no check-in.
     * - It opens what any registration of its event opens, as the access part reads any registration, and
     *   nothing more: its address is proven by nothing until its person presses a confirmation's button, as
     *   for an admin's registration, and no confirmation is sent, so no class pass is handed out by it.
     *
     * @param  Event  $event  The event, not canceled.
     * @param  Person  $person  Who is registered.
     * @param  int  $guests  How many guests they bring.
     * @return Registration|Refusal A refusal: `alreadyRegistered` where the person holds a registration for
     *                              the event that is not canceled, and nothing is written then.
     *
     * @throws \LogicException When anyone but an import run acts, or the event is canceled.
     */
    public function bring(Event $event, Person $person, int $guests): Registration|Refusal
    {
        $this->heldToImport();

        return $this->connections->connection()->transaction(function () use ($event, $person, $guests): Registration|Refusal {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($locked->canceled_at !== null) {
                throw new \LogicException('A registration is brought to an event that is not canceled.');
            }
            if ($this->reader->liveOfEvents($person->id, [$locked->id]) !== []) {
                return new Refusal(RefusalCode::AlreadyRegistered, 'This person is registered for this event already.', 'The person holds a registration for the event that was not canceled.');
            }
            $registration = new Registration([
                'event_id' => $locked->id,
                // The source names no level, so it is brought as the event's first.
                'pricing_level_id' => $this->events->rulesOf($locked)->first()->key,
                'person_id' => $person->id,
                'registered_by_person_id' => $person->id,
                'price_for' => $this->checks->priceFor($person),
                'price_amount' => 0,
                'price_currency' => $this->ledgerReader->currency(),
                'invoice_id' => null,
                'without_charge' => true,
                'reason' => self::BROUGHT_REASON,
                'guest_count' => max(0, min(GuestRule::MOST, $guests)),
            ]);
            $registration->save();
            // The person holds the seat now, so a place of theirs on the event's waitlist ends as an admin's
            // registration ends it, and no seat that frees later is offered to them.
            $standing = $this->waitlist->standingOf($locked, $person);
            if ($standing !== null) {
                $this->waitlists->accepted($standing, ActedBy::system(), null);
            }
            $registration->confirmed_at = CarbonImmutable::instance($this->days->now());
            $registration->certification_on_its_way = $this->onItsWay->takenWithout($registration);
            $registration->save();
            $this->log->info('Registration brought by an import', ['eventRegistrationId' => $registration->public_id]);

            return $registration;
        });
    }

    /**
     * Whether a registration is one an import brought: given at no charge with the reason
     * {@see BROUGHT_REASON}, and no invoice.
     *
     * @param  Registration  $registration  The registration.
     */
    public static function wasBrought(Registration $registration): bool
    {
        return $registration->without_charge && $registration->reason === self::BROUGHT_REASON && $registration->invoice_id === null;
    }

    /**
     * Cancel a registration an import brought, where the source canceled it: by the system, with the reason
     * {@see BROUGHT_CANCEL_REASON}, through {@see markCanceled()}, whose hook the import's actor does not
     * announce. Its seat is free at once. No notice is pushed and no refund is ordered, since nothing was
     * paid here, and nothing is owed of it to void. One canceled already is left as it is.
     *
     * @param  Registration  $registration  The registration, one an import brought.
     *
     * @throws \LogicException When anyone but an import run acts, or the registration is not one an import brought.
     */
    public function cancelBrought(Registration $registration): void
    {
        $this->heldToImport();
        $this->connections->connection()->transaction(function () use ($registration): void {
            $stored = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
            if (! self::wasBrought($stored)) {
                throw new \LogicException('Only a registration an import brought is canceled as the source canceled it.');
            }
            if ($stored->canceled_at !== null) {
                return;
            }
            $event = Event::query()->whereKey($stored->event_id)->firstOrFail();
            $terms = $this->terms->of([$stored], [$event->id => $event], $this->events->meetingsOf([$event]))[$stored->id];
            $this->markCanceled($stored, ActedBy::system(), self::BROUGHT_CANCEL_REASON, $terms);
            $this->voidOwed($stored, 'The registration was canceled.', ActedBy::system());
            $this->log->info('Registration an import brought canceled, as its source canceled it', ['eventRegistrationId' => $stored->public_id]);
        });
    }

    /**
     * Mark the address a purchase's confirmation went to as proven on a registration it made, once: a
     * second press leaves the first moment.
     *
     * @param  Registration  $registration  The registration, of a purchase.
     * @return bool Whether it was marked now; false where it was proven already.
     */
    public function markAddressConfirmed(Registration $registration): bool
    {
        $stored = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
        if ($stored->address_confirmed_at !== null) {
            return false;
        }
        $stored->address_confirmed_at = CarbonImmutable::instance($this->days->now());
        $stored->save();

        return true;
    }

    /**
     * Make a registration a purchase made the record on file's, once its address is proven (docs/design.md
     * EVT-4, D214): that record registered it now, and, where it seated the buyer, it seats that record in
     * the buyer's place. Its price, its invoice and its payment stay as they were.
     *
     * @param  Registration  $registration  The registration, of a purchase.
     * @param  Person  $onFile  The record on file.
     * @param  bool  $seatsThem  Whether it seats that record in the buyer's place.
     */
    public function moveToRecordOnFile(Registration $registration, Person $onFile, bool $seatsThem): void
    {
        $stored = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
        $stored->registered_by_person_id = $onFile->id;
        if ($seatsThem) {
            $stored->person_id = $onFile->id;
        }
        $stored->save();
        $this->log->info('A registration a purchase made is now the record on file\'s', ['eventRegistrationId' => $stored->public_id, 'seated' => $seatsThem]);
    }

    /**
     * Cancel the registrations a charge was for, where it failed or was dropped: each one not yet confirmed
     * or canceled is canceled now, its seat free at once, what is left of its lines is voided so nothing is
     * owed, and whoever registered is told. What is still owed of a donation line the charge was for is
     * voided too, since a donation's line is for its item and not for a registration. Told by the charge
     * worker inside the transaction that records the outcome; it does nothing for a charge that succeeded.
     *
     * @param  Charge  $charge  The charge, settled.
     */
    public function undoFailed(Charge $charge): void
    {
        if (! in_array($charge->state, [PaymentsChargeState::Failed, PaymentsChargeState::Dropped], true)) {
            return;
        }
        $lineKeys = ChargeLine::query()->where('charge_id', $charge->id)->orderBy('position')->pluck('invoice_line_id')->all();
        $types = array_map(static fn (InvoiceLineType $type): string => $type->value, RegistrationReader::LINE_TYPES);
        $registrationIds = array_values(array_unique(InvoiceLine::query()->whereIn('id', $lineKeys)->whereIn('type', $types)->orderBy('id')->pluck('for_record')->all()));
        foreach ($registrationIds as $registrationId) {
            $registration = $this->reader->find((string) $registrationId);
            if ($registration === null || $registration->canceled_at !== null || $registration->confirmed_at !== null) {
                continue;
            }
            $event = Event::query()->whereKey($registration->event_id)->firstOrFail();
            $terms = $this->terms->of([$registration], [$event->id => $event], $this->events->meetingsOf([$event]))[$registration->id];
            $this->markCanceled($registration, ActedBy::system(), 'The payment for it did not go through.', $terms);
            $this->voidLines($this->reader->linesOf($registration), 'The registration was canceled, as the payment for it did not go through.', ActedBy::system(), ['eventRegistrationId' => $registration->public_id], whole: true);
            $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::NOT_PAID, $registration->public_id));
            $this->log->info('Registration canceled, its payment did not go through', ['eventRegistrationId' => $registration->public_id, 'chargeId' => $charge->public_id, 'state' => $charge->state->value]);
        }
        $donations = InvoiceLine::query()->whereIn('id', $lineKeys)->where('type', InvoiceLineType::Donation->value)->orderBy('id')->get()->all();
        $this->voidLines(array_values($donations), 'The donation was not taken, as the payment for it did not go through.', ActedBy::system(), ['chargeId' => $charge->public_id], whole: true);
    }

    /**
     * Which of some registrations, by public id, still hold the use of a discount code claimed for their
     * call (PAY-17): one confirmed, canceled since or not, since a code was used for a seat that was given,
     * and one neither confirmed nor canceled, which awaits its charge. One canceled before it was confirmed,
     * as a charge that fails cancels it, holds none, and never holds one again. It reads and never writes.
     *
     * @param  list<string>  $publicIds  The registrations' public ids.
     * @return list<string> The public ids of those that hold it.
     */
    public function claimingLive(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }

        return array_values(array_map(strval(...), Registration::query()->whereIn('public_id', $publicIds)
            ->where(static fn (Builder $live): Builder => $live->whereNotNull('confirmed_at')->orWhereNull('canceled_at'))->pluck('public_id')->all()));
    }

    /**
     * Cancel a registration (EVT-7; proposal N7 of the plan): its seat is free at once, what is still owed
     * of its lines is voided, and the share of what was paid that the registration's own terms give at this
     * moment ({@see RegistrationTermsReader}), everything where its event is canceled, is ordered back and
     * confirmed, by whoever cancels. A person cancels their own until the event starts; an
     * admin at any time, with the same share given back. One canceled already is answered as it is, and
     * orders nothing more.
     *
     * A cancel of a registration that others of its person's are linked to (CERT-5), by its person or by
     * an admin, is refused, and nothing is canceled, until it says to cancel those too: then it and every
     * one linked to it, those that rest on it down the chain and each earlier one it rests on that nothing
     * else of theirs would, are canceled in the one transaction, each given back by its own event's terms
     * to its own payment, a person's cancel of each as a person's and an admin's as an admin's, and
     * anything one of them refuses undoes them all. A cancel by the link that manages one registration
     * cancels that one alone, so where any is linked to it, it is refused, `cancelLinked` or not: the
     * person signs in to cancel them together. Of the linked registrations, only those whoever cancels
     * could cancel each directly are taken: whoever registered and paid a seat for another reaches that one
     * alone (PRM-15), so a registration its person made, or another made, is left exactly as it stands,
     * neither named in the refusal nor canceled. An admin and an integration key reach every one.
     *
     * @param  Registration  $registration  The registration.
     * @param  ActedBy  $by  Who cancels it: a person, or an integration key, which cancels as an admin.
     * @param  bool  $asAdmin  Whether they cancel it as an admin, and not as its person or their guardian.
     * @param  string  $reason  Why, in plain words.
     * @param  bool  $cancelLinked  Whether the cancel also cancels the registrations linked to it.
     * @param  bool  $byLink  Whether it is canceled by the link that manages it, which cancels it alone.
     * @param  ?\Closure(Registration): bool  $mayCancel  Whether whoever cancels could cancel a linked registration directly; null where they could cancel every one, as an admin can.
     * @return RegistrationCanceled|Refusal A refusal: `registrationClosed` for a person's own cancel once the
     *                                      event has started, of it or of one linked to it; `cancelsLinked`,
     *                                      carrying them, for a cancel of one that others are linked to,
     *                                      without `cancelLinked`, and for a cancel by its link of one that
     *                                      any is linked to; `paymentUnderWay` while a charge for it, or
     *                                      for one canceled with it, is not yet settled; what the refunds
     *                                      part refuses. Nothing is written where it refuses.
     */
    public function cancel(Registration $registration, ActedBy $by, bool $asAdmin, string $reason, bool $cancelLinked = false, bool $byLink = false, ?\Closure $mayCancel = null): RegistrationCanceled|Refusal
    {
        try {
            return $this->connections->connection()->transaction(fn (): RegistrationCanceled => $this->cancelingLinked($registration, $by, $asAdmin, $reason, $cancelLinked, $byLink, $asAdmin ? null : $mayCancel));
        } catch (RegistrationRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Cancel a registration because the organization canceled its event (EVT-8; proposal N8 of the plan):
     * everything paid is given back, whatever the deadline, as the terms of a registration of a canceled
     * event say for any cancel of it, and the person is told. It is canceled whatever becomes of its refund:
     * where the refunds part refuses to order or confirm it, the refund alone is undone, the cancel and the
     * void of what was owed stand, and the money stays on the paid line for the treasurer
     * ({@see RefundsNotMade}). One canceled already, by its person or an
     * admin, before the event was or since, is given back what is left of what was paid, so a cancel given
     * only the share by the event's terms is made whole, and its person is told then; what is left is
     * nothing where everything went back already, so nothing is given twice, and a hook delivered twice
     * refunds once and tells once.
     *
     * @param  Registration  $registration  The registration.
     * @param  ActedBy  $by  The admin or the integration key that canceled the event, or the buyer where a
     *                       purchase places the registration; the system where nobody canceled the event,
     *                       whoever registered it. Then nobody is named as having canceled it, voided what
     *                       was owed or ordered and confirmed its refund.
     * @param  string  $reason  Why the event was canceled, in plain words.
     * @return RegistrationCanceled|Refusal A refusal: `paymentUnderWay` while a charge for it is not yet
     *                                      settled, and nothing is written then.
     */
    public function cancelForCanceledEvent(Registration $registration, ActedBy $by, string $reason): RegistrationCanceled|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($registration, $by, $reason): RegistrationCanceled {
                $stored = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
                $event = Event::query()->whereKey($stored->event_id)->firstOrFail();
                if ($stored->canceled_at !== null) {
                    return $this->madeWhole($stored, $event->canceled_at !== null && $stored->canceled_at < $event->canceled_at, $by, $reason);
                }
                $canceled = $this->canceling($stored, $by, true, $reason, false, true);
                $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::CANCELED, $canceled->registration->public_id));

                return $canceled;
            });
        } catch (RegistrationRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * The registrations not canceled of an event, the oldest first.
     *
     * @param  Event  $event  The event.
     * @return list<Registration>
     */
    public function liveOf(Event $event): array
    {
        return $this->reader->liveOfEvent($event->id);
    }

    /**
     * The registrations an event's cancel reaches, the oldest first: every one of a canceled event, those
     * canceled already among them, since each is given back what is left of what was paid. None but the
     * live ones for an event not canceled.
     *
     * @param  Event  $event  The event.
     * @return list<Registration>
     */
    public function reachedByCancelOf(Event $event): array
    {
        $reached = Registration::query()->where('event_id', $event->id);
        if ($event->canceled_at === null) {
            $reached->whereNull('canceled_at');
        }

        return array_values($reached->orderBy('id')->get()->all());
    }

    /**
     * The refund a cancel ordered, as it is stored; null for none.
     *
     * @param  Registration  $registration  The registration.
     */
    public function refundOf(Registration $registration): ?RefundOrder
    {
        return $registration->refund_order_id === null ? null : RefundOrder::query()->whereKey($registration->refund_order_id)->first();
    }

    /**
     * What every refund ordered of a registration's lines gives back in all, and has not failed: the one
     * its cancel ordered, with what the event's cancel added to make it whole; null for nothing.
     *
     * @param  Registration  $registration  The registration.
     */
    public function givenBackOf(Registration $registration): ?Money
    {
        $lines = array_map(static fn (InvoiceLine $line): int => $line->id, $this->reader->linesOf($registration));
        if ($lines === []) {
            return null;
        }
        $given = array_map(static fn (PaymentReportsRefundState $state): string => $state->value, array_values(array_filter(PaymentReportsRefundState::cases(), static fn (PaymentReportsRefundState $state): bool => $state->isUnderWay() || $state === PaymentReportsRefundState::Succeeded)));
        $amount = (int) RefundOrderLine::query()->whereIn('invoice_line_id', $lines)
            ->whereIn('refund_order_id', RefundOrder::query()->select('id')->whereIn('state', $given))->sum('amount');

        return $amount > 0 ? new Money($amount, $registration->price_currency) : null;
    }

    /**
     * Registering, inside its transaction.
     *
     * @param  RegistrationAsk  $ask  The call.
     *
     * @throws RegistrationRefused Where anything refuses, so every write of the call is undone.
     */
    private function registering(RegistrationAsk $ask): RegistrationsMade
    {
        $event = Event::query()->whereKey($ask->event->id)->lockForUpdate()->firstOrFail();
        $people = $ask->people();
        if ($ask->seats() > GuestRule::MOST_SEATS_A_CALL) {
            throw new RegistrationRefused(StandardRefusals::malformed(['guestCount' => 'One registration seats at most '.GuestRule::MOST_SEATS_A_CALL.', people and guests together.'], 'The people and the guests of one call are more than one call seats.'));
        }
        $code = $ask->walkInCode;
        if ($code !== null && $ask->guestCount > 0) {
            throw new RegistrationRefused(StandardRefusals::malformed(['guestCount' => EventPurchases::WALK_IN_NO_GUEST], 'A guest is asked with an event walk-in code.'));
        }
        // The place read is the one under which the seat's taker waits: the registrar's own where a person
        // or their guardian registers, since they joined it, and the person's where an admin or a key
        // registers them, so an admin's own place is never touched by registering somebody else.
        $byAdmin = $ask->adminReason !== null;
        $waiting = $byAdmin ? $ask->person : $ask->registrar;
        $offer = $waiting === null ? null : $this->waitlist->liveOfferOf($event, $waiting);
        $standing = $offer ?? ($waiting === null ? null : $this->waitlist->standingOf($event, $waiting));
        $refusal = $this->purchases->letGoSeatsOf($event, $people)
            // Asked once the person's own earlier purchase with the code is let go, so they keep its seat.
            ?? ($code === null ? null : $this->walkInCodes->refusalAt($code, $event))
            ?? $this->checks->firstRefusal($event, $people, $ask->registrar, $ask->guestCount, ! $byAdmin, true, $code !== null, $byAdmin)
            // An admin's registration goes on within the time a seat is for those waiting, as it does past a
            // required certification, and so does one with a walk-in code; a person's own is held to it.
            ?? ($ask->adminReason === null && $code === null ? $this->openings->refusal($event, $standing !== null) : null);
        if ($refusal !== null) {
            throw new RegistrationRefused($refusal);
        }
        $ids = $ask->levelIds();
        $levels = $ids === null
            ? StandardRefusals::malformed([$ask->adminReason === null ? 'pricingLevelIds' : 'pricingLevelId' => 'One option for each person registered.'], 'More pricing levels were named than people are registered.')
            : $this->checks->chosenLevels($event, $ids, $ask->guestCount, $ask->adminReason === null ? 'pricingLevelIds' : 'pricingLevelId', $ask->adminReason === null || $ask->attendees !== [], offer: $offer);
        $levels = ! $levels instanceof Refusal && $ask->adminReason === null && $code === null ? ($this->openings->levelsRefusal($event, $standing, $levels) ?? $levels) : $levels;
        if ($levels instanceof Refusal) {
            throw new RegistrationRefused($levels);
        }
        // An admin's registration takes the person's seat whether or not their place holds an offer, so it
        // ends their place, and those behind them move up; it names the admin or the key.
        $registrar = $ask->registrarKey === null ? ActedBy::personOrSystem($ask->registrar) : ActedBy::key($ask->registrarKey);
        $taking = $offer ?? ($byAdmin ? $standing : null);
        if ($taking !== null) {
            $this->waitlists->accepted($taking, $registrar, null);
        }
        $registrations = [];
        // The prices as they stand at this moment, a class's its course's: what each registration is given
        // is its own from now, and a later change on the course changes none of it.
        $rules = $this->events->rulesOf($event);
        foreach ($people as $place => $person) {
            $for = $this->checks->priceFor($person);
            $price = $ask->withoutCharge ? null : RegistrationChecks::seatCharge($rules, $levels[$place], $for)->seat;
            $currency = $price === null ? $this->ledgerReader->currency() : $price->currency;
            $registration = new Registration([
                'event_id' => $event->id,
                'pricing_level_id' => $levels[$place]->key,
                'person_id' => $person->id,
                'registered_by_person_id' => $ask->registrar?->id,
                // Written only where a key registers, since none does while its column is pending.
                ...($ask->registrarKey === null ? [] : ['registered_by_integration_key_id' => $ask->registrarKey->id]),
                'price_for' => $for,
                'price_amount' => $price === null ? 0 : $price->amount,
                'price_currency' => $currency,
                'invoice_id' => null,
                'without_charge' => $ask->withoutCharge,
                'reason' => $ask->adminReason,
                'guest_count' => $place === 0 ? $ask->guestCount : 0,
                // Written only where a code is given, since none exists while its column is pending.
                ...($code === null ? [] : ['event_walk_in_code_id' => $code->id]),
            ]);
            $registration->save();
            $registrations[] = [$registration, $person];
        }
        $made = array_map(static fn (array $pair): Registration => $pair[0], $registrations);
        $this->waitlists->taken($event, $taking === null ? $standing : null, $registrar, null);
        if ($ask->withoutCharge) {
            array_map($this->confirm(...), $made);

            return new RegistrationsMade($made, null);
        }
        $fees = array_filter($levels, static fn (PricingLevelFacts $level): bool => $level->materialsFee !== null && $level->materialsFee->amount > 0);
        $added = $ask->discountCode !== null || $ask->donationPriceId !== null;
        if (! $added && $fees === [] && array_sum(array_map(static fn (Registration $registration): int => $registration->price_amount, $made)) <= 0) {
            // Nothing to price: every seat is free and nothing is charged for materials.
            $this->heldToShown($ask, 0, $made[0]->price_currency);
            array_map($this->confirm(...), $made);

            return new RegistrationsMade($made, null);
        }
        $payer = $ask->adminReason === null ? $ask->ownRegistrar() : $ask->person;
        // The quote is asked as the call's first registration: none of the call's registrations has claimed a
        // code yet, so whichever the use is claimed as, the price is the same.
        $order = new ClaimingOrder(ClaimingOrderType::EventRegistration, $made[0]->public_id);
        $lines = $this->priced($event, $registrations, $payer, $ask, $order);
        $total = array_sum(array_map(static fn (PricedLine $line): int => $line->total()->amount, $lines));
        // The payer's credit comes off it, read under their lock: what is shown is what the method is charged.
        $credit = $this->ledger->creditToApply($payer, $total);
        if ($credit instanceof Refusal) {
            throw new RegistrationRefused($credit);
        }
        $this->heldToShown($ask, max(0, $total) - $credit, $lines === [] ? $made[0]->price_currency : $lines[0]->total()->currency, $total > 0);
        if ($total <= 0) {
            $this->claimed($ask, $payer, $order, $lines);
            array_map($this->confirm(...), $made);

            return new RegistrationsMade($made, null);
        }
        $originKey = self::ORIGIN_KEY_PREFIX.$made[0]->public_id;
        $invoice = $this->ledger->raise(new NewInvoice($payer, LedgerInvoiceType::Registration, $lines, $this->days->today(), reason: $ask->adminReason, originKey: $originKey, chargeOrdered: $ask->adminReason === null));
        if ($invoice instanceof Refusal) {
            throw new RegistrationRefused($invoice);
        }
        foreach ($made as $registration) {
            $registration->invoice_id = $invoice->id;
            $registration->save();
        }
        // The payer's credit is spent on it first; a seat it pays in full is confirmed by its line's handler.
        $spent = $credit > 0 ? $this->ledger->spendCredit($invoice, $credit) : 0;
        if ($spent instanceof Refusal) {
            throw new RegistrationRefused($spent);
        }
        if ($ask->adminReason !== null) {
            return new RegistrationsMade($made, null);
        }
        // Claimed after every other check, in the transaction that orders the charge, so a use is never
        // given beyond the code's limit and nothing is charged for a use another order took.
        $this->claimed($ask, $payer, self::claimingOrderOf($made, $lines), $lines);
        foreach ($made as $registration) {
            if (self::costsNothing($registration, $lines)) {
                // Nothing of its own is paid, so no payment confirms it: it is confirmed now, as a free seat is.
                $this->confirm($registration);
            }
        }
        if ($this->ledgerReader->view($invoice)->owed() <= 0) {
            // The credit paid it in full: nothing is charged, and each seat was confirmed as it was paid.
            return new RegistrationsMade($made, null);
        }
        $charge = $this->charger->chargeSavedMethod(new ChargeOrder($payer, $this->ledgerReader->linesOf($invoice), PaymentsChargeOrigin::EventRegistration, 'Registration for '.$this->title($event), true, $originKey));
        if ($charge instanceof Refusal) {
            throw new RegistrationRefused($charge);
        }

        return new RegistrationsMade($made, $charge);
    }

    /**
     * Hold a call that sends the amount its caller was shown to it (EVT-40, PAY-32): a saved method is
     * charged only what a page showed, a code's read or a price quote, the payer's credit taken off. Where
     * what the call would charge is not that amount to the minor unit, or not in its currency, the call is
     * refused, so nothing is written or charged and a code stays open, and the refusal says and carries what
     * the call would charge. A call that must carry the amount ({@see RegistrationAsk::$shownTotalRequired})
     * and sends none where something is to pay is refused the same way, as malformed; nothing is asked of
     * any other call that sends none. A call that costs nothing is held to an amount of 0, in whatever
     * currency it is sent.
     *
     * @param  RegistrationAsk  $ask  The call.
     * @param  int  $total  What the call would charge, tax included and the payer's credit taken off, in minor units.
     * @param  string  $currency  Its currency.
     * @param  bool  $toPay  Whether anything is to pay, by credit or by the saved method.
     *
     * @throws RegistrationRefused Where the amount is not the one shown, or is not sent where it must be.
     */
    private function heldToShown(RegistrationAsk $ask, int $total, string $currency, bool $toPay = false): void
    {
        $shown = $ask->expectedTotal;
        if ($shown === null) {
            if ($ask->shownTotalRequired && $toPay) {
                throw new RegistrationRefused(StandardRefusals::malformed([self::EXPECTED_TOTAL => 'The amount you were shown is needed to register and pay.'], 'A registration that charges carries expectedTotal, the price quote\'s amountDue for everyone it registers.'));
            }

            return;
        }
        $refusal = ShownTotal::refusal($shown, $total, $currency);
        if ($refusal !== null) {
            throw new RegistrationRefused($refusal);
        }
    }

    /**
     * The lines of the registrations, priced for the payer: each one's seat at the price it was given, and
     * the event's materials fee where it has one. A line's words name no person, as a purchase's lines do
     * ({@see EventPurchases}), so a receipt reads the same however it was paid, and no person's name is
     * copied into the ledger.
     *
     * @param  Event  $event  The event.
     * @param  list<array{0: Registration, 1: Person}>  $registrations  Each registration with its person.
     * @param  Person  $payer  Who pays.
     * @param  RegistrationAsk  $ask  The call, with the discount code and the donation it carries.
     * @param  ClaimingOrder  $order  The order the call claims a code's use as.
     * @return list<PricedLine>
     *
     * @throws RegistrationRefused Where the donation's offer or the price quote refuses.
     */
    private function priced(Event $event, array $registrations, Person $payer, RegistrationAsk $ask, ClaimingOrder $order): array
    {
        $items = [];
        $title = $this->title($event);
        $rules = $this->events->rulesOf($event);
        foreach ($registrations as [$registration, $person]) {
            // The seat at the price it was given, and the fee by the rule a code's read asks the quote of.
            $price = $registration->price();
            $level = $rules->levelOfKey($registration->pricing_level_id) ?? throw new \LogicException('A registration names a pricing level of its event.');
            $charge = RegistrationChecks::seatCharge($rules, $level, $registration->price_for)->withSeat($price);
            array_push($items, ...$charge->items($registration->public_id, $title, $price, $person->public_id));
        }
        if ($ask->donationPriceId !== null) {
            $donation = $this->donations->offer($ask->donationPriceId, $ask->donationAmount, $payer->public_id);
            if ($donation instanceof Refusal) {
                throw new RegistrationRefused(self::underDonation($donation));
            }
            $items[] = $donation;
        }
        $lines = $this->quotes->quote(new PriceRequest($items, $this->days->today(), $payer->public_id, $ask->discountCode, $ask->discountCode === null ? null : $order));
        if ($lines instanceof Refusal) {
            throw new RegistrationRefused($lines);
        }

        return $lines;
    }

    /**
     * Claim the use of the discount code a call carries, for its order, inside the transaction that orders
     * its charge or confirms it with nothing to pay. A call with no code claims nothing, and nor does one
     * whose lines carry no discount of its code, since a discount that applied by itself took more off
     * (PAY-17): the code is claimed only where it applied.
     *
     * @param  RegistrationAsk  $ask  The call.
     * @param  Person  $payer  Who pays.
     * @param  ClaimingOrder  $order  The order the use is claimed as ({@see claimingOrderOf()}).
     * @param  list<PricedLine>  $lines  The call's lines, priced.
     *
     * @throws RegistrationRefused With `codeRefused` where the code can no longer be used, its last use taken by another order meanwhile among the causes.
     */
    private function claimed(RegistrationAsk $ask, Person $payer, ClaimingOrder $order, array $lines): void
    {
        $applied = array_filter($lines, static fn (PricedLine $line): bool => array_filter($line->adjustments, static fn (PriceAdjustment $adjustment): bool => $adjustment->rule === DiscountCodeRule::NAME) !== []) !== [];
        if ($ask->discountCode === null || ! $applied) {
            return;
        }
        $claimed = $this->redemptions->claim($ask->discountCode, $payer, $order, $this->days->today());
        if ($claimed instanceof Refusal) {
            throw new RegistrationRefused($claimed);
        }
    }

    /**
     * The order a charged call claims its code's use as: its first registration whose own lines are
     * charged, so a charge that fails cancels that registration and frees the use. Where every registration
     * costs nothing, as the code left them, its first: each is confirmed at once, and the use, which did its
     * work, is kept.
     *
     * @param  list<Registration>  $made  The call's registrations, in order.
     * @param  list<PricedLine>  $lines  The call's lines, priced.
     */
    private static function claimingOrderOf(array $made, array $lines): ClaimingOrder
    {
        $charged = array_values(array_filter($made, static fn (Registration $registration): bool => ! self::costsNothing($registration, $lines)));

        return new ClaimingOrder(ClaimingOrderType::EventRegistration, ($charged[0] ?? $made[0])->public_id);
    }

    /**
     * Whether a registration's own lines, its seat's and its materials', cost nothing in all as priced.
     *
     * @param  Registration  $registration  The registration.
     * @param  list<PricedLine>  $lines  The call's lines, priced.
     */
    private static function costsNothing(Registration $registration, array $lines): bool
    {
        $own = array_filter($lines, static fn (PricedLine $line): bool => $line->item->forId === $registration->public_id && in_array($line->item->type, RegistrationReader::LINE_TYPES, true));

        return array_sum(array_map(static fn (PricedLine $line): int => $line->total()->amount, $own)) <= 0;
    }

    /**
     * A refusal of the donation's offer, its fields named under `donation`, as the call sends them.
     *
     * @param  Refusal  $refusal  The offer's refusal.
     */
    private static function underDonation(Refusal $refusal): Refusal
    {
        $fields = [];
        foreach ($refusal->fields as $field => $words) {
            $fields['donation.'.$field] = $words;
        }

        return new Refusal($refusal->code, $refusal->message, $refusal->devMessage, $fields);
    }

    /**
     * Confirm a registration: nothing is left to pay for it. Its confirming is announced, and its person
     * told by a job, unless a purchase made it.
     *
     * @param  Registration  $registration  The registration.
     */
    private function confirm(Registration $registration): void
    {
        $registration->confirmed_at = CarbonImmutable::instance($this->days->now());
        $registration->certification_on_its_way = $this->onItsWay->takenWithout($registration);
        $registration->save();
        $this->hooks->announce(HookName::RegistrationConfirmed, $this->about($registration));
        if ($registration->purchase_id === null) {
            // A purchase's registrations are told of by the purchase's own confirmation, once for all.
            $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::REGISTERED, $registration->public_id));
        }
    }

    /**
     * The cancel, inside its transaction.
     *
     * @param  Registration  $registration  The registration.
     * @param  ActedBy  $by  Who cancels it; the system where no person stands behind an event's cancel of it.
     * @param  bool  $asAdmin  Whether as an admin.
     * @param  string  $reason  Why.
     * @param  bool  $tellOfEventCancel  Whether its person is told, where its event is canceled, as the event's cancel tells everyone registered (EVT-8); false for the event's own cancel of it, which tells them itself.
     * @param  bool  $whateverTheRefund  Whether it is canceled though the refunds part refuses its refund, as the event's own cancel of it is (EVT-8); false for every other cancel, which that refusal undoes.
     *
     * @throws RegistrationRefused Where anything refuses, so nothing of the cancel is written.
     */
    private function canceling(Registration $registration, ActedBy $by, bool $asAdmin, string $reason, bool $tellOfEventCancel = true, bool $whateverTheRefund = false): RegistrationCanceled
    {
        $stored = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
        if ($stored->canceled_at !== null) {
            return new RegistrationCanceled($stored, $this->refundOf($stored));
        }
        $event = Event::query()->whereKey($stored->event_id)->firstOrFail();
        $terms = $this->terms->of([$stored], [$event->id => $event], $this->events->meetingsOf([$event]))[$stored->id];
        $now = $this->days->now();
        if (! $asAdmin && ! $terms->personMayCancelAt($now)) {
            throw new RegistrationRefused(new Refusal(RefusalCode::RegistrationClosed, 'This event has started, so the registration can no longer be canceled here. Please ask an admin.', 'A person cancels their own registration until the first meeting starts.'));
        }
        $lines = $this->reader->linesOf($stored);
        $charges = $this->chargesOf($lines);
        foreach ($charges as $charge) {
            if (! in_array($charge->state, [PaymentsChargeState::Succeeded, PaymentsChargeState::Failed, PaymentsChargeState::Dropped], true)) {
                throw new RegistrationRefused(new Refusal(RefusalCode::PaymentUnderWay, 'The payment for this registration is still going through. Try again in a few minutes.', 'A charge for its lines is not yet settled.'));
            }
        }
        $this->markCanceled($stored, $by, $reason, $terms);
        // After the time for changing the pricing level, an event that keeps the materials fee gives back the seat alone (EVT-7).
        $giving = MaterialsFeeKept::at($this->events->rulesOf($event), $terms, $now)
            ? array_values(array_filter($lines, static fn (InvoiceLine $line): bool => $line->type !== InvoiceLineType::MaterialsFee))
            : $lines;
        $refund = $asAdmin
            ? $this->giveBack($stored, $giving, $charges, $terms->refundPercentAt($now), $by, $reason, $whateverTheRefund)
            : $this->giveBackOwn($stored, $giving, $this->percentShare($giving, $terms->refundPercentAt($now)), $by, $reason);
        if ($refund !== null) {
            $stored->refund_order_id = $refund->id;
            $stored->save();
        }
        $this->voidOwed($stored, 'The registration was canceled.', $asAdmin ? $by : ActedBy::system());
        if ($tellOfEventCancel && $event->canceled_at !== null) {
            $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::CANCELED, $stored->public_id));
        }

        return new RegistrationCanceled($stored, $refund);
    }

    /**
     * Give back what is left of what was paid for a registration canceled already, inside the transaction
     * of the event's cancel of it: everything, less what went back already, so nothing is given twice.
     * Where something is given back, its person is told, since their own cancel was made without knowing
     * of the event's. One canceled at or after the moment the event was is told of everything given back,
     * once, as its own cancel's notice would tell it. One canceled before is told of this refund alone, as
     * the rest of what was paid, under a cause of its own, since nothing told it of the event's cancel
     * before. The registration keeps the refund its own cancel ordered, and names this one only where
     * that cancel ordered none. Where the refunds part refuses, nothing goes back, nobody is told, and what
     * is left waits for the treasurer ({@see RefundsNotMade}).
     *
     * @param  Registration  $stored  The registration, canceled, its row locked.
     * @param  bool  $before  Whether it was canceled before the moment its event was.
     * @param  ActedBy  $by  Who orders the refund; the system where no person stands behind it.
     * @param  string  $reason  Why the event was canceled.
     */
    private function madeWhole(Registration $stored, bool $before, ActedBy $by, string $reason): RegistrationCanceled
    {
        $lines = $this->reader->linesOf($stored);
        $refund = $this->giveBack($stored, $lines, $this->chargesOf($lines), 100, $by, $reason, true);
        if ($refund !== null) {
            if ($stored->refund_order_id === null) {
                $stored->refund_order_id = $refund->id;
                $stored->save();
            }
            $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::CANCELED, $stored->public_id, $before ? $refund->public_id : null));
        }

        return new RegistrationCanceled($stored, $this->refundOf($stored) ?? $refund);
    }

    /**
     * A cancel, inside its transaction, with the registrations linked to it: its row is taken for update
     * first, so a registration being made on the strength of it is waited for and then seen, and what is
     * linked to it is worked out under that lock. Then the row of every linked one is taken for update, in
     * the order of their keys, before anything is canceled and before any payer's row is asked for, so the
     * cancel takes its locks in the order a single cancel of any of them takes its own, and the set is
     * worked out again under those locks: one that joined it meanwhile, as a sibling class registered on
     * the strength of an earlier seat, refuses the cancel naming the set anew, and one that left it is left
     * standing. Then the ledger
     * lock and the row of every payer of every line of them all, in the order of their keys, once, so
     * registrations several people paid ask no payer's lock after a later one (the ledger's one order);
     * each cancel then takes them again at no cost. Past the link's refusal, a linked registration whoever
     * cancels could not cancel directly is left out, untouched, and so is what it rests on.
     *
     * @param  Registration  $registration  The registration.
     * @param  ActedBy  $by  Who cancels it: its person, their guardian, whoever registered and paid it, an admin or an integration key.
     * @param  bool  $asAdmin  Whether as an admin, so each is canceled as an admin's cancel.
     * @param  string  $reason  Why: kept on the one asked for; each linked one says what it was canceled with.
     * @param  bool  $cancelLinked  Whether to cancel the registrations linked to it too.
     * @param  bool  $byLink  Whether by the link that manages it, which cancels it alone.
     * @param  ?\Closure(Registration): bool  $mayCancel  Whether whoever cancels could cancel a linked registration directly; null where they could cancel every one.
     *
     * @throws RegistrationRefused Where anything refuses, so nothing of the cancel is written.
     */
    private function cancelingLinked(Registration $registration, ActedBy $by, bool $asAdmin, string $reason, bool $cancelLinked, bool $byLink, ?\Closure $mayCancel): RegistrationCanceled
    {
        $stored = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
        if ($stored->canceled_at !== null) {
            return $this->canceling($stored, $by, $asAdmin, $reason);
        }
        $every = $byLink ? ($this->onItsWay->linked([$stored])[$stored->id] ?? []) : [];
        if ($every !== []) {
            throw new RegistrationRefused(new Refusal(
                RefusalCode::CancelsLinked,
                'A registration linked to this one would be canceled with it, so it cannot be canceled from this link alone. Sign in to cancel them together.',
                'Registrations of the person are linked to this one (linked names them); the link that manages one registration cancels that one alone.',
                linked: $this->onItsWayAnswers->linkedFields($every),
            ));
        }
        $linked = $this->onItsWay->linked([$stored], $mayCancel)[$stored->id] ?? [];
        if ($linked !== [] && ! $cancelLinked) {
            throw $this->linkedRefused($linked, $asAdmin);
        }
        $linkedKeys = array_map(static fn (LinkedSeat $one): int => $one->seat->registration->id, $linked);
        if ($linkedKeys !== []) {
            Registration::query()->whereKey($linkedKeys)->orderBy('id')->lockForUpdate()->get();
            // Worked out again under the locks of the linked rows: a registration made meanwhile on the
            // strength of one of them is seen. One that joins the set is agreed to anew; one that left it
            // stays standing.
            $again = $this->onItsWay->linked([$stored], $mayCancel)[$stored->id] ?? [];
            if (array_diff(array_map(static fn (LinkedSeat $one): int => $one->seat->registration->id, $again), $linkedKeys) !== []) {
                throw $this->linkedRefused($again, $asAdmin);
            }
            $linked = $again;
            $lines = $this->reader->linesOf($stored);
            foreach ($linked as $one) {
                array_push($lines, ...$this->reader->linesOf($one->seat->registration));
            }
            try {
                $this->ledger->lockPayersOf($lines);
            } catch (PayerNoLongerStands) {
                throw new RegistrationRefused(StandardRefusals::notFound());
            }
        }
        $canceled = $this->canceling($stored, $by, $asAdmin, $reason);
        $withIt = [];
        foreach ($linked as $one) {
            $withIt[] = $this->canceling($one->seat->registration, $by, $asAdmin, $one->link === RegistrationLink::RestsOnThis ? 'Canceled with the earlier class it needed.' : 'Canceled with the later class that needed it.');
        }

        return new RegistrationCanceled($canceled->registration, $canceled->refund, $withIt);
    }

    /**
     * The refusal of a cancel that would cancel linked registrations it was not told to cancel.
     *
     * @param  list<LinkedSeat>  $linked  The linked registrations.
     * @param  bool  $asAdmin  Whether an admin cancels.
     */
    private function linkedRefused(array $linked, bool $asAdmin): RegistrationRefused
    {
        $fields = $this->onItsWayAnswers->linkedFields($linked);

        return new RegistrationRefused(new Refusal(
            RefusalCode::CancelsLinked,
            self::linkedWords($fields, $asAdmin),
            'Registrations of the person are linked to this one (linked names them); send cancelLinked as true to cancel them with it.',
            linked: $fields,
        ));
    }

    /**
     * What a refusal of a cancel that would cancel linked registrations tells its caller: which go with
     * it, and that confirming cancels them all. A person is told of their own; an admin of the person's.
     *
     * @param  list<array{id: string, eventId: string, eventTitle: string, startsOn: string, link: string}>  $linked  The linked registrations, as the refusal carries them; never empty where it is asked.
     * @param  bool  $asAdmin  Whether an admin cancels.
     */
    private static function linkedWords(array $linked, bool $asAdmin): string
    {
        $whose = $asAdmin ? 'their' : 'your';
        $phrases = array_map(static function (array $one) use ($whose): string {
            $day = $one['startsOn'] === '' ? '' : ' on '.(new \DateTimeImmutable($one['startsOn']))->format('l, F j');

            return $one['link'] === RegistrationLink::RestsOnThis->value
                ? "{$whose} registration for {$one['eventTitle']}{$day}"
                : "{$whose} seat in {$one['eventTitle']}{$day}, which this class needs";
        }, $linked);
        $last = array_pop($phrases) ?? '';
        $list = $phrases === [] ? $last : implode(', ', $phrases).' and '.$last;
        $endsOnEarlier = $linked !== [] && $linked[count($linked) - 1]['link'] === RegistrationLink::ThisRestsOn->value;
        $sentence = count($linked) === 1 && ! $endsOnEarlier
            ? "{$list} is linked to this one and would be canceled with it."
            : $list.($endsOnEarlier ? ',' : '').' would be canceled with it.';
        $confirm = count($linked) === 1 ? 'Confirm to cancel both.' : 'Confirm to cancel all '.(count($linked) + 1).'.';

        return ucfirst($sentence).' '.$confirm;
    }

    /**
     * Order back the share of what a succeeded charge paid of a registration's lines, and confirm it, both
     * by the person or the integration key who cancels, or by nobody, the system's own act, where no person stands behind the
     * cancel (PAY-10, EVT-8). Whatever the refund, the order and its confirmation run in a savepoint of
     * their own: a refusal of either undoes them alone, is logged at warning, and nothing goes back, so the
     * money stays on the paid line, where the treasurer's list finds it ({@see RefundsNotMade}).
     *
     * @param  Registration  $registration  The registration.
     * @param  list<InvoiceLine>  $lines  Its lines.
     * @param  list<Charge>  $charges  The charges that paid any of them.
     * @param  int  $percent  The share, in whole percent.
     * @param  ActedBy  $by  Who cancels; the system where no person stands behind it.
     * @param  string  $reason  Why.
     * @param  bool  $whateverTheRefund  Whether a refusal leaves the cancel standing, for the event's own cancel.
     * @return ?RefundOrder Null where nothing goes back.
     *
     * @throws RegistrationRefused Where the refunds part refuses, unless it is whatever the refund.
     */
    private function giveBack(Registration $registration, array $lines, array $charges, int $percent, ActedBy $by, string $reason, bool $whateverTheRefund = false): ?RefundOrder
    {
        if ($percent <= 0) {
            return null;
        }
        $payment = null;
        foreach ($charges as $charge) {
            if ($charge->state === PaymentsChargeState::Succeeded) {
                $payment = Payment::query()->where('reference', $charge->public_id)->first();
            }
        }
        if (! $payment instanceof Payment) {
            return null;
        }
        $left = $this->refunds->leftOf($payment);
        $back = [];
        $total = 0;
        foreach ($this->shareOfLeft($lines, $left, $percent, $payment->currency) as $lineKey => $amount) {
            $back[] = ['lineId' => $lines[$lineKey]->public_id, 'amount' => $amount];
            $total += $amount;
        }
        if ($total <= 0) {
            return null;
        }
        // While the migration that lets a refund order name nobody is pending, the person registered stands
        // for a cancel no person stands behind, as the order's orderer and confirmer.
        $orderer = ! $by->isSystem() || $this->orderedByColumn->allowsNull() ? $by : ActedBy::person(Person::query()->whereKey($registration->person_id)->firstOrFail());
        $ordering = fn (): RefundOrder => $this->orderAndConfirm($registration, $payment, new Money($total, $payment->currency), $back, $orderer, $reason);
        if (! $whateverTheRefund) {
            return $ordering();
        }
        try {
            return $this->connections->connection()->transaction($ordering);
        } catch (RegistrationRefused $refused) {
            $this->log->warning('A registration of a canceled event was canceled and its refund could not be made; the payment waits for the treasurer', ['eventRegistrationId' => $registration->public_id, 'code' => $refused->refusal->code->value]);

            return null;
        }
    }

    /**
     * Give back the share of a person's own cancel (EVT-7, PAY-10): of each source that paid the
     * registration's lines, the share of all it has left of them, worked once and rounded up ({@see self::shareOfLeft()}). Each payment's share is
     * ordered back to the method that paid and confirmed by the person who cancels, in a savepoint of its own,
     * an order whose money becomes credit where it fails later. Where the refunds part refuses it because the
     * money cannot go back there (a payment made outside, a plugin that is gone or off, a company that gives
     * back only the whole), the savepoint is undone and that payment's share of each line becomes credit the
     * person who paid can spend at once ({@see Ledger::creditBack()}); so does the share of what a credit spent
     * paid. A plugin that refused for a moment, installed and not off, refuses the cancel as `unavailable`,
     * so the person tries again and the money goes back to the method. A dispute, and every other refusal, refuses the cancel: the dispute decides (PAY-11). The
     * void and the credit are the system's, as the void of what is still owed is. Every payer of the lines is
     * locked first, ledger locks and then rows in the order of their keys, so what each source has left is read
     * where nothing else gives the same money back.
     *
     * @param  Registration  $registration  The registration, canceled, or changed to a cheaper pricing level.
     * @param  list<InvoiceLine>  $lines  Its lines.
     * @param  \Closure(array<int, int>, string): array<int, int>  $share  What goes back of each line from one
     *                                                                     source, given what the source has left of
     *                                                                     each line by the line's row key and its
     *                                                                     currency, by the line's position in the
     *                                                                     lines ({@see percentShare()}).
     * @param  ActedBy  $by  Who cancels or changes it.
     * @param  string  $reason  Why.
     * @param  string  $creditWords  What a credit given back says first, for the payer.
     * @param  string  $refundWords  What a refund says first, for the payer.
     * @return ?RefundOrder The first refund ordered; null where none is.
     *
     * @throws RegistrationRefused Where the refunds part refuses for any other reason, or a payment is
     *                             disputed, or a payer was merged into another person meanwhile, answered as
     *                             not found, so nothing of the cancel is written.
     */
    private function giveBackOwn(Registration $registration, array $lines, \Closure $share, ActedBy $by, string $reason, string $creditWords = 'Credit from a canceled registration', string $refundWords = 'Registration canceled'): ?RefundOrder
    {
        if ($lines === []) {
            return null;
        }
        try {
            $this->ledger->lockPayersOf($lines);
        } catch (PayerNoLongerStands) {
            throw new RegistrationRefused(StandardRefusals::notFound());
        }
        $lineKeys = array_map(static fn (InvoiceLine $line): int => $line->id, $lines);
        $allocations = PaymentAllocation::query()->whereIn('invoice_line_id', $lineKeys)->orderBy('id')->get();
        $payments = array_values(Payment::query()->whereKey(array_values(array_unique(array_filter($allocations->pluck('payment_id')->all()))))->orderBy('id')->get()->all());
        $left = $this->refunds->leftOfEach($payments);
        $first = null;
        foreach ($payments as $payment) {
            $back = [];
            $total = 0;
            foreach ($share($left[$payment->id] ?? [], $payment->currency) as $lineKey => $amount) {
                $back[] = ['line' => $lines[$lineKey], 'amount' => $amount];
                $total += $amount;
            }
            if ($total <= 0) {
                continue;
            }
            $named = array_map(static fn (array $part): array => ['lineId' => $part['line']->public_id, 'amount' => $part['amount']], $back);
            try {
                $order = $this->connections->connection()->transaction(fn (): RefundOrder => $this->orderAndConfirm($registration, $payment, new Money($total, $payment->currency), $named, $by, $reason, true, $refundWords));
                $first ??= $order;
            } catch (RegistrationRefused $refused) {
                if (! in_array($refused->refusal->code, self::CREDITED_REFUSALS, true) || $this->refunds->isDisputed($payment)) {
                    throw $refused;
                }
                if ($refused->refusal->code === RefusalCode::PluginNotOffered && ! $this->refunds->pluginIsGone($payment)) {
                    // The plugin refused for a moment, and the money can still go back to the method that paid.
                    throw new RegistrationRefused(new Refusal(RefusalCode::Unavailable, 'The payment company can\'t be reached right now, so this registration can\'t be canceled yet. Try again in a few minutes.', 'The plugin that took the payment is installed and not off, but could not be asked now; the money can still go back to it, so no credit is given.'));
                }
                foreach ($back as $part) {
                    $this->creditBack($registration, $part['line'], $part['amount'], $payment, $creditWords);
                }
            }
        }
        // Credit spent on the lines, by whose credit it was, less what was given back of it as credit before.
        $spent = [];
        $newest = [];
        $creditPayers = Credit::query()->whereKey(array_values(array_unique(array_filter($allocations->pluck('credit_id')->all()))))->pluck('payer_person_id', 'id')->all();
        foreach ($allocations as $allocation) {
            if ($allocation->credit_id === null || $allocation->payment_id !== null) {
                continue;
            }
            $payerKey = (int) ($creditPayers[$allocation->credit_id] ?? 0);
            $spent[$payerKey][$allocation->invoice_line_id] = ($spent[$payerKey][$allocation->invoice_line_id] ?? 0) + $allocation->amount;
            $newest[$payerKey] = max($newest[$payerKey] ?? 0, (int) $allocation->credit_id);
        }
        if ($spent !== []) {
            foreach (Credit::query()->whereIn('given_back_of_line_id', $lineKeys)->whereNull('from_payment_id')->whereNull('from_line_id')->whereIn('payer_person_id', array_keys($spent))->get() as $given) {
                $spent[$given->payer_person_id][(int) $given->given_back_of_line_id] = ($spent[$given->payer_person_id][(int) $given->given_back_of_line_id] ?? 0) - $given->amount;
            }
        }
        foreach ($spent as $payerKey => $ofLines) {
            $credit = Credit::query()->whereKey($newest[$payerKey])->firstOrFail();
            foreach ($share($ofLines, $credit->currency) as $lineKey => $amount) {
                $this->creditBack($registration, $lines[$lineKey], $amount, $credit, $creditWords);
            }
        }

        return $first;
    }

    /**
     * The event's share of what one source has left of a registration's lines (EVT-7): worked once, on all
     * the source has left of the lines together, rounded up to the minor unit in the member's favor (PAY-38),
     * and divided among the lines by what each has left, so that the parts add up to it and no line gives
     * back more than it has left. The units left over by the division go first to the line with the most
     * left, and between lines with as much left, to the line made first.
     *
     * @param  list<InvoiceLine>  $lines  The registration's lines.
     * @param  array<int, int>  $left  What the source has left of each line, in minor units, by the line's row key.
     * @param  int  $percent  The share, in whole percent, from 0 to 100.
     * @param  string  $currency  The source's currency.
     * @return array<int, int> What goes back of each line given anything, in minor units, by the line's
     *                         position in the lines, in their order.
     */
    private function shareOfLeft(array $lines, array $left, int $percent, string $currency): array
    {
        $weights = [];
        foreach ($lines as $position => $line) {
            $weights[$position] = max(0, $left[$line->id] ?? 0);
        }
        $all = new Money(array_sum($weights), $currency);
        $share = $all->fraction($percent, 100, Rounding::Ceiling);
        $order = array_keys($weights);
        usort($order, static fn (int $one, int $other): int => [$weights[$other], $lines[$one]->id] <=> [$weights[$one], $lines[$other]->id]);
        $back = [];
        foreach (Allocation::of($share, $weights, $order, $weights) as $position => $part) {
            if ($part->amount > 0) {
                $back[$position] = $part->amount;
            }
        }

        return $back;
    }

    /**
     * The share of a cancel, by the event's terms, as {@see giveBackOwn()} asks it of each source.
     *
     * @param  list<InvoiceLine>  $lines  The registration's lines.
     * @param  int  $percent  The share, in whole percent, from 0 to 100.
     * @return \Closure(array<int, int>, string): array<int, int>
     */
    private function percentShare(array $lines, int $percent): \Closure
    {
        return fn (array $left, string $currency): array => $percent <= 0 ? [] : $this->shareOfLeft($lines, $left, $percent, $currency);
    }

    /**
     * The amounts that go back of each line, taken from the sources in the order {@see giveBackOwn()} asks
     * them, each source giving back no more of a line than it has left of it, until each line's amount is
     * given back (EVT-44): the first payment first, then the credit spent.
     *
     * @param  list<InvoiceLine>  $lines  The registration's lines.
     * @param  array<int, int>  $amounts  What goes back of each line in all, in minor units, by the line's row key.
     * @return \Closure(array<int, int>, string): array<int, int>
     */
    private static function amountShare(array $lines, array $amounts): \Closure
    {
        $remaining = $amounts;

        return static function (array $left, string $currency) use ($lines, &$remaining): array {
            $back = [];
            foreach ($lines as $position => $line) {
                $amount = min(max(0, $remaining[$line->id] ?? 0), max(0, $left[$line->id] ?? 0));
                if ($amount > 0) {
                    $back[$position] = $amount;
                    $remaining[$line->id] -= $amount;
                }
            }

            return $back;
        };
    }

    /**
     * Give back part of what was paid of a registration's lines, inside the open transaction, as a person's
     * own cancel gives back its share (EVT-44, EVT-7): to the method that paid, each payment's part ordered
     * back and confirmed by whoever changes it, and as credit the payer can spend at once where it cannot go
     * back there, and for what a credit spent paid.
     *
     * @param  Registration  $registration  The registration, its row locked.
     * @param  array<int, int>  $amounts  What goes back of each line, in minor units, by the line's row key.
     * @param  ActedBy  $by  Who changes it.
     * @param  string  $reason  Why, for the payer.
     * @return ?RefundOrder The first refund ordered; null where everything went back as credit, or nothing went back.
     *
     * @throws RegistrationRefused Where the refunds part refuses for a reason that gives no credit, a payment
     *                             is disputed, or a payer no longer stands, so nothing of the change is written.
     */
    public function giveBackPart(Registration $registration, array $amounts, ActedBy $by, string $reason): ?RefundOrder
    {
        $lines = array_values(array_filter($this->reader->linesOf($registration), static fn (InvoiceLine $line): bool => ($amounts[$line->id] ?? 0) > 0));
        if ($lines === []) {
            return null;
        }

        return $this->giveBackOwn($registration, $lines, self::amountShare($lines, $amounts), $by, $reason, 'Credit from a change of option', 'Option changed');
    }

    /**
     * Give back as credit to spend what one source paid of a registration's line, the system's own act.
     *
     * @param  Registration  $registration  The registration.
     * @param  InvoiceLine  $line  The line.
     * @param  int  $amount  How much, in minor units.
     * @param  Payment|Credit  $from  The payment that paid it, or a credit spent on it.
     * @param  string  $words  What the credit says first, for the payer.
     *
     * @throws RegistrationRefused Where the ledger refuses, so nothing of the cancel is written.
     */
    private function creditBack(Registration $registration, InvoiceLine $line, int $amount, Payment|Credit $from, string $words): void
    {
        $invoice = Invoice::query()->whereKey($line->invoice_id)->firstOrFail();
        $credited = $this->ledger->creditBack($invoice, $line, $amount, $from, mb_substr("{$words}: {$line->words}", 0, 500), ActedBy::system());
        if ($credited instanceof Refusal) {
            throw new RegistrationRefused($credited);
        }
        $this->log->info('What a registration gave back is held as credit', ['eventRegistrationId' => $registration->public_id, 'invoiceLineId' => $line->public_id, 'amount' => $amount]);
    }

    /**
     * Order a refund of what goes back of a registration's lines, and confirm it.
     *
     * @param  Registration  $registration  The registration.
     * @param  Payment  $payment  The payment that paid them.
     * @param  Money  $total  What goes back in all.
     * @param  list<array{lineId: string, amount: int}>  $back  What goes back of each line.
     * @param  ActedBy  $orderer  Who orders and confirms it.
     * @param  string  $reason  Why the registration was canceled.
     * @param  bool  $creditOnFailure  Whether what it gives back becomes credit the payer can spend where it fails later, as for a person's own cancel.
     * @param  string  $words  What the refund says first, for the payer.
     *
     * @throws RegistrationRefused Where the refunds part refuses the order or its confirmation.
     */
    private function orderAndConfirm(Registration $registration, Payment $payment, Money $total, array $back, ActedBy $orderer, string $reason, bool $creditOnFailure = false, string $words = 'Registration canceled'): RefundOrder
    {
        $order = $this->refunds->order($payment, $total, $back, mb_substr($words.': '.$reason, 0, 500), $orderer, creditOnFailure: $creditOnFailure);
        if ($order instanceof Refusal) {
            throw new RegistrationRefused($order);
        }
        $confirmed = $this->refunds->confirm($order, $orderer);
        if ($confirmed instanceof Refusal) {
            throw new RegistrationRefused($confirmed);
        }
        $this->log->info('Refund ordered for a registration', ['eventRegistrationId' => $registration->public_id, 'refundOrderId' => $confirmed->public_id]);

        return $confirmed;
    }

    /**
     * The charges that pay any of some lines, the oldest first.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @return list<Charge>
     */
    private function chargesOf(array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        $chargeKeys = ChargeLine::query()->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $lines))->pluck('charge_id')->all();

        return array_values(Charge::query()->whereKey(array_values(array_unique($chargeKeys)))->orderBy('id')->get()->all());
    }

    /**
     * Write a registration canceled, which frees its seat, and announce it. Beside the moment it was
     * canceled is written, once, the moment its full refund ran to then, or that moment itself where its
     * full refund had no end, so whether it came in time is judged by the terms it was made under whatever
     * the event does afterwards (EVT-8). Nothing of that is written while its column's migration is pending.
     *
     * @param  Registration  $registration  The registration, its row locked or its charge's.
     * @param  ActedBy  $by  Who canceled it.
     * @param  string  $reason  Why.
     * @param  RegistrationTerms  $terms  The terms that held for it until this moment.
     */
    private function markCanceled(Registration $registration, ActedBy $by, string $reason, RegistrationTerms $terms): void
    {
        $now = CarbonImmutable::instance($this->days->now());
        $registration->fill([
            'canceled_at' => $now,
            ...$this->keyColumns->columns($by, 'event_registrations', 'canceled'),
            'cancel_reason' => mb_substr($reason, 0, 500),
            ...($this->fullRefundColumn->isThere() ? ['full_refund_until' => $terms->fullRefundUntil === null ? $now : CarbonImmutable::instance($terms->fullRefundUntil)] : []),
        ]);
        $registration->save();
        $this->hooks->announce(HookName::RegistrationCanceled, $this->about($registration));
    }

    /**
     * Void what is still owed of a registration's lines, so nobody is chased for a seat they no longer hold.
     *
     * @param  Registration  $registration  The registration, canceled.
     * @param  string  $reason  Why, for the payer.
     * @param  ActedBy  $by  The admin or the integration key who canceled it; the system for the person's own cancel or the system's.
     */
    private function voidOwed(Registration $registration, string $reason, ActedBy $by): void
    {
        $lines = $this->reader->linesOf($registration);
        if ($lines === []) {
            return;
        }
        $this->voidLines($lines, $reason, $by, ['eventRegistrationId' => $registration->public_id]);
    }

    /**
     * Void what is still owed of some lines, each on its own invoice, or, where asked, the whole of each line
     * that still owes, so what credit paid of it comes back to the payer as credit (PAY-32): a charge that
     * failed paid nothing of it, so only credit did. A void the ledger refuses is logged at warning and the
     * rest go on.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @param  string  $reason  Why, for the payer.
     * @param  ActedBy  $by  Who voids them.
     * @param  array<string, string>  $about  What the log names beside a refusal.
     * @param  bool  $whole  Whether a line that still owes is voided whole, not by what it owes alone.
     */
    private function voidLines(array $lines, string $reason, ActedBy $by, array $about, bool $whole = false): void
    {
        if ($lines === []) {
            return;
        }
        $figures = $this->ledgerReader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $invoices = [];
        foreach ($lines as $line) {
            $owed = $figures[$line->id]->owed();
            if ($owed > 0 && ! $figures[$line->id]->void) {
                $invoice = $invoices[$line->invoice_id] ??= Invoice::query()->whereKey($line->invoice_id)->firstOrFail();
                $voided = $this->ledger->adjust($invoice, $line, LedgerAdjustmentType::Void, $whole ? $figures[$line->id]->total - $figures[$line->id]->voided : $owed, $reason, $by);
                if ($voided instanceof Refusal) {
                    $this->log->warning('A line was not voided', [...$about, 'invoiceLineId' => $line->public_id, 'code' => $voided->code->value]);
                }
            }
        }
    }

    /**
     * What a hook about a registration names.
     *
     * @param  Registration  $registration  The registration.
     * @return array<string, string|int|bool|null>
     */
    private function about(Registration $registration): array
    {
        return [
            'eventRegistrationId' => $registration->public_id,
            'eventId' => (string) Event::query()->whereKey($registration->event_id)->value('public_id'),
            'personId' => (string) Person::query()->whereKey($registration->person_id)->value('public_id'),
        ];
    }

    /**
     * Hold a way in that only an import run may take, as the ledger's import writer holds its own.
     *
     * @throws \LogicException When anyone but an import run acts.
     */
    private function heldToImport(): void
    {
        if ($this->actors->current()?->origin !== ActorOrigin::Import) {
            throw new \LogicException('Only an import run brings or cancels a registration as its source holds it.');
        }
    }

    /**
     * An event's title as a line or a charge repeats it.
     *
     * @param  Event  $event  The event.
     */
    private function title(Event $event): string
    {
        return mb_substr($this->events->rulesOf($event)->title, 0, self::TITLE_LENGTH);
    }
}
