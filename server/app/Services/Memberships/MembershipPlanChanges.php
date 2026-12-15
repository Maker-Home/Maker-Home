<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\HookAnnouncer;
use App\Contracts\Ledger\RefundsUnderWay;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanChangeDirection;
use App\Enums\Memberships\PlanChangeRefundTo;
use App\Enums\Memberships\PlanChangeState;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\Memberships\SendPlanChangeNotice;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\RefundOrders;
use App\Services\Payments\Charger;
use App\Services\People\UnmergedPeople;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\LineFigures;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PaidLine;
use App\Support\Ledger\PayerNoLongerStands;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\ShownTotal;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\Money;
use App\Support\Memberships\PlanChangePreview;
use App\Support\Memberships\PlanChangeRefused;
use App\Support\Payments\ChargeOrder;
use App\Support\Pricing\ChargedTaxRate;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Changes of a membership's plan (docs/design.md MEM-7, PAY-38 to PAY-44, D306): the one place a change is
 * previewed, made, removed, applied and failed.
 *
 * Every change is prorated for today by {@see Proration::change()}, and which way it goes is worked out from
 * that by {@see PlanChangeDirection::of()}. The credit is the present term's line as it stands before tax, by
 * the day from today to the term's end, and never more than the old plan's price gives; the charge is the new
 * plan's price for those days, or for a whole new term from today where the term length changes; the
 * difference is rounded once in the member's favor. A move up or the same takes effect at once, for the
 * member or an admin: the change, one invoice of type `planChange` with its two lines, and where something is
 * owed the charge's order to the payer's saved method, are written in one transaction, and the plan changes
 * when the charge line is paid in full ({@see recordPaid()}). A charge that fails or is dropped voids the
 * invoice whole, so no debt, credit or recovery case is left, marks the change failed, and tells the payer
 * why ({@see chargeEnded()}). A move down is made only by a caller who may change another person's
 * membership, who chooses how it takes effect: at the end of the paid term, when only the change is written,
 * nothing is given back, the billing schedule prices that renewal at the new plan, the daily job marks it
 * applied, and until then it can be removed; or now, when its invoice is raised as for a move up, its credit
 * line pays its charge line at once, and the rest is left to the payer as credit, of which as much as the
 * payment that paid the present term can take is refunded to its method in the same act: the refund's order
 * is made and confirmed with the change, it pays out that credit and not the term's line, the credit is held
 * while it is under way, and a refund that fails leaves the credit to spend and the plan as changed. Canceling or ending the
 * membership removes a change scheduled ({@see ScheduledPlanChanges}). While a free month covers the present
 * term, any change, up, down or the same, of plan or of term, is taken as a change at the end of that term,
 * whatever way was asked, and charges and gives back nothing, so a free month is never charged for and never
 * becomes credit (PAY-73); the months left wait for the renewals after it. A change of term length made at once
 * starts the new term today: that day becomes the account's billing day, and the membership is paid through
 * the new term's last day.
 *
 * Every write takes the people first and then the membership's row for update, the order a merge and a
 * cancellation take them in, so two changes asked at once take turns and the second is refused as waiting
 * behind the first, and a change and a cancel never cross. The database holds one waiting change for one
 * membership as well. A change takes the ledger lock of every payer of the lines that may pay for the
 * present term before those rows, the ledger's one order ({@see Ledger}), and reads no figure of them
 * before it, so a void, a refund or a refund's confirmation of the present line never lands between its
 * pricing and its invoice. The credit line names the present line it
 * gives back part of, which then stands at that much less, so the same days are never given back twice by a
 * void, a refund or a second change in the term, which is worked from the first change's charge line.
 */
final readonly class MembershipPlanChanges
{
    /** The beginning of the origin key of a change's invoice and charge, unique across the parts. */
    public const string ORIGIN_KEY_PREFIX = 'planChange:';

    /** The most characters of the reason a refund's order keeps. */
    private const int MOST_REASON_CHARACTERS = 500;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every write runs in. Its default connection is asked at each call.
     * @param  UnmergedPeople  $people  Locks the people a write names.
     * @param  MembershipStatusService  $statuses  The membership's own standing and its facts.
     * @param  MembershipPlans  $plans  The plan on a day, and the change waiting.
     * @param  HouseholdRepository  $households  Who pays for a household, and who is on it.
     * @param  BillingDays  $billingDays  The billing day of the membership's account, moved by a change of term length.
     * @param  PriceQuotes  $quotes  Prices the two lines.
     * @param  Ledger  $ledger  Raises the invoice, and voids it whole when the charge fails.
     * @param  LedgerReader  $ledgerReader  The present term's line as it stands, and the invoice's lines.
     * @param  Charger  $charger  Orders the charge.
     * @param  MembershipRepository  $memberships  The paid spans a change of term length moves.
     * @param  HookAnnouncer  $hooks  Announces a change in effect.
     * @param  Dispatcher  $jobs  Pushes the notice of a change whose charge failed.
     * @param  MembershipDays  $days  Today.
     * @param  LoggerInterface  $log  The log.
     * @param  RefundOrders  $refunds  How much of a move down made now goes back to the payment method, and its refund's order.
     * @param  RefundsUnderWay  $underWay  Whether a refund of the present term's line is under way.
     * @param  KeyColumns  $keyColumns  Writes who did it, the integration key's column once it is there.
     * @param  PresentTerms  $terms  The present term's line, what it stands at, and the term it pays for.
     * @param  FirstTerms  $firstTerms  Whether its first term waits for a program.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private UnmergedPeople $people,
        private MembershipStatusService $statuses,
        private MembershipPlans $plans,
        private HouseholdRepository $households,
        private BillingDays $billingDays,
        private PriceQuotes $quotes,
        private Ledger $ledger,
        private LedgerReader $ledgerReader,
        private Charger $charger,
        private MembershipRepository $memberships,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private MembershipDays $days,
        private LoggerInterface $log,
        private RefundOrders $refunds,
        private RefundsUnderWay $underWay,
        private KeyColumns $keyColumns,
        private PresentTerms $terms,
        private FirstTerms $firstTerms,
    ) {}

    /**
     * What a change of plan would do, written nowhere (PAY-39).
     *
     * @param  Membership  $membership  The membership.
     * @param  Plan  $to  The plan it would move to.
     * @param  bool  $anyPlan  Whether the caller may choose any plan, as one who may assign memberships may;
     *                         otherwise only a plan sold online.
     * @param  true|Refusal  $mayMoveDown  True where the caller may change another person's membership, and
     *                                     so make a move down; otherwise the refusal a move down is given.
     * @return PlanChangePreview|Refusal What {@see change()} refuses, but for the way and the day it takes effect.
     */
    public function preview(Membership $membership, Plan $to, bool $anyPlan, true|Refusal $mayMoveDown): PlanChangePreview|Refusal
    {
        $refusal = $this->refusal($membership, $to, $anyPlan);
        if ($refusal !== null) {
            return $refusal;
        }
        $preview = $this->priced($membership, $to, null);
        if ($preview instanceof Refusal) {
            return $preview;
        }
        if ($preview->direction === PlanChangeDirection::Down && $mayMoveDown instanceof Refusal) {
            return $mayMoveDown;
        }

        // The payer's credit comes off what the change made today charges, as the change itself works it out.
        return $preview->withCredit($this->ledgerReader->creditApplied($preview->payer, max(0, $preview->dueNow())));
    }

    /**
     * Change a membership's plan: at once, with its charge ordered where something is owed, or, for a move
     * down an admin lets the member finish the paid term, on the day after the paid-through day.
     *
     * @param  Membership  $membership  The membership.
     * @param  Plan  $to  The plan it moves to.
     * @param  ?PlanChangeTimeframe  $takesEffect  How a move down takes effect, as the caller chose; null for any other change.
     * @param  string  $effectiveOn  The day it takes effect, as the preview gave it for that way, `Y-m-d`.
     * @param  ?Money  $refundAmount  For a move down made now, what the review showed is refunded to the
     *                                payment method; null for any other change.
     * @param  Money  $shown  What the review showed the change charges: the preview's total above nothing,
     *                        or nothing; held to what it would charge ({@see ShownTotal}).
     * @param  ActedBy  $by  Who asks: the payer, or an admin or an integration key acting for them.
     * @param  bool  $anyPlan  Whether the caller may choose any plan.
     * @param  true|Refusal  $mayMoveDown  True where the caller may make a move down; otherwise its refusal.
     * @return MembershipPlanChange|Refusal A refusal: `inChargeElsewhere` for a membership the import source
     *                                      bills; `membershipEnded` for one that has ended; `notRenewing` for
     *                                      one canceled or assigned; `notInGoodStanding`; `planChangeWaiting`
     *                                      where a change is pending or scheduled already; `invalidArgument` naming
     *                                      `planId` for the plan it is on, `takesEffect` where a move down
     *                                      names no way or another change names one, `effectiveOn` for a
     *                                      day that is not the one the change takes effect on, or
     *                                      `refundAmount` for a move down made now that names no refund or
     *                                      one that is not what would be refunded now, or for any other
     *                                      change that names one; `priceChanged` with the total where what it
     *                                      would charge is not the amount shown; `unknownReference` naming `planId` for a
     *                                      plan the caller may not choose; `stillDependedOn` for a plan too
     *                                      small for the household; `refundUnderWay` for a change made now
     *                                      while a refund of the present term's line is under way; the
     *                                      refusal given for a move down by a caller who may not make one
     *                                      (`permissionMissing`); what the price quote, the ledger, the
     *                                      charger and the refunds part refuse (`noSavedMethod`,
     *                                      `pluginNotOffered`, `priceUnavailable`, `currencyRefused`,
     *                                      `refundTooLarge`, `paymentDisputed`, `partRefundNotOffered`
     *                                      among them). Nothing is written where it refuses.
     */
    public function change(Membership $membership, Plan $to, ?PlanChangeTimeframe $takesEffect, string $effectiveOn, ?Money $refundAmount, Money $shown, ActedBy $by, bool $anyPlan, true|Refusal $mayMoveDown): MembershipPlanChange|Refusal
    {
        try {
            return $this->connections->connection()->transaction(fn (): MembershipPlanChange => $this->changing($membership, $to, $takesEffect, $effectiveOn, $refundAmount, $shown, $by, $mayMoveDown, $anyPlan));
        } catch (PlanChangeRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Remove a change scheduled for the end of the paid term: an admin's move down, or any change asked while a
     * free month covers the present term. One removed,
     * applied or failed already is answered as it stands, and nothing is written.
     *
     * @param  Membership  $membership  The membership the path named.
     * @param  MembershipPlanChange  $change  The change, of that membership.
     * @return MembershipPlanChange|Refusal A refusal: `inChargeElsewhere` for a membership the import source
     *                                      bills; `membershipEnded` for one that has ended; `paymentUnderWay`
     *                                      for a change whose charge is not settled yet: once it is, the change
     *                                      has taken effect or failed.
     */
    public function remove(Membership $membership, MembershipPlanChange $change): MembershipPlanChange|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($membership, $change): MembershipPlanChange|Refusal {
            $held = $this->held($membership);
            if ($held->isInChargeElsewhere()) {
                return self::inChargeElsewhere();
            }
            if ($this->statuses->getOwnStatusesAt([$held], $this->days->now())[$held->id] === MembershipStatus::Ended) {
                return self::ended();
            }
            $stored = MembershipPlanChange::query()->whereKey($change->id)->lockForUpdate()->firstOrFail();
            if ($stored->state === PlanChangeState::Pending) {
                return new Refusal(
                    RefusalCode::PaymentUnderWay,
                    'The payment for this change of plan is still going through, so it cannot be removed. Once it has, the plan has changed or stayed as it was.',
                    'A change made at once waits for its charge, and is applied or failed when the charge settles (PAY-40).',
                );
            }
            if ($stored->state === PlanChangeState::Scheduled && $stored->effective_on > $this->days->today()) {
                $stored->state = PlanChangeState::Removed;
                $stored->save();
            }

            return $stored;
        });
    }

    /**
     * Apply the change a charge line paid for, now paid in full: the change takes effect today, and is
     * announced. Where the term length changes, the new term starts on the line's first day: that day becomes
     * the account's billing day (PAY-44), and the membership is paid through the line's last day. A change not
     * pending is left as it is. Run by the ledger's handler, inside the payment's transaction, or the
     * invoice's where its credit line paid it; it writes, announces, and refuses nothing.
     *
     * @param  PaidLine  $paid  The line paid in full.
     *
     * @throws \RuntimeException When the billing day or the paid span of a change of term length is refused:
     *                           the ledger then keeps the money as it does for any handler that throws.
     */
    public function recordPaid(PaidLine $paid): void
    {
        $change = MembershipPlanChange::query()->where('public_id', $paid->line->for_record)->lockForUpdate()->first();
        if ($change === null || $change->state !== PlanChangeState::Pending) {
            return;
        }
        $change->state = PlanChangeState::Applied;
        $change->effective_on = $this->days->today();
        $change->save();
        $from = Plan::query()->whereKey($change->from_plan_id)->firstOrFail();
        $to = Plan::query()->whereKey($change->to_plan_id)->firstOrFail();
        if ($from->term !== $to->term) {
            $this->startNewTerm(Membership::query()->whereKey($change->membership_id)->firstOrFail(), $paid->line);
        }
        $this->announce($change);
    }

    /**
     * What follows a change's charge once it ends: where it failed or was dropped, the invoice is voided whole,
     * so nothing is owed, nothing is credited and no recovery case is opened, the change is marked failed, and
     * the payer is told why. A charge that succeeded is followed by the handler of its line. Told by the charge
     * worker inside the transaction that records the outcome.
     *
     * @param  Charge  $charge  The charge, settled.
     */
    public function chargeEnded(Charge $charge): void
    {
        if (! in_array($charge->state, [PaymentsChargeState::Failed, PaymentsChargeState::Dropped], true)) {
            return;
        }
        $change = MembershipPlanChange::query()->where('charge_id', $charge->id)->lockForUpdate()->first();
        if ($change === null || $change->state !== PlanChangeState::Pending) {
            return;
        }
        $invoice = $change->invoice_id === null ? null : Invoice::query()->whereKey($change->invoice_id)->first();
        if ($invoice !== null) {
            $voided = $this->ledger->voidWhole($invoice, 'The plan did not change, as the charge for it did not go through.');
            if ($voided instanceof Refusal) {
                $this->log->error('The invoice of a failed change of plan was not voided', ['planChangeId' => $change->public_id, 'invoiceId' => $invoice->public_id, 'code' => $voided->code->value]);
            }
        }
        $change->state = PlanChangeState::Failed;
        $change->save();
        $this->jobs->dispatch(new SendPlanChangeNotice(PlanChangeNotices::FAILED, $change->public_id));
        $this->log->info('Change of plan failed', ['planChangeId' => $change->public_id, 'chargeId' => $charge->public_id, 'state' => $charge->state->value]);
    }

    /**
     * Mark applied each change scheduled for a day that has come, and announce it, once. Safe to run twice:
     * a change applied already is not announced again. The plan on a day does not wait for it.
     *
     * @return int How many it applied.
     */
    public function applyDue(): int
    {
        $today = $this->days->today();
        $applied = 0;
        $keys = MembershipPlanChange::query()->where('state', PlanChangeState::Scheduled->value)->where('effective_on', '<=', $today)->orderBy('id')->pluck('id')->all();
        foreach ($keys as $key) {
            $applied += $this->connections->connection()->transaction(function () use ($key, $today): int {
                $change = MembershipPlanChange::query()->whereKey($key)->lockForUpdate()->first();
                if ($change === null || $change->state !== PlanChangeState::Scheduled || $change->effective_on > $today) {
                    return 0;
                }
                $change->state = PlanChangeState::Applied;
                $change->save();
                $this->announce($change);

                return 1;
            });
        }

        return $applied;
    }

    /**
     * The change made inside its transaction.
     *
     * @param  Membership  $membership  The membership.
     * @param  Plan  $to  The plan it moves to.
     * @param  ?PlanChangeTimeframe  $takesEffect  How a move down takes effect; null for any other change.
     * @param  string  $effectiveOn  The day asked.
     * @param  ?Money  $refundAmount  What a move down made now refunds to the payment method, as asked.
     * @param  Money  $shown  What the change charges, as the caller was shown it.
     * @param  ActedBy  $by  Who asks.
     * @param  true|Refusal  $mayMoveDown  True where the caller may make a move down.
     * @param  bool  $anyPlan  Whether the caller may choose any plan.
     *
     * @throws PlanChangeRefused Where anything refuses, so every write of the change is undone.
     */
    private function changing(Membership $membership, Plan $to, ?PlanChangeTimeframe $takesEffect, string $effectiveOn, ?Money $refundAmount, Money $shown, ActedBy $by, true|Refusal $mayMoveDown, bool $anyPlan): MembershipPlanChange
    {
        $stored = $this->held($membership, true);
        $this->lockLedger($stored);
        $refusal = $this->refusal($stored, $to, $anyPlan);
        if ($refusal !== null) {
            throw new PlanChangeRefused($refusal);
        }
        $preview = $this->priced($stored, $to, null);
        if ($preview instanceof Refusal) {
            throw new PlanChangeRefused($preview);
        }
        $down = $preview->direction === PlanChangeDirection::Down;
        // In a term a free month covers, every change waits for the term's end, whatever way was asked (PAY-73).
        $free = $preview->timeframe === PlanChangeTimeframe::TermEnd;
        if ($down && $mayMoveDown instanceof Refusal) {
            throw new PlanChangeRefused($mayMoveDown);
        }
        if ($down && $takesEffect === null) {
            throw new PlanChangeRefused(StandardRefusals::invalidArgument(['takesEffect' => 'A move to a lower-priced plan takes effect now or at the end of the paid term. Choose one.'], 'takesEffect is required for a move down (PAY-41).'));
        }
        if (! $down && ! $free && $takesEffect !== null) {
            throw new PlanChangeRefused(StandardRefusals::invalidArgument(['takesEffect' => 'This change takes effect at once, so no choice is made.'], 'takesEffect is sent only for a move down (PAY-40, PAY-41).'));
        }
        $now = ! $free && $takesEffect !== PlanChangeTimeframe::TermEnd;
        $day = $now ? $this->days->today() : (string) $preview->atTermEnd;
        if ($effectiveOn !== $day) {
            throw new PlanChangeRefused(StandardRefusals::invalidArgument(['effectiveOn' => "This change takes effect on {$day}. Review it again."], 'effectiveOn is not the day this change takes effect now, as a preview answers it.'));
        }
        $downNow = $down && $now;
        if (! $downNow && $refundAmount !== null) {
            throw new PlanChangeRefused(StandardRefusals::invalidArgument(['refundAmount' => 'Nothing is refunded by this change, so no amount is sent.'], 'refundAmount is sent only for a move down made now (PAY-41).'));
        }
        if ($downNow && ($refundAmount === null || $refundAmount->amount !== $preview->refundAmount || $refundAmount->currency !== $to->price_currency)) {
            $words = LedgerAmounts::words(new Money($preview->refundAmount, $to->price_currency));

            throw new PlanChangeRefused(StandardRefusals::invalidArgument(['refundAmount' => "The refund is now {$words}. Review it again."], 'refundAmount is not what a move down made now refunds to the payment method, as a preview answers it (PAY-41).'));
        }
        // A change at the end of the paid term charges nothing now (PAY-16).
        $changed = $now ? null : ShownTotal::refusal($shown, 0, $to->price_currency);
        if ($changed !== null) {
            throw new PlanChangeRefused($changed);
        }
        $line = $now ? $this->terms->line($stored, $day) : null;
        if ($line !== null && $this->underWay->getHeld($line) > 0) {
            throw new PlanChangeRefused(new Refusal(
                RefusalCode::RefundUnderWay,
                'A refund of this membership\'s present term is still going through, so the plan is not changed now. Try again once it has.',
                'A change made now is worked from the present term\'s line, which a refund under way may give back (R645, PAY-41).',
            ));
        }
        $change = new MembershipPlanChange([
            'membership_id' => $stored->id,
            'from_plan_id' => $preview->from->id,
            'to_plan_id' => $to->id,
            'state' => $now ? PlanChangeState::Pending : PlanChangeState::Scheduled,
            'effective_on' => $day,
            ...$this->keyColumns->columns($by, 'membership_plan_changes', 'requested'),
        ]);
        $change->save();
        if (! $now) {
            return $change;
        }
        // The lines are priced again for the change itself, so each names it; the price is the preview's.
        $priced = $this->priced($stored, $to, $change->public_id);
        if ($priced instanceof Refusal) {
            throw new PlanChangeRefused($priced);
        }
        // What the invoice raised from these lines would charge, under the locks the charge takes, held to
        // the amount shown before anything is raised: what it owes less the payer's credit that comes off it,
        // and nothing for one that owes none (PAY-16, PAY-32).
        $credit = $this->ledger->creditToApply($priced->payer, max(0, $priced->dueNow()));
        if ($credit instanceof Refusal) {
            throw new PlanChangeRefused($credit);
        }
        $changed = ShownTotal::refusal($shown, max(0, $priced->dueNow()) - $credit, $to->price_currency);
        if ($changed !== null) {
            throw new PlanChangeRefused($changed);
        }
        $originKey = self::ORIGIN_KEY_PREFIX.$change->public_id;
        $invoice = $this->ledger->raise(new NewInvoice($priced->payer, LedgerInvoiceType::PlanChange, $priced->lines, $day, originKey: $originKey, chargeOrdered: true));
        if ($invoice instanceof Refusal) {
            throw new PlanChangeRefused($invoice);
        }
        // The payer's credit is spent on it first; where it pays the charge line in full, the change is
        // applied by that line's handler, and nothing is charged.
        $spent = $credit > 0 ? $this->ledger->spendCredit($invoice, $credit) : 0;
        if ($spent instanceof Refusal) {
            throw new PlanChangeRefused($spent);
        }
        $change->refresh();
        $change->invoice_id = $invoice->id;
        if ($change->state === PlanChangeState::Pending) {
            // A credit line that covers the charge line, as a move down's or the same's does, leaves it paid and the change applied by its handler.
            $orderedBy = $by->isPerson($priced->payer) ? null : $by;
            $charge = $this->charger->chargeSavedPaymentMethod(new ChargeOrder($priced->payer, $this->ledgerReader->linesOf($invoice), PaymentsChargeOrigin::MembershipChange, mb_substr("Change of plan to {$to->name}", 0, ChargeOrder::DESCRIPTION_MAX_LENGTH), $orderedBy === null, $originKey, $orderedBy));
            if ($charge instanceof Refusal) {
                throw new PlanChangeRefused($charge);
            }
            $change->charge_id = $charge->id;
        }
        if ($downNow && $preview->refundFrom !== null && $preview->refundAmount > 0) {
            $change->refund_order_id = $this->refund($invoice, $preview->refundFrom, new Money($preview->refundAmount, $to->price_currency), $to, $by)->id;
        }
        $change->save();

        return $change;
    }

    /**
     * Order and confirm the refund of a move down made now (PAY-41): it pays out the credit the change's
     * invoice left through the payment that paid the present term, and is not a refund of that term's line,
     * which stays paid in full. The credit is held while the refund is under way.
     *
     * @param  Invoice  $invoice  The change's invoice, raised.
     * @param  Payment  $payment  The payment that paid the present term.
     * @param  Money  $amount  What goes back to its method.
     * @param  Plan  $to  The plan it moves to.
     * @param  ActedBy  $by  The admin or the integration key who makes the change.
     *
     * @throws PlanChangeRefused Where the refunds part refuses, so every write of the change is undone.
     */
    private function refund(Invoice $invoice, Payment $payment, Money $amount, Plan $to, ActedBy $by): RefundOrder
    {
        $creditLine = null;
        foreach ($this->ledgerReader->linesOf($invoice) as $invoiceLine) {
            if ($invoiceLine->type === InvoiceLineType::PlanChangeCredit) {
                $creditLine = $invoiceLine;
            }
        }
        $credit = $creditLine === null ? null : Credit::query()->where('from_line_id', $creditLine->id)->orderBy('id')->first();
        if ($credit === null) {
            throw new PlanChangeRefused(new Refusal(RefusalCode::RefundTooLarge, 'That is more than is left of the payment to refund.', 'The change\'s invoice left no credit to refund.'));
        }
        $order = $this->refunds->order($payment, $amount, null, mb_substr("Change of plan to {$to->name}: the difference refunded", 0, self::MOST_REASON_CHARACTERS), $by, false, $credit);
        if ($order instanceof Refusal) {
            throw new PlanChangeRefused($order);
        }
        $confirmed = $this->refunds->confirm($order, $by);
        if ($confirmed instanceof Refusal) {
            throw new PlanChangeRefused($confirmed);
        }
        $this->log->info('Refund ordered for a move down made now', ['invoiceId' => $invoice->public_id, 'refundOrderId' => $confirmed->public_id]);

        return $confirmed;
    }

    /**
     * Start the new term of a change of term length on the first day of its charge line: that day becomes
     * the account's billing day, and the membership is paid through the line's last day, by a new paid span
     * where that is later than it was paid through, or by correcting each span that ran past it where it is
     * earlier (PAY-44).
     *
     * @param  Membership  $membership  The membership.
     * @param  InvoiceLine  $line  The charge line, which names the new term's days.
     *
     * @throws \RuntimeException When the day or a span is refused.
     */
    private function startNewTerm(Membership $membership, InvoiceLine $line): void
    {
        if ($line->term_starts_on === null || $line->term_ends_on === null) {
            throw new \RuntimeException('The charge line of a change of term length names no days.');
        }
        $day = $this->billingDays->moveTo($membership, $line->term_starts_on);
        if ($day instanceof Refusal) {
            throw new \RuntimeException("The billing day of a change of term length was refused: {$day->code->value}.");
        }
        $last = $line->term_ends_on;
        $paidThrough = $this->statuses->getDetailsByMembership([$membership])[$membership->id]->paidThrough();
        if ($paidThrough === null || $paidThrough < $last) {
            $period = $this->memberships->recordPeriod($membership, $line->term_starts_on, $last, MembershipWriter::Payment);
            if ($period instanceof Refusal) {
                throw new \RuntimeException("The paid span of a change of term length was refused: {$period->code->value}.");
            }

            return;
        }
        foreach (MembershipPeriod::query()->where('membership_id', $membership->id)->where('starts_on', '<=', $last)->orderBy('id')->get() as $period) {
            $through = $this->memberships->getPaidThrough($period);
            if ($through !== null && $through <= $last) {
                continue;
            }
            $corrected = $this->memberships->correctPeriod($period, $last, MembershipWriter::Payment);
            if ($corrected instanceof Refusal) {
                throw new \RuntimeException("The paid span of a change of term length was not corrected: {$corrected->code->value}.");
            }
        }
    }

    /**
     * Why a membership's plan is not changed to a plan now, if it is not: the biller, an end, a cancel or an
     * assignment, its own standing, a first term not started (MEM-24), a change waiting, then the plan.
     *
     * @param  Membership  $membership  The membership.
     * @param  Plan  $to  The plan asked.
     * @param  bool  $anyPlan  Whether the caller may choose any plan.
     */
    private function refusal(Membership $membership, Plan $to, bool $anyPlan): ?Refusal
    {
        if ($membership->isInChargeElsewhere()) {
            return self::inChargeElsewhere();
        }
        $today = $this->days->today();
        $standing = $this->statuses->getOwnStatusesAt([$membership], $this->days->now())[$membership->id];
        if ($standing === MembershipStatus::Ended) {
            return self::ended();
        }
        if ($membership->canceled_at !== null || $membership->isSponsored()) {
            return new Refusal(
                RefusalCode::NotRenewing,
                $membership->canceled_at !== null ? 'This membership is canceled, so its plan is not changed. Keep the membership first.' : 'An admin gave this membership, so its plan is not changed here. Ask an admin.',
                'A canceled or assigned membership does not renew, so its plan is not changed (MEM-7, MEM-9, MEM-11).',
            );
        }
        // A first term that waits stands pending, and is told so before the standing is.
        if ($this->firstTerms->waitingOf([$membership]) !== []) {
            return new Refusal(RefusalCode::TermNotStarted, 'Your plan can change once your first term has started.', 'The membership\'s first term waits for the program its plan names, so it has no days to prorate (MEM-24).');
        }
        if ($standing !== MembershipStatus::Good) {
            return new Refusal(RefusalCode::NotInGoodStanding, 'A plan is changed while the membership is paid up. Pay what is owed first.', 'The membership\'s own standing is not good (MEM-7).');
        }
        if ($this->plans->waiting([$membership], $today) !== []) {
            return new Refusal(RefusalCode::PlanChangeWaiting, 'A change of plan is waiting to take effect already, so another cannot be asked for yet.', 'A pending or scheduled change of this membership exists (MEM-7).');
        }
        $from = $this->plans->on($membership, $today);
        if ($from->id === $to->id) {
            return StandardRefusals::invalidArgument(['planId' => 'This is the plan the membership is on.'], 'planId names the plan the membership is on today.');
        }
        if (! $to->public_can_buy && ! $anyPlan) {
            return new Refusal(RefusalCode::UnknownReference, 'That plan is not offered.', 'The plan is not sold online, and the caller may not assign memberships.', ['planId' => 'Not a plan offered.']);
        }
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        $people = $household instanceof Household ? count($this->households->getPeopleOnDate($household, $today)) : 1;
        if ($to->people_covered < $people) {
            return new Refusal(RefusalCode::StillDependedOn, "That plan covers {$to->people_covered} and this membership covers {$people} people. Take people off first, or choose a larger plan.", 'The plan covers fewer people than the household holds (MEM-3).', ['planId' => 'Covers fewer people than the membership does.']);
        }

        return null;
    }

    /**
     * The refusal of a change of a membership the import source bills.
     */
    private static function inChargeElsewhere(): Refusal
    {
        return new Refusal(RefusalCode::InChargeElsewhere, 'You can\'t change this membership\'s plan here yet. It is still billed in the old member system, so change the plan there.', 'While the import source bills a membership, its plan is not changed here (MIG-25).');
    }

    /**
     * The refusal of a change of a membership that has ended.
     */
    private static function ended(): Refusal
    {
        return new Refusal(RefusalCode::MembershipEnded, 'This membership has ended, so its plan is not changed. To come back, join again.', 'A membership whose last day has passed is not changed (MEM-9).');
    }

    /**
     * The change priced for today, with its two lines and which way it goes. The credit line names the present
     * line it gives back part of, and with its tax is never more than that line still stands at
     * ({@see LineFigures::standing()}); one that takes all of it gives back exactly the rest of each tax and of
     * the price. Where the present line is void or stands at nothing, or no line here holds today, the credit
     * is nothing and names no line, and which way it goes is worked out from the plan's price, so it does not
     * change. For a move down, the day it takes
     * effect if the member finishes the paid term as well, and where what it gives back today goes: as much as
     * the payment that paid the present term can take back to its method ({@see RefundOrders::toPaymentMethod()}),
     * the rest as credit.
     *
     * @param  Membership  $membership  The membership, which nothing refuses.
     * @param  Plan  $to  The plan it moves to.
     * @param  ?string  $changeId  The change the lines are for, by public id; null for a preview, whose lines name the membership.
     * @return PlanChangePreview|Refusal What the price quote refuses.
     *
     * @throws \LogicException When the price quote answers no line, which it never does for items asked.
     */
    private function priced(Membership $membership, Plan $to, ?string $changeId): PlanChangePreview|Refusal
    {
        $today = $this->days->today();
        $from = $this->plans->on($membership, $today);
        $payer = $this->payerOf($membership);
        $paidThrough = $this->statuses->getDetailsByMembership([$membership])[$membership->id]->paidThrough() ?? $today;
        $termEnd = MembershipDetails::addDays($paidThrough < $today ? $today : $paidThrough, 1);
        $billingDay = $this->billingDays->forMembership($membership) ?? new BillingDay($today);
        $line = $this->terms->line($membership, $today);
        // Only the latest line holding today gives back, and only while it stands above nothing: a line void,
        // one given back whole, or none at all (a term paid at the import source) gives back nothing and is
        // not named, and no earlier line and no plan's price stands in for it (PAY-42, R645).
        $standing = $this->terms->standing($line);
        $named = $standing > 0 ? $line : null;
        $term = $this->terms->term($billingDay, $from->term, $line, $today);
        $base = $named === null ? 0 : min($from->price_amount, $this->terms->wholeTermStanding($named, $term, $from->price_currency));
        $prorated = Proration::change($term, $today, new Money($base, $from->price_currency), $to->price(), $to->term);
        // Where nothing is given back, which way the change goes is still the plans' own.
        $direction = PlanChangeDirection::of($named === null ? Proration::change($term, $today, $from->price(), $to->price(), $to->term) : $prorated, $from->term, $to->term);
        $newTerm = $from->term === $to->term ? $term : new Term(new BillingDay($today), $to->term, $today);
        $forId = $changeId ?? $membership->public_id;
        $credit = $prorated->credit->amount->amount;
        $taxes = null;
        $taxClass = null;
        $givesBackOf = null;
        if ($named !== null && $credit > 0) {
            $taxes = array_map(static fn (InvoiceLineTax $tax): ChargedTaxRate => new ChargedTaxRate($tax->name, $tax->rate_millionths), array_values(InvoiceLineTax::query()->where('invoice_line_id', $named->id)->orderBy('position')->get()->all()));
            $taxClass = $named->tax_class_key;
            $givesBackOf = $named->public_id;
        }
        $creditWords = self::words("Unused days of {$from->name}", $prorated->credit->days, $today, $term, $prorated->credit->termPrice, $from->term);
        $chargeItem = new DueItem(InvoiceLineType::PlanChangeCharge, $forId, self::words($to->name, $prorated->charge->days, $today, $newTerm, $prorated->charge->termPrice, $to->term), $prorated->charge->amount, new LineTerm($today, $newTerm->lastDay));
        $creditItem = static fn (int $amount): DueItem => new DueItem(InvoiceLineType::PlanChangeCredit, $forId, $creditWords, new Money($amount, $from->price_currency)->negated(), new LineTerm($today, $term->lastDay), null, $amount > 0 ? $taxes : null, $amount > 0 ? $taxClass : null, $amount > 0 ? $givesBackOf : null);
        $lines = $this->quotes->quote(new PriceRequest([$creditItem($credit), $chargeItem], $today, $payer->public_id));
        if ($lines instanceof Refusal) {
            return $lines;
        }
        if ($lines === []) {
            throw new \LogicException('A price quote answers a line for each item it is asked.');
        }
        if ($named !== null && -$lines[0]->total()->amount >= $standing) {
            // A credit that takes all the line still stands at gives back exactly the rest of each tax and the
            // rest of the price, so both end where they were charged, to the minor unit (PAY-69).
            $lines[0] = $this->wholeRest($named, $standing, $creditItem, $lines[0]);
        }
        $down = $direction === PlanChangeDirection::Down;
        // A term a free month covers is finished first: the change waits for its end, so the member is never
        // charged for days the free month covered, and a free month never becomes credit (PAY-73).
        $free = $this->freeMonthCovers($line);
        $quoted = new Money(0, $from->price_currency);
        foreach ($lines as $priced) {
            $quoted = $quoted->plus($priced->total());
        }
        $givesBack = $quoted->negated()->amount;
        $back = $down && ! $free && $named !== null ? $this->refunds->toPaymentMethod($named, $payer, $givesBack) : null;

        return new PlanChangePreview(
            $from,
            $to,
            $direction,
            $free ? PlanChangeTimeframe::TermEnd : ($down ? null : PlanChangeTimeframe::Now),
            $free ? $termEnd : $today,
            $lines,
            $down || $free ? $termEnd : null,
            $down && ! $free ? ($back === null ? PlanChangeRefundTo::Credit : PlanChangeRefundTo::PaymentMethod) : null,
            $free ? $termEnd : $newTerm->nextBillingDay(),
            $to->price(),
            $payer,
            $back['amount'] ?? 0,
            $back['payment'] ?? null,
        );
    }

    /**
     * Whether a free month covers the membership's present term: its line carries the free month's price
     * change (PAY-73).
     *
     * @param  ?InvoiceLine  $line  The present term's line; null for none.
     */
    private function freeMonthCovers(?InvoiceLine $line): bool
    {
        return $line !== null && InvoiceLinePriceChange::query()->where('invoice_line_id', $line->id)->where('rule', FreeMonthService::RULE)->exists();
    }

    /**
     * The credit line that gives back all a line still stands at: of each of the line's taxes, what refunds
     * and the later lines that give back part of it have not returned yet, and the rest as its price
     * ({@see LedgerReader::taxLeftOf()}).
     *
     * @param  InvoiceLine  $line  The line it gives back part of.
     * @param  int  $standing  What the line still stands at, above nothing.
     * @param  \Closure(int): DueItem  $creditItem  The credit item, given its price before tax.
     * @param  PricedLine  $quoted  The credit line as the price quote priced it.
     */
    private function wholeRest(InvoiceLine $line, int $standing, \Closure $creditItem, PricedLine $quoted): PricedLine
    {
        $currency = $quoted->item->amount->currency;
        $left = $this->ledgerReader->taxLeftOf($line);
        $taxes = [];
        $tax = 0;
        foreach (InvoiceLineTax::query()->where('invoice_line_id', $line->id)->orderBy('position')->get() as $charged) {
            $rest = min(max(0, $left[$charged->id] ?? 0), $standing - $tax);
            $tax += $rest;
            $taxes[] = new LineTax($charged->name, $charged->rate_millionths, new Money($rest, $currency)->negated());
        }
        $price = $standing - $tax;
        if ($price <= 0) {
            // A credit's tax rides on a price above nothing: all the rest is then its price.
            return new PricedLine($creditItem($standing), [], [], $quoted->taxClassKey);
        }

        return new PricedLine($creditItem($price), [], array_values(array_filter($taxes, static fn (LineTax $each): bool => $each->amount->amount !== 0)), $quoted->taxClassKey);
    }

    /**
     * Take the ledger lock of every payer of the lines that may pay for the term holding today, and of the
     * membership's payer, in the order of their keys, before any figure of them is read (R645, PAY-16): so
     * no void, refund or refund's confirmation of those lines lands between the change's reading of what the
     * present line stands at and its invoice.
     *
     * @param  Membership  $membership  The membership, held.
     *
     * @throws PlanChangeRefused With `notFound` where a payer was merged into another person meanwhile.
     */
    private function lockLedger(Membership $membership): void
    {
        try {
            $this->ledger->lockPayersOf($this->terms->linesHolding($membership, $this->days->today()), [$this->payerOf($membership)->id]);
        } catch (PayerNoLongerStands) {
            throw new PlanChangeRefused(StandardRefusals::notFound());
        }
    }

    /**
     * A membership's row read again under its lock, after its people: the people first, then the membership,
     * the order a merge and a cancellation take them in. Where the change will take the ledger locks, they
     * come before every row, the ledger's one order ({@see Ledger::lockLedgersOf()}), and the rows of every
     * payer those take are held with the holder's, all in the order of their keys, so no row is taken out of
     * that order later ({@see lockLedger()}).
     *
     * @param  Membership  $membership  The membership as the caller holds it.
     * @param  bool  $withPayers  Whether the payers of the lines that may pay for today's term, and the
     *                            membership's payer, are held too.
     *
     * @throws RecordGone When a person was merged, or the membership moved to another person meanwhile.
     * @throws \RuntimeException When another write holds a ledger lock past the wait.
     */
    private function held(Membership $membership, bool $withPayers = false): Membership
    {
        $holderId = Membership::query()->whereKey($membership->id)->value('person_id');
        $holder = Person::query()->whereKey($holderId)->firstOrFail();
        $payers = [];
        if ($withPayers) {
            $current = Membership::query()->whereKey($membership->id)->firstOrFail();
            // A move up made now charges the payer: their payment-methods lock comes first in the one order.
            $this->ledger->lockToCharge($this->payerOf($current)->id);
            $keys = $this->ledger->lockLedgersOf($this->terms->linesHolding($current, $this->days->today()), [$this->payerOf($current)->id]);
            $payers = array_values(Person::query()->whereKey(array_values(array_diff($keys, [$holder->id])))->orderBy('id')->get()->all());
        }
        $this->people->hold($holder, ...$payers);
        $stored = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
        if ($stored->person_id !== $holder->id) {
            throw new RecordGone('The membership was moved to another person while its plan was being changed.');
        }

        return $stored;
    }

    /**
     * Take the locks a change of a membership's plan takes before it reads anything, in the ledger's one
     * order ({@see held()}): the payer's payment-methods lock, the ledger locks of every payer of the lines that
     * may pay for today's term and of the membership's payer, the holder's row and those payers', then the
     * membership's. What the check of the change's `If-Match` takes first (docs/design.md API-26).
     *
     * @param  Membership  $membership  The membership as the caller holds it.
     * @return Membership The membership as stored, its row locked.
     *
     * @throws RecordGone When a person was merged, or the membership moved to another person meanwhile.
     * @throws \RuntimeException When another write holds a ledger lock past the wait.
     */
    public function holdToChange(Membership $membership): Membership
    {
        return $this->held($membership, true);
    }

    /**
     * Who pays for a membership now: its household's payer, or its own.
     *
     * @param  Membership  $membership  The membership.
     */
    private function payerOf(Membership $membership): Person
    {
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();

        return $household instanceof Household ? $this->households->getPayer($household) : Person::query()->whereKey($membership->payer_person_id)->firstOrFail();
    }

    /**
     * Announce a change in effect.
     *
     * @param  MembershipPlanChange  $change  The change, applied.
     */
    private function announce(MembershipPlanChange $change): void
    {
        $membership = Membership::query()->whereKey($change->membership_id)->firstOrFail();
        $this->hooks->announce(HookName::MembershipPlanChanged, [
            'planChangeId' => $change->public_id,
            'membershipId' => $membership->public_id,
            'personId' => $this->payerOf($membership)->public_id,
            'fromPlanId' => Plan::query()->whereKey($change->from_plan_id)->firstOrFail()->public_id,
            'toPlanId' => Plan::query()->whereKey($change->to_plan_id)->firstOrFail()->public_id,
            'effectiveOn' => $change->effective_on,
        ]);
    }

    /**
     * What a line of a change says, with the days and the rate it was worked from (PAY-42).
     *
     * @param  string  $what  What it is for.
     * @param  int  $days  How many days.
     * @param  string  $firstDay  The first of them, `Y-m-d`; they run to the term's last day.
     * @param  Term  $term  The term those days are of.
     * @param  Money  $termPrice  The price of a whole term it was worked from.
     * @param  PlanTerm  $length  Monthly or yearly.
     */
    private static function words(string $what, int $days, string $firstDay, Term $term, Money $termPrice, PlanTerm $length): string
    {
        $price = LedgerAmounts::words($termPrice);

        return mb_substr($what, 0, 150).", {$days} of {$term->days} days from {$firstDay} to {$term->lastDay}, at {$price} ".($length === PlanTerm::Monthly ? 'a month' : 'a year');
    }
}
