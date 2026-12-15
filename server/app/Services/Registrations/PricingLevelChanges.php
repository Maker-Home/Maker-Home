<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Enums\Purchases\PurchaseType;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\PricingLevelChangeCharge;
use App\Models\Registrations\PricingLevelChangePurchase;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\Charger;
use App\Services\Purchases\Purchases;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionSeats;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PaidLine;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\ShownTotal;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeOrder;
use App\Support\Purchases\NewPurchase;
use App\Support\Purchases\PurchaseSubject;
use App\Support\Refusal;
use App\Support\Registrations\PricingLevelChanged;
use App\Support\Registrations\PricingLevelChangeQuote;
use App\Support\Registrations\RegistrationRefused;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\SeatsTaken;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Changing the pricing level of a registration (docs/design.md EVT-44): the one rule of who may change it
 * and until when, what a change costs or gives back, and the change itself.
 *
 * A person changes their own registration, their child's, or one they registered and paid for, until the
 * number of hours before the session starts that the session sets, and never where it sets none. An
 * admin who manages events, and an instructor of the class for a person on their roster, change it until
 * the session's attendance is submitted. Either way the registration stands, its session is not canceled, the
 * session offers several levels, the new level is offered and is not sold out, and no payment for the
 * registration is going through.
 *
 * The new level is priced as it would be for the person today, and the discount code the registration was
 * priced with is worked again on the new prices (PAY-17). Its seat and its materials fee are each set
 * against what the registration's lines of that type stand at, tax included. Where nothing costs more, the
 * level changes at once and what costs less goes back as a person's own cancel gives back a part: to the
 * method that paid, and as credit the payer can spend at once where it cannot go back. Where anything costs
 * more, nothing changes yet. Where the caller sends the amount they were shown, the difference is charged
 * to the payer's saved method at once, as a registration is: an invoice of the difference is raised to the
 * payer, their credit is spent on it first, and the rest is charged; the new level's number is held while
 * the charge is not settled, the registration takes the new level in the transaction that pays the invoice
 * ({@see recordPaid()}), and a charge that fails voids the invoice and lets the held number go
 * ({@see chargeEnded()}). Otherwise a purchase of its own type is opened for the difference, payable by its
 * buyer, the registration's payer, which holds a seat of the new level's number while it is open; the
 * registration takes the new level in the transaction that completes the purchase
 * ({@see PricingLevelChangePurchaseType}). Either way what costs less is given back then. Nobody ever owes
 * for a change.
 *
 * A change made by an admin or an instructor tells the person, naming who made it.
 */
final readonly class PricingLevelChanges
{
    /** The field a refusal names. */
    public const string FIELD = 'pricingLevelId';

    /** The counter of the seats of a level that the open purchases of changes hold ({@see SeatsTaken}). */
    public const string HELD_SEATS = 'pricingLevelChanges';

    /** The typed details a purchase of a change keeps: whether an admin or an instructor opened it. */
    public const string BY_STAFF = 'byStaff';

    /** The typed details a purchase of a change keeps: who opened it, by public id, or null for a key. */
    public const string CHANGED_BY = 'changedBy';

    /** What starts the origin key of the charge of a change paid with the saved method, before the change's public id. */
    public const string ORIGIN_KEY_PREFIX = 'pricingLevelChange:';

    /** The charges that are settled, after which a change paid with the saved method holds no seat. */
    private const array SETTLED = [PaymentsChargeState::Succeeded, PaymentsChargeState::Failed, PaymentsChargeState::Dropped];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  PricingLevelChangeRules  $rules  The one rule, and what a change costs or gives back.
     * @param  SessionRepository  $sessions  A session's rules.
     * @param  RegistrationReader  $reader  A registration's lines.
     * @param  SeatsTaken  $seats  The seats of each level taken, held ones among them.
     * @param  LedgerReader  $ledgerReader  What each line still owes.
     * @param  Registrations  $registrations  Gives back part of what was paid.
     * @param  Purchases  $purchases  Opens and lets go a purchase of the difference.
     * @param  SessionDays  $days  The moment now.
     * @param  SettingsReader  $settings  How long a purchase holds its seat.
     * @param  Dispatcher  $jobs  Pushes the notice to the person.
     * @param  LoggerInterface  $log  The log.
     * @param  Ledger  $ledger  Raises the invoice of a difference paid with the saved method, spends the payer's credit on it, and voids it when its charge fails.
     * @param  Charger  $charger  Orders the charge of the saved method.
     * @param  PriceQuotes  $quotes  Prices the difference for its invoice.
     * @param  MembershipDays  $today  The day an invoice is raised on.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PricingLevelChangeRules $rules,
        private SessionRepository $sessions,
        private RegistrationReader $reader,
        private SeatsTaken $seats,
        private LedgerReader $ledgerReader,
        private Registrations $registrations,
        private Purchases $purchases,
        private SessionDays $days,
        private SettingsReader $settings,
        private Dispatcher $jobs,
        private LoggerInterface $log,
        private Ledger $ledger,
        private Charger $charger,
        private PriceQuotes $quotes,
        private MembershipDays $today,
    ) {}

    /**
     * Change a registration to another pricing level: at once where nothing costs more, giving back what
     * costs less; otherwise, the registration keeping its level, by charging the difference to the payer's
     * saved method where the amount shown is sent, and by opening a purchase of the difference where it is not.
     * Inside one transaction, under the session's lock and then the registration's, the order every path that
     * takes a seat keeps, so of two changes wanting the last seat of a level one has it.
     *
     * @param  Registration  $registration  The registration.
     * @param  string  $levelId  The public id of the level it changes to.
     * @param  ActedBy  $by  Who changes it: a person, or an integration key, which changes it as an admin does.
     * @param  bool  $byStaff  Whether it is changed as an admin or an instructor.
     * @param  ?Person  $starter  The person who changes it; null for a key alone.
     * @param  string  $callerAddress  The caller's address, which a purchase is counted by.
     * @param  ?Money  $expected  The amount the caller was shown to charge the payer's saved method, their credit taken off; null to open a purchase of the difference instead.
     * @return PricingLevelChanged|Refusal A refusal of {@see decide()}; `unknownReference` naming
     *                                     `pricingLevelId` for a level the session does not offer; `invalidArgument`
     *                                     naming it for the level it holds; `pricingLevelSoldOut`;
     *                                     `paymentUnderWay` while a payment for it is going through; what the
     *                                     price quote, the refunds part and the purchases part refuse;
     *                                     `priceChanged` where what the saved method would be charged is not
     *                                     the amount shown; what the ledger and the charger refuse,
     *                                     `noSavedMethod` among them.
     */
    public function change(Registration $registration, string $levelId, ActedBy $by, bool $byStaff, ?Person $starter, string $callerAddress, ?Money $expected = null): PricingLevelChanged|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($registration, $levelId, $by, $byStaff, $starter, $callerAddress, $expected): PricingLevelChanged {
                $session = Session::query()->whereKey($registration->session_id)->lockForUpdate()->firstOrFail();
                $stored = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
                $rules = $this->sessions->rulesOf($session);
                $rule = $this->rules->decide($stored, $session, $rules, $this->rules->startOf($stored, $session), $byStaff, $this->days->now());
                if ($rule->refusal !== null) {
                    throw new RegistrationRefused($rule->refusal);
                }
                $level = $rules->level($levelId);
                if ($level === null || $level->retired) {
                    throw new RegistrationRefused(new Refusal(RefusalCode::UnknownReference, 'That option is not offered any more. Choose another.', 'The pricing level named is not one the event offers.', [self::FIELD => 'Not an option of this event.']));
                }
                if ($level->key === $stored->pricing_level_id) {
                    throw new RegistrationRefused(StandardRefusals::invalidArgument([self::FIELD => 'This is the option you have.'], 'The registration holds this pricing level already.'));
                }
                $underWay = $this->underWayOf($stored);
                if ($underWay !== null) {
                    throw new RegistrationRefused($underWay);
                }
                $this->letGoOpen($stored);
                $left = SessionSeats::levelLeft($level, $this->seats->ofLevels([$session->id])[$session->id] ?? []);
                if ($left !== null && $left < 1) {
                    $words = 'That option is sold out. Choose another.';
                    throw new RegistrationRefused(new Refusal(RefusalCode::PricingLevelSoldOut, $words, "Seats left of the level: {$left}.", [self::FIELD => $words]));
                }
                $quote = $this->rules->quote($stored, $session, $rules, $level);
                if ($quote instanceof Refusal) {
                    throw new RegistrationRefused($quote);
                }
                if ($quote->toPay === []) {
                    $shown = $expected === null ? null : ShownTotal::refusal($expected, 0, $stored->price_currency);
                    if ($shown !== null) {
                        throw new RegistrationRefused($shown);
                    }

                    return $this->changeNow($stored, $session, $level, $quote, $by, $byStaff, $starter);
                }
                if ($expected !== null) {
                    return $this->chargeSaved($stored, $session, $level, $quote, $by, $byStaff, $starter, $expected);
                }

                return $this->openPurchase($stored, $session, $level, $quote, $byStaff, $starter, $callerAddress);
            });
        } catch (RegistrationRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Take the new level a paid purchase of a change bought, in the transaction that completes it, and give
     * back what costs less, priced again now. Asked by {@see PricingLevelChangePurchaseType::afterPlaced()}.
     *
     * @param  PricingLevelChangePurchase  $change  The change the purchase paid for.
     * @param  ?Person  $changedBy  Who opened the purchase; null for a key alone.
     * @param  bool  $byStaff  Whether an admin or an instructor opened it, so the person is told.
     *
     * @throws RegistrationRefused Where the refunds part refuses, so the purchase's own path keeps the payment.
     */
    public function takePaid(PricingLevelChangePurchase $change, ?Person $changedBy, bool $byStaff): void
    {
        $this->take(Registration::query()->whereKey($change->registration_id)->lockForUpdate()->firstOrFail(), $change->to_pricing_level_id, $changedBy, $byStaff);
    }

    /**
     * Take the new level of a change paid with the saved method, once every line of its invoice is paid in
     * full, inside the payment's transaction, or the invoice's where the payer's credit paid it: asked by the
     * handler of a registration's paid line ({@see RegistrationPaidLines}). A line of no such change, and a
     * change taken already, are left as they are. It writes, pushes and refuses nothing.
     *
     * @param  PaidLine  $paid  The line paid in full.
     *
     * @throws RegistrationRefused Where the refunds part refuses what costs less, so the ledger keeps the payment as it does for any handler that throws.
     */
    public function recordPaid(PaidLine $paid): void
    {
        $change = PricingLevelChangeCharge::query()->where('invoice_id', $paid->line->invoice_id)->first();
        if ($change === null) {
            return;
        }
        $stored = Registration::query()->whereKey($change->registration_id)->lockForUpdate()->firstOrFail();
        if ($stored->pricing_level_id !== $change->from_pricing_level_id || $stored->canceled_at !== null) {
            return;
        }
        $lines = InvoiceLine::query()->where('invoice_id', $change->invoice_id)->pluck('id')->all();
        foreach ($this->ledgerReader->figures(array_values(array_map(intval(...), $lines))) as $figures) {
            if (! $figures->paidInFull) {
                return;
            }
        }
        $charge = $change->charge_id === null ? null : Charge::query()->whereKey($change->charge_id)->first();
        $changedBy = $charge?->ordered_by_person_id === null ? null : Person::query()->whereKey($charge->ordered_by_person_id)->first();
        $this->take($stored, $change->to_pricing_level_id, $changedBy, $change->by_staff);
        $this->log->info('A registration took the pricing level its saved method paid for', ['registrationId' => $stored->public_id, 'pricingLevelChangeId' => $change->public_id]);
    }

    /**
     * What follows the charge of a change paid with the saved method once it ends: where it failed or was
     * dropped, the invoice of the difference is voided whole, so nothing is owed, the registration keeps
     * its level, and the payer is told why, by a job pushed in this transaction, so a change rolled back
     * tells nobody; the seat of the new level it held is let go with the charge's state. A charge that
     * succeeded is followed by the handler of its lines ({@see recordPaid()}). Told by the charge worker
     * inside the transaction that records the outcome.
     *
     * @param  Charge  $charge  The charge, settled.
     */
    public function chargeEnded(Charge $charge): void
    {
        if (! in_array($charge->state, [PaymentsChargeState::Failed, PaymentsChargeState::Dropped], true)) {
            return;
        }
        $change = PricingLevelChangeCharge::query()->where('charge_id', $charge->id)->first();
        $invoice = $change === null ? null : Invoice::query()->whereKey($change->invoice_id)->first();
        if ($change === null || $invoice === null) {
            return;
        }
        $voided = $this->ledger->voidWhole($invoice, 'The option did not change, as the charge for it did not go through.');
        if ($voided instanceof Refusal) {
            $this->log->error('The invoice of a failed change of option was not voided', ['pricingLevelChangeId' => $change->public_id, 'invoiceId' => $invoice->public_id, 'code' => $voided->code->value]);
        }
        $registrationId = Registration::query()->whereKey($change->registration_id)->value('public_id');
        if (is_string($registrationId)) {
            $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::LEVEL_CHANGE_FAILED, $registrationId, $change->public_id));
        }
        $this->log->info('A change of option failed, its charge did not go through', ['pricingLevelChangeId' => $change->public_id, 'chargeId' => $charge->public_id, 'state' => $charge->state->value]);
    }

    /**
     * Take a level paid for: the registration takes it and its seat price, what costs less is given back,
     * priced again now, and the person is told where an admin or an instructor changed it.
     *
     * @param  Registration  $stored  The registration, locked.
     * @param  int  $levelKey  The row key of the level it takes.
     * @param  ?Person  $changedBy  Who asked the change; null for a key alone.
     * @param  bool  $byStaff  Whether an admin or an instructor asked it.
     *
     * @throws RegistrationRefused Where the refunds part refuses.
     */
    private function take(Registration $stored, int $levelKey, ?Person $changedBy, bool $byStaff): void
    {
        $session = Session::query()->whereKey($stored->session_id)->firstOrFail();
        $rules = $this->sessions->rulesOf($session);
        $level = $rules->levelOfKey($levelKey) ?? throw new \LogicException('A change names a level of its event.');
        $quote = $this->rules->quote($stored, $session, $rules, $level, true);
        $back = $quote instanceof Refusal ? [] : $quote->back;
        $stored->pricing_level_id = $level->key;
        if (! $stored->without_charge && ! $quote instanceof Refusal && $quote->seatPrice !== null) {
            $stored->price_amount = $quote->seatPrice->amount;
        }
        $stored->save();
        if ($back !== []) {
            $this->registrations->giveBackPart($stored, $back, $changedBy === null ? ActedBy::system() : ActedBy::person($changedBy), 'The registration changed to another option.');
        }
        $this->changed($stored, $byStaff, $changedBy);
    }

    /**
     * Whether a registration's lines are being paid now, or a purchase of a change of it is: then nothing
     * changes it, as nothing cancels it (EVT-7).
     *
     * @param  Registration  $registration  The registration.
     * @param  ?Purchase  $except  A purchase of a change left out, as the one being paid asks; null for none.
     * @return ?Refusal `paymentUnderWay`; null where nothing is being paid.
     */
    public function underWayOf(Registration $registration, ?Purchase $except = null): ?Refusal
    {
        $lines = $this->reader->linesOf($registration);
        $unsettled = false;
        if ($lines !== []) {
            $chargeKeys = ChargeLine::query()->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $lines))->pluck('charge_id')->all();
            $unsettled = $chargeKeys !== [] && Charge::query()->whereKey(array_values(array_unique($chargeKeys)))
                ->whereNotIn('state', [PaymentsChargeState::Succeeded->value, PaymentsChargeState::Failed->value, PaymentsChargeState::Dropped->value])->exists();
            foreach ($this->ledgerReader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines)) as $figures) {
                $unsettled = $unsettled || ($figures->owed() > 0 && ! $figures->void);
            }
        }
        foreach ($this->openOf($registration) as $purchase) {
            $unsettled = $unsettled || ($purchase->id !== $except?->id && $this->purchases->chargeUnderWay($purchase));
        }

        return $unsettled ? new Refusal(RefusalCode::PaymentUnderWay, 'The payment for this registration is still going through. Try again in a few minutes.', 'A charge for its lines, or for a purchase of a change of its pricing level, is not yet settled, or a line of it is still owed.') : null;
    }

    /**
     * The seats of each level that the open purchases of changes hold at some sessions: one for each purchase
     * while it is open, until its time or while a charge for it is not settled, of the level it changes to;
     * and one for each change paid with the saved method while its charge is not settled.
     * Worked out when asked and never stored.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, array<int, int>> By the sessions' row keys, then by the levels' row keys; a session or a level none holds is left out.
     */
    public function heldSeatsByLevel(array $sessionKeys): array
    {
        if ($sessionKeys === []) {
            return [];
        }
        $held = [];
        $charged = PricingLevelChangeCharge::query()
            ->join('charges', 'charges.id', '=', 'pricing_level_change_charges.charge_id')
            ->whereIn('pricing_level_change_charges.session_id', $sessionKeys)
            ->whereNotIn('charges.state', array_map(static fn (PaymentsChargeState $state): string => $state->value, self::SETTLED))
            ->selectRaw('pricing_level_change_charges.session_id, pricing_level_change_charges.to_pricing_level_id, count(*) as held')
            ->groupBy('pricing_level_change_charges.session_id', 'pricing_level_change_charges.to_pricing_level_id')->toBase();
        // One statement for both: the open purchases of changes, and the changes whose charge is not settled.
        foreach ($this->purchases->openNow()
            ->join('pricing_level_change_purchases', 'pricing_level_change_purchases.purchase_id', '=', 'purchases.id')
            ->whereIn('pricing_level_change_purchases.session_id', $sessionKeys)
            ->selectRaw('pricing_level_change_purchases.session_id, pricing_level_change_purchases.to_pricing_level_id, count(*) as held')
            ->groupBy('pricing_level_change_purchases.session_id', 'pricing_level_change_purchases.to_pricing_level_id')->toBase()->unionAll($charged)->get() as $row) {
            /** @var object{session_id: int, to_pricing_level_id: int, held: int|string} $row */
            $held[(int) $row->session_id][(int) $row->to_pricing_level_id] = ($held[(int) $row->session_id][(int) $row->to_pricing_level_id] ?? 0) + (int) $row->held;
        }

        return $held;
    }

    /**
     * Change it now, nothing costing more: take the level and its seat price, give back what costs less, and
     * tell the person where an admin or an instructor changed it.
     *
     * @param  Registration  $stored  The registration, locked.
     * @param  Session  $session  Its session, locked.
     * @param  PricingLevelDetails  $level  The level it changes to.
     * @param  PricingLevelChangeQuote  $quote  What the change gives back.
     * @param  ActedBy  $by  Who changes it.
     * @param  bool  $byStaff  Whether an admin or an instructor changes it.
     * @param  ?Person  $starter  The person who changes it; null for a key alone.
     *
     * @throws RegistrationRefused Where the refunds part refuses, so nothing of the change is written.
     */
    private function changeNow(Registration $stored, Session $session, PricingLevelDetails $level, PricingLevelChangeQuote $quote, ActedBy $by, bool $byStaff, ?Person $starter): PricingLevelChanged
    {
        $stored->pricing_level_id = $level->key;
        if ($quote->seatPrice !== null) {
            $stored->price_amount = $quote->seatPrice->amount;
        }
        $stored->save();
        $creditBefore = $this->creditOf($stored);
        $refund = $quote->back === [] ? null : $this->registrations->giveBackPart($stored, $quote->back, $by->isKey() ? ActedBy::system() : $by, 'The registration changed to another option.');
        $held = $this->creditOf($stored)->minus($creditBefore);
        $toMethod = $quote->givenBack->minus($held);
        $this->changed($stored, $byStaff, $starter);
        $this->log->info('A registration changed to another pricing level', ['registrationId' => $stored->public_id, 'sessionId' => $session->public_id, 'refundOrderId' => $refund?->public_id]);

        return new PricingLevelChanged($stored, $toMethod->isZero() ? null : $toMethod, $held->isZero() ? null : $held, null);
    }

    /**
     * Charge what the change costs more to the payer's saved method, as a registration is charged (EVT-3):
     * the difference is priced for its invoice, held to the amount shown, the payer's credit taken off, and
     * raised to the payer; the change is written with the invoice, their credit is spent on it first, and
     * the rest is charged. The registration keeps its level until the invoice is paid ({@see recordPaid()}),
     * at once where the credit paid it whole. The charge is the payer's own where they ask it, and ordered
     * for them by whoever else does.
     *
     * @param  Registration  $stored  The registration, locked.
     * @param  Session  $session  Its session, locked.
     * @param  PricingLevelDetails  $level  The level it changes to.
     * @param  PricingLevelChangeQuote  $quote  What the change costs.
     * @param  ActedBy  $by  Who asks it.
     * @param  bool  $byStaff  Whether an admin or an instructor asks it.
     * @param  ?Person  $starter  The person who asks it; null for a key alone.
     * @param  Money  $expected  The amount the caller was shown, the payer's credit taken off.
     *
     * @throws RegistrationRefused Where the price quote, the amount shown, the ledger or the charger refuses.
     */
    private function chargeSaved(Registration $stored, Session $session, PricingLevelDetails $level, PricingLevelChangeQuote $quote, ActedBy $by, bool $byStaff, ?Person $starter, Money $expected): PricingLevelChanged
    {
        $payer = $this->rules->payerOf($stored, $this->reader->linesOf($stored));
        $priced = $this->quotes->quote(new PriceRequest($quote->toPay, $this->today->today(), $payer->public_id));
        if ($priced instanceof Refusal) {
            throw new RegistrationRefused($priced);
        }
        $total = array_sum(array_map(static fn (PricedLine $line): int => $line->total()->amount, $priced));
        $credit = $this->ledger->creditToApply($payer, $total);
        if ($credit instanceof Refusal) {
            throw new RegistrationRefused($credit);
        }
        $shown = ShownTotal::refusal($expected, max(0, $total) - $credit, $stored->price_currency);
        if ($shown !== null) {
            throw new RegistrationRefused($shown);
        }
        $invoice = $this->ledger->raise(new NewInvoice($payer, LedgerInvoiceType::Registration, $priced, $this->today->today(), chargeOrdered: true));
        if ($invoice instanceof Refusal) {
            throw new RegistrationRefused($invoice);
        }
        $change = new PricingLevelChangeCharge([
            'registration_id' => $stored->id,
            'session_id' => $session->id,
            'from_pricing_level_id' => $stored->pricing_level_id,
            'to_pricing_level_id' => $level->key,
            'invoice_id' => $invoice->id,
            'charge_id' => null,
            'by_staff' => $byStaff,
        ]);
        $change->save();
        // The payer's credit is spent on it first; where it pays the invoice whole, the level is taken by the handler of its lines.
        $spent = $credit > 0 ? $this->ledger->spendCredit($invoice, $credit) : 0;
        if ($spent instanceof Refusal) {
            throw new RegistrationRefused($spent);
        }
        $charge = null;
        if ($this->ledgerReader->view($invoice)->owed() > 0) {
            $orderedBy = $by->isPerson($payer) ? null : $by;
            $charge = $this->charger->chargeSavedPaymentMethod(new ChargeOrder($payer, $this->ledgerReader->linesOf($invoice), PaymentsChargeOrigin::SessionPricingLevelChange,
                mb_substr('Change of option for '.$this->sessions->rulesOf($session)->title, 0, ChargeOrder::DESCRIPTION_MAX_LENGTH), $orderedBy === null, self::ORIGIN_KEY_PREFIX.$change->public_id, $orderedBy));
            if ($charge instanceof Refusal) {
                throw new RegistrationRefused($charge);
            }
            $change->charge_id = $charge->id;
            $change->save();
        }
        $this->log->info('A change of a registration to a dearer pricing level charged the saved method', ['registrationId' => $stored->public_id, 'pricingLevelChangeId' => $change->public_id, 'chargeId' => $charge?->public_id]);

        return new PricingLevelChanged(Registration::query()->whereKey($stored->id)->firstOrFail(), null, null, null, $charge);
    }

    /**
     * Open the purchase of what the change costs more, which holds a seat of the new level while it is open.
     *
     * @param  Registration  $stored  The registration, locked.
     * @param  Session  $session  Its session, locked.
     * @param  PricingLevelDetails  $level  The level it changes to.
     * @param  PricingLevelChangeQuote  $quote  What the change costs.
     * @param  bool  $byStaff  Whether an admin or an instructor opens it.
     * @param  ?Person  $starter  The person who opens it; null for a key alone.
     * @param  string  $callerAddress  The caller's address.
     *
     * @throws RegistrationRefused Where the purchases part refuses.
     */
    private function openPurchase(Registration $stored, Session $session, PricingLevelDetails $level, PricingLevelChangeQuote $quote, bool $byStaff, ?Person $starter, string $callerAddress): PricingLevelChanged
    {
        $payer = $this->rules->payerOf($stored, $this->reader->linesOf($stored));
        $expiresAt = $this->days->now()->modify('+'.$this->settings->integer(RegistrationSettings::SEAT_HOLD_SECONDS).' seconds');
        $started = $this->purchases->open(new NewPurchase(
            PurchaseType::SessionPricingLevelChange,
            new PurchaseSubject(PurchaseSubjectType::Event, $session->public_id, mb_substr($this->sessions->rulesOf($session)->title, 0, 200)),
            1,
            $payer,
            null,
            null,
            $quote->toPay,
            false,
            $expiresAt,
            [self::BY_STAFF => $byStaff, self::CHANGED_BY => $starter?->public_id],
            $starter,
            $callerAddress,
        ));
        if ($started instanceof Refusal) {
            throw new RegistrationRefused($started);
        }
        $purchase = $started->view->purchase;
        (new PricingLevelChangePurchase([
            'purchase_id' => $purchase->id,
            'registration_id' => $stored->id,
            'session_id' => $session->id,
            'from_pricing_level_id' => $stored->pricing_level_id,
            'to_pricing_level_id' => $level->key,
        ]))->save();
        $this->log->info('A purchase opened for a change of a registration to a dearer pricing level', ['registrationId' => $stored->public_id, 'purchaseId' => $purchase->public_id]);

        return new PricingLevelChanged($stored, null, null, $started);
    }

    /**
     * The open purchases of changes of a registration.
     *
     * @param  Registration  $registration  The registration.
     * @return list<Purchase>
     */
    private function openOf(Registration $registration): array
    {
        return array_values($this->purchases->openNow()
            ->join('pricing_level_change_purchases', 'pricing_level_change_purchases.purchase_id', '=', 'purchases.id')
            ->where('pricing_level_change_purchases.registration_id', $registration->id)
            ->orderBy('purchases.id')->select('purchases.*')->get()->all());
    }

    /**
     * Let go every open purchase of a change of a registration, so one change asked now stands alone and
     * an earlier one's hold of a seat ends. Asked once {@see underWayOf()} found none being paid.
     *
     * @param  Registration  $registration  The registration, locked.
     */
    private function letGoOpen(Registration $registration): void
    {
        foreach ($this->openOf($registration) as $purchase) {
            $this->purchases->endAsCanceled($this->purchases->locked($purchase));
        }
    }

    /**
     * What the ledger holds as credit given back of a registration's lines, less what refunds took back of it.
     *
     * @param  Registration  $registration  The registration.
     */
    private function creditOf(Registration $registration): Money
    {
        $lines = array_map(static fn (InvoiceLine $line): int => $line->id, $this->reader->linesOf($registration));
        $held = new Money(0, $registration->price_currency);
        if ($lines === []) {
            return $held;
        }
        foreach (Credit::query()->whereIn('given_back_of_line_id', $lines)->pluck('amount')->all() as $amount) {
            $held = $held->plus(new Money((int) $amount, $registration->price_currency));
        }

        return $held;
    }

    /**
     * Tell the person their registration changed, where an admin or an instructor changed it, naming who.
     *
     * @param  Registration  $registration  The registration, changed.
     * @param  bool  $byStaff  Whether an admin or an instructor changed it.
     * @param  ?Person  $by  Who changed it; null for a key alone.
     */
    private function changed(Registration $registration, bool $byStaff, ?Person $by): void
    {
        if ($byStaff) {
            $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::LEVEL_CHANGED, $registration->public_id, ($by->public_id ?? '').'.'.$registration->pricing_level_id.'.'.$this->days->now()->getTimestamp()));
        }
    }
}
