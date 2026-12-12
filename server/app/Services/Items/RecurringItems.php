<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\NamedLock;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\RandomSource;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Items\RecurringItemState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\Items\SendRecurringItemNotice;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use App\Models\Items\ItemWaitlistEntry;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Items\UnitRelease;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Services\Billing\BillingSchedule;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\Charger;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Items\IncludedCover;
use App\Support\Items\ItemLineWords;
use App\Support\Items\ItemTake;
use App\Support\Items\ItemTaken;
use App\Support\Items\ItemTakePrice;
use App\Support\Items\RecurringItemView;
use App\Support\Items\TakeRefused;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PaidLine;
use App\Support\Ledger\PricedLine;
use App\Support\Ledger\ShownTotal;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeOrder;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The takes of items and the recurring items they make (docs/design.md SVC-2 to SVC-6, SVC-8, MIG-28,
 * POR-20, PAY-18; decisions 11, 36 and 63 of the plan): the one place an item is taken or given, a
 * recurring item assigned, paid for, ended, undone, brought by an import and switched to this system's
 * billing, and a unit found empty. Who may do each is the permission function's and the operation's; each
 * change is audited.
 *
 * A price paid once makes no recurring item and holds nothing: its take raises one invoice line whose
 * record is the item, charged to the saved method as any take is. A recurring donation is charged whole on
 * the day it is given, and its terms are counted from that day, so it is charged on that day each month
 * (PAY-18). A donation's lines are all of the type `donation`, in its class, and a donation is never
 * assigned. A price with no amount is given at the amount the giver chooses, kept on the recurring item.
 * An item anyone may take needs no membership. What follows holds for every take:
 *
 * A take locks its item's row and then its unit's, so two takes of one item take turns and a unit is
 * never retired as it is taken; the unit is held from the moment the take is written, inside the
 * transaction that orders its charge, so of two people taking the last unit one holds it and the other is
 * refused before any charge is ordered (decision 11). The units the item's waitlist asks are free to
 * nobody else, and a person holding a live offer takes the unit held for them; a take by a person on the
 * waitlist ends their entry once the unit is truly taken: at once where it charges nothing or their credit
 * pays it, and otherwise once its charge has paid it, so a charge declined or dropped leaves the entry and
 * its offer standing until the offer runs out (SVC-10). A unit found empty is
 * offered to the waitlist under the same lock. The payer's lock comes after, taken by the ledger
 * and the charger, so the order of locks is the one every path keeps. A take charges the days up to the
 * day before the next billing day of the holder's account, prorated (PAY-33), so the holding then falls
 * into step and renews with whatever else is due on that day; a take the price quote prices at nothing
 * raises no invoice and orders no charge, and its days are recorded at once. A take whose charge fails or
 * is dropped is undone: the holding ends, its unit is free at once, and its line is voided, so nobody is
 * chased for an item they never held; it opens no recovery case. While the charge a take ordered is not
 * settled, a second take of the same item for the same person that would order a charge is refused, by
 * whichever operation and whoever calls, and is taken as any take once it settles (PAY-16). Everything that can refuse is checked
 * inside the take's transaction, and a refusal there undoes the whole take ({@see TakeRefused}).
 *
 * A take or an assignment of an item with numbered units, whose holder has room under the units a plan
 * includes (SVC-11), is included: asked of {@see IncludedUnits} under the item's lock once the unit is
 * chosen, its first span is given under the row to the day that gives, and it raises no invoice and orders
 * no charge, whatever an assignment says of a charge, so the wait of PAY-16 never holds it. Without room,
 * it is taken as any take is.
 */
final readonly class RecurringItems
{
    /** The beginning of the origin key of a take's invoice and charge, unique across the parts. */
    public const string ORIGIN_KEY_PREFIX = 'itemTaken:';

    /**
     * The beginning of the origin key of a renewal's invoice and charge, unique across the parts: what
     * tells a renewal's line from any other line of a holding, and never its dates.
     */
    public const string RENEWAL_ORIGIN_KEY_PREFIX = 'itemRenewed:';

    /** How long a renewal waits for a run of the billing schedule of the same payer, in seconds. */
    private const float BILLING_LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  RecurringItemReader  $reader  The holdings as they stand.
     * @param  ItemUnits  $units  The free units.
     * @param  ItemWaitlists  $waitlists  The units the waitlist asks, the offer a holder holds, and a unit offered on.
     * @param  MembershipStatuses  $statuses  The holder's standing.
     * @param  BillingDays  $billingDays  The billing day of the holder's account.
     * @param  PriceQuotes  $quotes  The price of a take.
     * @param  Ledger  $ledger  Raises a take's invoice, and voids its line when it is undone.
     * @param  LedgerReader  $ledgerReader  The lines of an invoice, and what each owes.
     * @param  Charger  $charger  Orders a take's charge.
     * @param  HookAnnouncer  $hooks  Announces a holding begun, renewed and ended.
     * @param  Dispatcher  $jobs  Pushes the notice a take sends.
     * @param  MembershipDays  $days  Today, and the moment now.
     * @param  LoggerInterface  $log  The log.
     * @param  RandomSource  $random  The origin key of a take paid once.
     * @param  KeyColumns  $keyColumns  Writes who did it, the integration key's column once it is there.
     * @param  IncludedUnits  $included  Whether a take, or a holding's next term, is included with a plan.
     * @param  NamedLock  $locks  The billing schedule's lock of the payer, taken by a renewal.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RecurringItemReader $reader,
        private ItemUnits $units,
        private ItemWaitlists $waitlists,
        private MembershipStatuses $statuses,
        private BillingDays $billingDays,
        private PriceQuotes $quotes,
        private Ledger $ledger,
        private LedgerReader $ledgerReader,
        private Charger $charger,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private MembershipDays $days,
        private LoggerInterface $log,
        private RandomSource $random,
        private KeyColumns $keyColumns,
        private IncludedUnits $included,
        private NamedLock $locks,
    ) {}

    /**
     * What taking an item now would charge, written nowhere.
     *
     * @param  Person  $holder  Who would hold it, or give it.
     * @param  ItemPrice  $term  The price it would be taken at.
     * @param  bool  $assigned  Whether an admin would assign it, so an item only admins give is priced and
     *                          the holder's standing is not asked.
     * @param  ?int  $amount  The amount the giver chose, where the price has none; null otherwise.
     * @return ItemTakePrice|Refusal A refusal: `unknownReference` naming `itemPriceId` for a price or an
     *                               item not offered, one only admins give to a member's own take, or a
     *                               donation or a price paid once to an assignment; `invalidArgument` naming
     *                               `amount` for an amount missing where the price has none, or given where
     *                               it has one; `notInGoodStanding` for a member's own take by a holder not
     *                               in good standing, of an item that is not anyone's to take; what the
     *                               price quote refuses.
     */
    public function price(Person $holder, ItemPrice $term, bool $assigned, ?int $amount = null): ItemTakePrice|Refusal
    {
        $item = Item::query()->whereKey($term->item_id)->firstOrFail();
        $refusal = $this->takeRefusal($item, $term, $holder, $assigned, $amount);
        if ($refusal !== null) {
            return $refusal;
        }
        $quote = $this->quoted($item, $term, $holder, $this->payerOf($holder), $this->billingDayOf($holder, $item), $amount, $item->numbered ? $this->waitlists->freeTo($item, $holder) : null);
        if ($quote instanceof Refusal) {
            return $quote;
        }
        $price = $quote[0];

        return $price->withCredit($this->ledgerReader->creditApplied($price->payer, $price->charge()));
    }

    /**
     * Take an item, or assign it: the holding, its unit held, and its first part of a term charged to the
     * saved method of the person who pays for the holder, recorded under the admin who orders it for them,
     * or given without charge, or priced at nothing, or included with the holder's plan.
     *
     * @param  ItemTake  $take  The take.
     * @return ItemTaken|Refusal A refusal: `unknownReference` naming `itemPriceId` for a term or a
     *                           item not offered, or one only admins give to a member's own take;
     *                           `notInGoodStanding` for a member's own take by a holder not in good
     *                           standing; `noUnitFree` where no unit is free to the holder, every one
     *                           held, retired or asked by the waitlist; `offerRanOut` for that where
     *                           the last offer the holder's entry was given ran out; what the
     *                           price quote, the ledger or the charger refuses (`noSavedMethod` among
     *                           them); `permissionMissing` where nobody but a key acts and a charge
     *                           would be ordered; `priceChanged`, with what it would charge, where the
     *                           amount its caller was shown is not it. Nothing
     *                           is written where it refuses.
     */
    public function take(ItemTake $take): ItemTaken|Refusal
    {
        try {
            return $this->connections->connection()->transaction(fn (): ItemTaken => $this->taking($take));
        } catch (TakeRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * What renewing a holding now would charge, written nowhere: from today to the day before its next
     * billing day, priced as a take's first part is, at its own price and amount, or without charge under the included units
     * where its holder has room on a row today (SVC-11). Who asks is not asked here.
     *
     * @param  RecurringItemView  $view  The holding.
     * @return ItemTakePrice|Refusal A refusal: `recurringItemNotRenewable` for a donation; `recurringItemEnded` for one undone, asked to end, or whose
     *                               unit was found empty; `recurringItemStillRuns` for one active or with a
     *                               line still open; what the price quote refuses.
     */
    public function renewalPrice(RecurringItemView $view): ItemTakePrice|Refusal
    {
        $refusal = $this->renewalRefusal($view, $this->reader->withOpenLines([$view]) !== []);
        if ($refusal !== null) {
            return $refusal;
        }
        [$days, $cost, $billingDay, $cover] = $this->renewalPart($view);
        $line = $this->priced($this->renewalLine($view, $cost, $days), $days->startsOn, $view->payer);
        if ($line instanceof Refusal) {
            return $line;
        }
        $price = new ItemTakePrice($days, $line, $view->payer, $billingDay, null, $cover?->with);

        return $price->withCredit($this->ledgerReader->creditApplied($view->payer, $price->charge()));
    }

    /**
     * Renew a holding in grace or expired (SVC-4, SVC-11, PAY-33): covered again under the included units
     * from today where its holder has room on a row, without charge; otherwise its first part of a term,
     * from today to the day before its next billing day, priced as a take's is, at its own price and amount,
     * its invoice and charge under an origin key of a renewal's own, charged to
     * the saved method of the person who pays for it, the charge ordered under whoever acts. Once its line
     * is paid in full its span is recorded ({@see recordPaid()}), and from then on it is a paid holding the
     * billing schedule bills. Its item's lock is taken first and then its own, as a take's are, and then
     * the billing schedule's own lock of the payer, so a run and a renewal take turns. While a
     * charge for the same item and holder ordered by a take or a renewal is not settled, it is refused
     * (PAY-16). A renewal whose charge fails changes nothing but its line ({@see undoFailedTakes()}).
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  ActedBy  $by  Who renews it: its holder or the person who pays for it.
     * @param  ?int  $shownPayerKey  The row key of the person who pays for it, as read before the renewal,
     *                               so a refusal may name them; null to name nobody.
     * @param  \Closure(RecurringItemView): ?Refusal  $notToCharge  Why who acts may not order a charge on
     *                                                              the saved method of the holding's payer, or
     *                                                              null where they may: asked of the holding as
     *                                                              read under its locks, so a payer changed since
     *                                                              the caller's read is the one checked, and only
     *                                                              where it would charge, after the amount shown
     *                                                              is held.
     * @param  Money  $shown  The amount who acts was shown for it, `yours.renewal.total` of its read, 0 where
     *                        nothing would be charged: held to what it would charge under its locks, after
     *                        every other refusal but who may charge, before anything is written
     *                        ({@see ShownTotal}).
     * @return ItemTaken|Refusal A refusal: `recurringItemNotRenewable` for a donation; `recurringItemEnded` for one undone, asked to end, or whose unit
     *                           was found empty; `recurringItemStillRuns` for one active or with a line
     *                           still open; `paymentUnderWay` while an earlier charge for the item and the
     *                           holder is not settled; `notInGoodStanding` for the holder's or the payer's
     *                           own call where the item is taken by members in good standing and the
     *                           holder is not; the one given where it would charge; `priceChanged`, with
     *                           what it would charge, where that is not the amount shown; what the price
     *                           quote, the ledger or the charger refuses (`noSavedMethod` among them).
     *                           Nothing is written where it refuses.
     */
    public function renew(RecurringItem $holding, ActedBy $by, ?int $shownPayerKey, \Closure $notToCharge, Money $shown): ItemTaken|Refusal
    {
        try {
            return $this->connections->connection()->transaction(fn (): ItemTaken => $this->renewing($holding, $by, $shownPayerKey, $notToCharge, $shown));
        } catch (TakeRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Record the days a line of a holding paid for, now paid in full: the span, and the hook that says the
     * holding began or was renewed. A line already recorded is not recorded again. Run by the ledger's
     * handler, inside the payment's transaction; it writes rows, announces and pushes, and never refuses.
     *
     * @param  PaidLine  $paid  The line paid in full.
     */
    public function recordPaid(PaidLine $paid): void
    {
        $line = $paid->line;
        $holding = $this->reader->find($line->for_record);
        if ($holding === null || $line->term_starts_on === null || $line->term_ends_on === null
            || RecurringItemPeriod::query()->where('invoice_line_id', $line->id)->exists()) {
            return;
        }
        $this->addPeriod($holding, new LineTerm($line->term_starts_on, $line->term_ends_on), $line->id);
    }

    /**
     * Undo the takes a charge was for, where it failed or was dropped: each recurring item it paid for that
     * has no paid span yet ends now, its unit free at once, and what is left of its line is voided, so
     * nothing is owed for it; a take paid once has what is left of its line voided. A renewal's, a charge
     * of a take's origin for a recurring item with a span, voids what is left of its line and leaves the
     * recurring item as it was, in grace or expired. A charge of any other origin for a recurring item with
     * a span is left alone, so a renewal the billing schedule raised goes to recovery. Told by the charge
     * worker inside the transaction that records the outcome; it opens no recovery case, and does nothing
     * for a charge that succeeded.
     *
     * @param  Charge  $charge  The charge, settled.
     */
    public function undoFailedTakes(Charge $charge): void
    {
        if (! in_array($charge->state, [PaymentsChargeState::Failed, PaymentsChargeState::Dropped], true)) {
            return;
        }
        $lineKeys = ChargeLine::query()->where('charge_id', $charge->id)->orderBy('position')->pluck('invoice_line_id')->all();
        $types = [InvoiceLineType::ItemTerm->value, InvoiceLineType::Donation->value, InvoiceLineType::Fee->value];
        foreach (InvoiceLine::query()->whereIn('id', $lineKeys)->whereIn('type', $types)->orderBy('id')->get() as $line) {
            $holding = $this->reader->find($line->for_record);
            if ($holding === null && ! Item::query()->where('public_id', $line->for_record)->exists()) {
                continue;
            }
            $renewal = false;
            if ($holding !== null) {
                if ($holding->isUndone()) {
                    continue;
                }
                // A holding with a span was taken already: a charge of a take or a renewal that failed for it
                // leaves it as it was and voids its line alone; one of any other origin is left to its own part.
                $renewal = RecurringItemPeriod::query()->where('recurring_item_id', $holding->id)->exists();
                if ($renewal && $charge->origin !== PaymentsChargeOrigin::ItemTaken) {
                    continue;
                }
                if (! $renewal) {
                    $holding->undone_at = CarbonImmutable::instance($this->days->now());
                    $holding->save();
                }
            }
            $figures = $this->ledgerReader->figures([$line->id])[$line->id];
            $left = $figures->total - $figures->voided;
            $invoice = Invoice::query()->whereKey($line->invoice_id)->firstOrFail();
            if ($left > 0 && ! $figures->void) {
                $why = $renewal ? 'The item was not renewed, as the charge for it did not go through.' : 'The item was not taken, as the charge for it did not go through.';
                $voided = $this->ledger->adjust($invoice, $line, LedgerAdjustmentType::Void, $left, $why, ActedBy::system());
                if ($voided instanceof Refusal) {
                    $this->log->warning('The line of a take undone was not voided', ['lineId' => $line->public_id, 'code' => $voided->code->value]);
                }
            }
            $this->log->info($renewal ? 'Renewal of an item not made' : 'Take of an item undone', ['lineId' => $line->public_id, 'chargeId' => $charge->public_id, 'state' => $charge->state->value]);
        }
    }

    /**
     * Ask to end a holding (SVC-8): it renews no more and runs to the end of what is paid; its unit stays
     * held until an admin finds it empty. A donation so stopped has ended at once (PAY-18). A holding asked
     * to end already, or ended, is answered as it is.
     *
     * @param  RecurringItem  $holding  The holding; it is given the stored values after the change.
     */
    public function end(RecurringItem $holding): RecurringItem
    {
        return $this->connections->connection()->transaction(function () use ($holding): RecurringItem {
            $stored = RecurringItem::query()->whereKey($holding->id)->lockForUpdate()->firstOrFail();
            if ($stored->ending_asked_at === null && $this->reader->view($stored)->stateOn($this->days->today()) !== RecurringItemState::Ended) {
                $stored->ending_asked_at = CarbonImmutable::instance($this->days->now());
                $stored->save();
            }
            $holding->setRawAttributes($stored->getAttributes(), true);

            return $holding;
        });
    }

    /**
     * Confirm a unit found empty (SVC-8, SVC-15): its holding has ended or expired, and the unit is free from
     * now on, with the line written of what was found in it. Its sequence to clear it tells nothing more. The holding then stands ended, its end is announced, and the unit is offered to the item's
     * waitlist (SVC-10). The item's lock is taken first, as every path that takes or frees a unit does.
     *
     * @param  ItemUnit  $unit  The unit.
     * @param  ActedBy  $by  Who confirms it: an admin, an integration key, or the system.
     * @param  ?string  $note  What was found in it and what became of it (SVC-15); null where there was
     *                         nothing to say.
     * @return UnitRelease|Refusal A refusal: `unitNotHeld` for a unit no holding holds; `recurringItemStillRuns`
     *                             for a unit whose holding is active or in grace, or has a line open or a
     *                             charge of a take or a renewal not yet settled.
     */
    public function confirmEmpty(ItemUnit $unit, ActedBy $by, ?string $note = null): UnitRelease|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($unit, $by, $note): UnitRelease|Refusal {
            $item = Item::query()->whereKey($unit->item_id)->lockForUpdate()->firstOrFail();
            ItemUnit::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();
            $holding = $this->reader->holdingOfUnit($unit);
            if ($holding === null) {
                return new Refusal(RefusalCode::UnitNotHeld, 'No holding holds this unit, so it is free already.', 'The unit is held by no holding that was not undone or found empty.');
            }
            $view = $this->reader->view($holding);
            $state = $view->stateOn($this->days->today());
            if (in_array($state, [RecurringItemState::Active, RecurringItemState::Grace], true)) {
                return new Refusal(RefusalCode::RecurringItemStillRuns, 'This unit\'s holding still runs, so it is found empty only once the holding has ended or expired.', "The holding is {$state->value}.");
            }
            // A renewal under way would be paid for a unit given to someone else.
            if ($this->reader->withOpenLines([$view]) !== [] || $this->reader->takeChargeUnderWay($item, $view->holder, $view->payer)) {
                return new Refusal(RefusalCode::RecurringItemStillRuns, 'You can\'t find this unit empty until the last payment for its holding is settled.', 'A line of the holding is still open, or a charge of a take or a renewal of it is not settled.');
            }
            $release = new UnitRelease(['item_unit_id' => $unit->id, 'recurring_item_id' => $holding->id, ...$this->keyColumns->columns($by, 'unit_releases', 'confirmed'), 'confirmed_at' => $this->days->now(), 'note' => $note]);
            $release->save();
            $this->hooks->announce(HookName::RecurringItemEnded, $this->about($holding));
            $this->waitlists->offer($item);

            return $release;
        });
    }

    /**
     * What a purchase of an item with a card entered bills for its price (POR-20, PAY-18): the days of its
     * first part of a term and their cost, as a take works them out, and the day its terms are counted
     * from. A donation's, and that of a buyer with no membership, counts from today, its own day, and is
     * whole; any other's falls into step with the buyer's billing day, prorated (PAY-33). A price paid once
     * pays for no days. Written nowhere.
     *
     * @param  ?Person  $holder  The buyer on record; null for one not on record, who has no membership.
     * @param  ItemPrice  $price  The price.
     * @param  ?int  $amount  The amount the giver chose, where the price has none; null otherwise.
     * @return array{0: ?LineTerm, 1: Money, 2: string} The days, null for a price paid once; their cost;
     *                                                  and the day counted from, `Y-m-d`.
     */
    public function purchasePart(?Person $holder, ItemPrice $price, ?int $amount): array
    {
        $item = Item::query()->whereKey($price->item_id)->firstOrFail();
        $billingDay = $holder === null ? new BillingDay($this->days->today()) : $this->billingDayOf($holder, $item);
        [$days, $cost] = $this->firstPart($billingDay, $item, $price, $amount);

        return [$days, $cost, $billingDay->countedFrom];
    }

    /**
     * The recurring item a purchase of an item at a recurring price makes as it is placed, inside the
     * transaction that records its payment (POR-20, PAY-18): held and paid for by the buyer, billed here,
     * counted from the day the purchase worked out. Its first span is recorded when the purchase's line for
     * it is paid in full, as a take's is. It holds no unit: an item with numbered units is not bought so.
     *
     * @param  Person  $holder  The buyer, on record by now.
     * @param  ItemPrice  $price  The recurring price bought.
     * @param  ?int  $amount  The amount the giver chose, where the price has none; null otherwise.
     * @param  LineTerm  $days  The days its first line pays for.
     * @param  string  $countedFrom  The day its terms are counted from, `Y-m-d`.
     *
     * @throws \LogicException For a price paid once, or of an item with numbered units.
     */
    public function startForPurchase(Person $holder, ItemPrice $price, ?int $amount, LineTerm $days, string $countedFrom): RecurringItem
    {
        $item = Item::query()->whereKey($price->item_id)->firstOrFail();
        if ($price->term->recurs() === null || $item->numbered) {
            throw new \LogicException('A purchase makes a recurring item only for a recurring price of an item with no numbered units.');
        }
        $holding = new RecurringItem([
            'item_id' => $item->id,
            'item_price_id' => $price->id,
            'item_unit_id' => null,
            'amount' => $amount,
            'holder_person_id' => $holder->id,
            'payer_person_id' => $holder->id,
            'billed_by' => MembershipBiller::Here,
            'counted_from' => $countedFrom,
            'started_on' => $days->startsOn,
            'assigned_by_person_id' => null,
            'assigned_without_charge' => false,
            'assignment_reason' => null,
        ]);
        $holding->save();

        return $holding;
    }

    /**
     * Bring a holding the import found (MIG-28): billed by the store it was paid at, paid through a day,
     * announced to nobody (MIG-22). It is billed here only once it is switched ({@see switchToHere()}).
     *
     * @param  Person  $holder  Who holds it, who also pays for it.
     * @param  ItemPrice  $term  The term it is billed on there.
     * @param  ?ItemUnit  $unit  The unit it holds, for an item with numbered units; null otherwise.
     * @param  string  $startedOn  The day it began, `Y-m-d`.
     * @param  string  $paidThrough  The last day paid for there, `Y-m-d`, on or after the day it began.
     * @return RecurringItem|Refusal A refusal with code `noUnitFree` naming `unit` for a unit held already or retired.
     *
     * @throws \LogicException When a unit is given for an item with no numbered units, or not given for one with them.
     */
    public function bring(Person $holder, ItemPrice $term, ?ItemUnit $unit, string $startedOn, string $paidThrough): RecurringItem|Refusal
    {
        $item = Item::query()->whereKey($term->item_id)->firstOrFail();
        if ($item->numbered !== ($unit !== null) || ($unit !== null && $unit->item_id !== $item->id)) {
            throw new \LogicException('A holding of a service with numbered units holds one of its units, and only then.');
        }

        return $this->connections->connection()->transaction(function () use ($holder, $term, $unit, $startedOn, $paidThrough): RecurringItem|Refusal {
            Item::query()->whereKey($term->item_id)->lockForUpdate()->firstOrFail();
            if ($unit !== null) {
                $stored = ItemUnit::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();
                if ($stored->isRetired() || $this->reader->heldUnitKeys([$stored->id]) !== []) {
                    return new Refusal(RefusalCode::NoUnitFree, 'That unit is held already or deleted.', 'A unit is held by one holding at most.', ['unit' => 'Held or deleted.']);
                }
            }
            $holding = new RecurringItem([
                'item_id' => $term->item_id,
                'item_price_id' => $term->id,
                'item_unit_id' => $unit?->id,
                'holder_person_id' => $holder->id,
                'payer_person_id' => $holder->id,
                'billed_by' => MembershipBiller::ImportSource,
                'counted_from' => MembershipDetails::addDays($paidThrough, 1),
                'started_on' => $startedOn,
                'assigned_without_charge' => false,
            ]);
            $holding->save();
            (new RecurringItemPeriod(['recurring_item_id' => $holding->id, 'starts_on' => $startedOn, 'ends_on' => $paidThrough, 'invoice_line_id' => null]))->save();

            return $holding;
        });
    }

    /**
     * Switch a holding the store billed to this system's billing (MIG-28), in the step that stops the
     * charge there: from the day after the last day the store is paid through it is billed here, its terms
     * counted from that day. The days the store was paid for since the count are recorded as one span with
     * no invoice line, so the ledger gains nothing and this system never bills a day the store took. One
     * billed here already is answered as it is. It takes no billing lock of the payer: it only ever hands a
     * holding to this system, and the billing schedule reads who bills a holding under its own lock, so a
     * run under way either leaves it to the store or bills it from the day after, never both.
     *
     * @param  RecurringItem  $holding  The holding; it is given the stored values after the change.
     * @param  ?string  $paidThrough  The last day the store is paid through now, `Y-m-d`, on or after the
     *                                day recorded; null keeps the day recorded.
     *
     * @throws \LogicException For a day before the day recorded.
     */
    public function switchToHere(RecurringItem $holding, ?string $paidThrough = null): RecurringItem
    {
        return $this->connections->connection()->transaction(function () use ($holding, $paidThrough): RecurringItem {
            $stored = RecurringItem::query()->whereKey($holding->id)->lockForUpdate()->firstOrFail();
            if ($stored->billed_by !== MembershipBiller::Here) {
                $recorded = $this->reader->paidThroughOf([$stored->id])[$stored->id] ?? null;
                $paidThrough ??= $recorded;
                if ($recorded !== null && $paidThrough !== null && $paidThrough < $recorded) {
                    throw new \LogicException('A holding is switched paid through a day on or after the day recorded.');
                }
                if ($paidThrough !== null && $recorded !== null && $paidThrough > $recorded) {
                    (new RecurringItemPeriod(['recurring_item_id' => $stored->id, 'starts_on' => MembershipDetails::addDays($recorded, 1), 'ends_on' => $paidThrough, 'invoice_line_id' => null]))->save();
                }
                if ($paidThrough !== null) {
                    $stored->counted_from = MembershipDetails::addDays($paidThrough, 1);
                }
                $stored->billed_by = MembershipBiller::Here;
                $stored->save();
            }
            $holding->setRawAttributes($stored->getAttributes(), true);

            return $holding;
        });
    }

    /**
     * Cover a holding's next term under the included units that cover its holder with room (SVC-11): one
     * span from its next due day, given under the row and the membership, announced as renewed, as a paid
     * term is. Run by {@see IncludedTerms} inside its transaction, under the item's row lock, once it has
     * found the holding due and the room there; it checks nothing again.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  LineTerm  $days  The days covered: from its next due day to the day the cover gives.
     * @param  IncludedCover  $cover  The row with room, and the membership it covers the holder through.
     */
    public function coverIncluded(RecurringItem $holding, LineTerm $days, IncludedCover $cover): void
    {
        $this->addPeriod($holding, $days, null, $cover);
    }

    /**
     * The take, inside its transaction.
     *
     * @param  ItemTake  $take  The take.
     *
     * @throws TakeRefused Where anything refuses, so every write of the take is undone.
     */
    private function taking(ItemTake $take): ItemTaken
    {
        $item = Item::query()->whereKey($take->term->item_id)->lockForUpdate()->firstOrFail();
        $term = ItemPrice::query()->whereKey($take->term->id)->firstOrFail();
        $refusal = $this->takeRefusal($item, $term, $take->holder, $take->assigned, $take->amount);
        if ($refusal !== null) {
            throw new TakeRefused($refusal);
        }
        if ($term->term === ItemPriceTerm::Once) {
            return $this->takingOnce($take, $item, $term);
        }
        $entry = null;
        if ($item->numbered) {
            [$entry, $room] = $this->waitlists->forTake($item, $take->holder);
            if ($room <= 0) {
                throw new TakeRefused($this->waitlists->noUnitFor($entry));
            }
        }
        $unit = $item->numbered ? $this->freeUnit($item) : null;
        $payer = $this->payerOf($take->holder);
        $billingDay = $this->billingDayOf($take->holder, $item);
        // Priced by the preview's own path, under the item's lock, once the unit is chosen: of two takes of
        // the last included unit, the second sees the first one's span and is charged.
        $quote = $this->quoted($item, $term, $take->holder, $payer, $billingDay, $take->amount, null);
        if ($quote instanceof Refusal) {
            throw new TakeRefused($quote);
        }
        [$price, $cover] = $quote;
        $days = $price->days ?? throw new \LogicException('A recurring price pays for days.');
        $price = $this->withCredit($take, $price);
        $this->heldToShown($take, $price);
        $holding = new RecurringItem([
            'item_id' => $item->id,
            'item_price_id' => $term->id,
            'item_unit_id' => $unit?->id,
            'amount' => $take->amount,
            'holder_person_id' => $take->holder->id,
            'payer_person_id' => $payer->id,
            'billed_by' => MembershipBiller::Here,
            'counted_from' => $billingDay->countedFrom,
            'started_on' => $days->startsOn,
            ...$this->keyColumns->columns($take->assigned ? $take->actor() : ActedBy::system(), 'recurring_items', 'assigned'),
            'assigned_without_charge' => $take->withoutCharge,
            'assignment_reason' => $take->reason,
        ]);
        $holding->save();
        // The waitlist's entry ends here only where the unit is taken at once; a take that orders a charge
        // leaves it, its offer standing, until the charge has paid it, so a declined card keeps the place.
        if ($cover !== null) {
            $this->addPeriod($holding, $days, null, $cover);
            $this->accepted($entry, $take, $holding);

            return new ItemTaken($holding, null);
        }
        if ($take->withoutCharge || ! $price->charges()) {
            $this->addPeriod($holding, $days, null);
            $this->accepted($entry, $take, $holding);

            return new ItemTaken($holding, null);
        }
        $this->mayCharge($take, $payer);
        $words = ItemLineWords::of($item, $term->term, $unit?->number);
        $charge = $this->charged($take->actor(), $take->holder, $item, $payer, self::naming($price->line, $holding->public_id, $words), $words, self::ORIGIN_KEY_PREFIX.$holding->public_id, $days->startsOn, $this->waitWords($take, $take->by, $payer), $price->creditApplied);
        if ($charge === null) {
            $this->accepted($entry, $take, $holding);
        }

        return new ItemTaken($holding, $charge);
    }

    /**
     * The renewal, inside its transaction.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  ActedBy  $by  Who renews it.
     * @param  ?int  $shownPayerKey  The payer's row key, so a refusal may name them; null to name nobody.
     * @param  \Closure(RecurringItemView): ?Refusal  $notToCharge  Why who acts may not order the charge of
     *                                                              the holding as read under the locks; null where
     *                                                              they may.
     * @param  Money  $shown  The amount who acts was shown for it.
     *
     * @throws TakeRefused Where anything refuses, so every write of the renewal is undone.
     */
    private function renewing(RecurringItem $holding, ActedBy $by, ?int $shownPayerKey, \Closure $notToCharge, Money $shown): ItemTaken
    {
        $item = Item::query()->whereKey($holding->item_id)->lockForUpdate()->firstOrFail();
        $stored = RecurringItem::query()->whereKey($holding->id)->lockForUpdate()->firstOrFail();
        // The billing schedule's own lock of the payer, which it takes first and before any other, so a run
        // and a renewal of the same holding take turns and the later sees the earlier's line; the schedule
        // takes no item's lock. The ledger's and the payments' locks are left to them, in a take's order.
        if (! $this->locks->acquireForTransaction(BillingSchedule::LOCK.$stored->payer_person_id, self::BILLING_LOCK_WAIT_SECONDS)) {
            throw new TakeRefused(new Refusal(RefusalCode::Unavailable, 'This account is being billed right now. Try again shortly.', 'A run of the billing schedule held the payer\'s lock past the wait.'));
        }
        $view = $this->reader->view($stored);
        $refusal = $this->renewalRefusal($view, false);
        if ($refusal !== null) {
            throw new TakeRefused($refusal);
        }
        $whose = match (true) {
            $by->isPerson($view->payer) => 'your',
            $view->payer->id === $view->holder->id => 'their',
            $shownPayerKey === $view->payer->id => "{$view->payer->display_name}'s",
            default => 'the',
        };
        $waitWords = "You can't renew this until {$whose} payment for it has gone through.";
        $this->refuseWhileChargeUnderWay($item, $view->holder, $view->payer, $waitWords);
        $refusal = $this->renewalRefusal($view, $this->reader->withOpenLines([$view]) !== []);
        if ($refusal !== null) {
            throw new TakeRefused($refusal);
        }
        if (($by->isPerson($view->holder) || $by->isPerson($view->payer)) && $item->taken_by !== ItemTakenBy::Anyone
            && $this->statuses->getStatusNow($view->holder)->status !== MembershipStatus::Good) {
            throw new TakeRefused(new Refusal(RefusalCode::NotInGoodStanding, 'You can\'t renew this until your membership is in good standing.', 'The holder\'s standing is not good (SVC-1).'));
        }
        // Priced by the read's own path, under the locks: what it would charge now is held to what was shown.
        [$days, $cost, , $cover] = $this->renewalPart($view);
        $line = $this->priced($this->renewalLine($view, $cost, $days), $days->startsOn, $view->payer);
        if ($line instanceof Refusal) {
            throw new TakeRefused($line);
        }
        $charges = $cover === null && $line->total()->amount > 0;
        // The payer's credit comes off what it charges, read under their lock, as the read's own path works it.
        $credit = $this->ledger->creditToApply($view->payer, $charges ? $line->total()->amount : 0);
        if ($credit instanceof Refusal) {
            throw new TakeRefused($credit);
        }
        // Who may charge is asked of the payer read under the locks, never of one read before them.
        $notAllowed = $charges ? $notToCharge($view) : null;
        // The amount shown first, so a renewal shown free that would now charge is told its price. A caller
        // who may not charge is held to the price before the payer's credit, which no read shows them, so
        // the refusal tells them nothing of that credit.
        $refusal = ShownTotal::refusal($shown, $charges ? $line->total()->minus(new Money($notAllowed === null ? $credit : 0, $line->total()->currency))->amount : 0, $line->total()->currency);
        if ($refusal !== null) {
            throw new TakeRefused($refusal);
        }
        if ($notAllowed !== null) {
            throw new TakeRefused($notAllowed);
        }
        if (! $charges) {
            $this->addPeriod($stored, $days, null, $cover);

            return new ItemTaken($stored, null);
        }

        return new ItemTaken($stored, $this->charged($by, $view->holder, $item, $view->payer, $line, $view->words(), self::RENEWAL_ORIGIN_KEY_PREFIX.$this->randomId(), $days->startsOn, $waitWords, $credit));
    }

    /**
     * Why a holding is not renewed whoever asks, if it is not: ended, still active, or with a line open.
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  bool  $lineOpen  Whether a line of it is still open.
     */
    private function renewalRefusal(RecurringItemView $view, bool $lineOpen): ?Refusal
    {
        $today = $this->days->today();
        if ($view->details->renewableOn($today, $lineOpen)) {
            return null;
        }
        if ($view->item->donation) {
            return new Refusal(RefusalCode::RecurringItemNotRenewable, 'A donation can\'t be renewed. Give again from the Store.', 'A holding of a donation is not renewed (PAY-18).');
        }
        if ($view->stateOn($today) === RecurringItemState::Ended) {
            return new Refusal(RefusalCode::RecurringItemEnded, 'This has ended, so it can\'t be renewed. Take the item again from the Store.', 'The holding was undone, asked to end, or its unit was found empty.');
        }

        if ($view->stateOn($today) === RecurringItemState::Active) {
            return new Refusal(RefusalCode::RecurringItemStillRuns, 'This is still yours, so there is nothing to renew yet.', 'The holding is active.');
        }

        return new Refusal(RefusalCode::RecurringItemStillRuns, 'You can\'t renew this until its last payment is settled.', 'A line of the holding is still open.');
    }

    /**
     * The days a renewal pays for or is given, and their price, as a take's first part is priced
     * ({@see firstPart()}): from today to the day before the holding's next billing day, counted from the
     * day its own terms are counted from, so the billing schedule bills its next term from there, at its
     * own amount; and, where its holder has room on a row of the included units today, ending with the
     * included term.
     *
     * @param  RecurringItemView  $view  The holding.
     * @return array{0: LineTerm, 1: Money, 2: BillingDay, 3: ?IncludedCover}
     */
    private function renewalPart(RecurringItemView $view): array
    {
        $today = $this->days->today();
        $billingDay = new BillingDay($view->holding->counted_from);
        [$days, $cost] = $this->firstPart($billingDay, $view->item, $view->term, $view->holding->amount);
        if ($days === null) {
            throw new \LogicException('A recurring item is at a price that pays for days.');
        }
        $cover = $view->item->numbered ? $this->included->roomFor($view->item, $view->holder, $today, $view->holding) : null;
        if ($cover !== null) {
            $days = new LineTerm($today, $cover->endsOn($days->lastDay()));
        }

        return [$days, $cost, $billingDay, $cover];
    }

    /**
     * A renewal's line to price, as a take's is.
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  Money  $cost  What its days cost.
     * @param  LineTerm  $days  Its days.
     */
    private function renewalLine(RecurringItemView $view, Money $cost, LineTerm $days): DueItem
    {
        return new DueItem($view->lineType(), $view->holding->public_id, $view->words(), $cost, $days, ItemLineWords::taxClassKeyOf($view->item), classOfType: ItemLineWords::classOfTypeOf($view->item));
    }

    /**
     * Refuse while a charge a take or a renewal of the same item for the same holder ordered is not
     * settled (PAY-16).
     *
     * @param  Item  $item  The item, its row locked.
     * @param  Person  $holder  Who holds it, or will.
     * @param  Person  $payer  Who pays.
     * @param  string  $words  The words that refuse it.
     *
     * @throws TakeRefused With `paymentUnderWay` while that charge is not settled.
     */
    private function refuseWhileChargeUnderWay(Item $item, Person $holder, Person $payer, string $words): void
    {
        if ($this->reader->takeChargeUnderWay($item, $holder, $payer)) {
            throw new TakeRefused(new Refusal(RefusalCode::PaymentUnderWay, $words, 'A charge an earlier take or renewal of the same item for the same person ordered is not settled.'));
        }
    }

    /**
     * A new random id, for the origin key of a take paid once or of a renewal.
     */
    private function randomId(): string
    {
        return PublicId::fromBits($this->random->bytes(16))->value;
    }

    /**
     * A take at a price paid once, inside its transaction: one line whose record is the item, charged to
     * the saved method of the person who pays, and nothing held.
     *
     * @param  ItemTake  $take  The take, at a price paid once.
     * @param  Item  $item  The item, its row locked.
     * @param  ItemPrice  $term  The price.
     *
     * @throws TakeRefused Where anything refuses, so every write of the take is undone.
     */
    private function takingOnce(ItemTake $take, Item $item, ItemPrice $term): ItemTaken
    {
        $payer = $this->payerOf($take->holder);
        $today = $this->days->today();
        $quote = $this->quoted($item, $term, $take->holder, $payer, $this->billingDayOf($take->holder, $item), $take->amount, null);
        if ($quote instanceof Refusal) {
            throw new TakeRefused($quote);
        }
        $price = $this->withCredit($take, $quote[0]);
        $this->heldToShown($take, $price);
        if (! $price->charges()) {
            return new ItemTaken(null, null);
        }
        $this->mayCharge($take, $payer);

        return new ItemTaken(null, $this->charged($take->actor(), $take->holder, $item, $payer, $price->line, $price->line->item->words, self::ORIGIN_KEY_PREFIX.$this->randomId(), $today, $this->waitWords($take, $take->by, $payer), $price->creditApplied));
    }

    /**
     * Raise a take's invoice of one line, spend the payer's credit on it, and order the charge of what is
     * left to the saved method of the person who pays, recorded under whoever orders it for them (PAY-32).
     * Where the credit pays the line in full, no charge is ordered: the line's handler gives what it pays
     * for at once. While a charge an earlier take of the same item for the same person ordered is not
     * settled, nothing is charged (PAY-16).
     *
     * @param  ActedBy  $actor  Who acts.
     * @param  Person  $holder  Who holds it, or will.
     * @param  Item  $item  The item, its row locked.
     * @param  Person  $payer  Who pays.
     * @param  PricedLine  $line  The line, costing something.
     * @param  string  $words  What the charge says.
     * @param  string  $originKey  The origin key of the invoice and the charge.
     * @param  string  $onDay  The day it is raised on, `Y-m-d`.
     * @param  string  $waitWords  The words that refuse it while that earlier charge is not settled.
     * @param  int  $credit  What of the payer's credit comes off it, read under their lock
     *                       ({@see Ledger::creditToApply()}), in minor units.
     * @return ?Charge The charge ordered; null where the credit paid the line in full.
     *
     * @throws TakeRefused Where nobody acts, with `paymentUnderWay` while that earlier charge is not
     *                     settled, or where the ledger or the charger refuses.
     */
    private function charged(ActedBy $actor, Person $holder, Item $item, Person $payer, PricedLine $line, string $words, string $originKey, string $onDay, string $waitWords, int $credit): ?Charge
    {
        if ($actor->isSystem()) {
            throw new TakeRefused(StandardRefusals::permissionMissing(Permission::MoneyInvoicePay));
        }
        $this->refuseWhileChargeUnderWay($item, $holder, $payer, $waitWords);
        $invoice = $this->ledger->raise(new NewInvoice($payer, LedgerInvoiceType::PlanChange, [$line], $onDay, originKey: $originKey, chargeOrdered: true));
        if ($invoice instanceof Refusal) {
            throw new TakeRefused($invoice);
        }
        $spent = $credit > 0 ? $this->ledger->spendCredit($invoice, $credit) : 0;
        if ($spent instanceof Refusal) {
            throw new TakeRefused($spent);
        }
        if ($this->ledgerReader->view($invoice)->owed() <= 0) {
            $this->log->info('A take paid in full with credit, with no charge', ['originKey' => $originKey, 'credit' => $spent]);

            return null;
        }
        $orderedBy = $actor->isPerson($payer) ? null : $actor;
        $charge = $this->charger->chargeSavedPaymentMethod(new ChargeOrder($payer, $this->ledgerReader->linesOf($invoice), PaymentsChargeOrigin::ItemTaken, $words, $orderedBy === null, $originKey, $orderedBy));
        if ($charge instanceof Refusal) {
            throw new TakeRefused($charge);
        }

        return $charge;
    }

    /**
     * End, as accepted, the holder's entry on the item's waitlist where the take has the unit at once:
     * nothing charged, or the payer's credit paid it.
     *
     * @param  ?ItemWaitlistEntry  $entry  The holder's entry not ended, its row locked; null for none.
     * @param  ItemTake  $take  The take.
     * @param  RecurringItem  $holding  The holding it opened.
     */
    private function accepted(?ItemWaitlistEntry $entry, ItemTake $take, RecurringItem $holding): void
    {
        if ($entry !== null) {
            $this->waitlists->accepted($entry, $take->actor(), $holding->id);
        }
    }

    /**
     * Refuse a take that would charge where who acts may not order a charge on the saved method of the
     * payer read under the item's lock (PAY-19): the caller's check asked again of that payer, so a payer
     * changed since it was first asked is never charged on a check of the one before.
     *
     * @param  ItemTake  $take  The take.
     * @param  Person  $payer  Who pays, as read under the item's lock.
     *
     * @throws TakeRefused With the check's refusal.
     */
    private function mayCharge(ItemTake $take, Person $payer): void
    {
        $refusal = $take->notToCharge === null ? null : ($take->notToCharge)($payer);
        if ($refusal !== null) {
            throw new TakeRefused($refusal);
        }
    }

    /**
     * A take's price with what of the payer's credit comes off what it charges, read under the payer's lock
     * ({@see Ledger::creditToApply()}): nothing where it is given without charge.
     *
     * @param  ItemTake  $take  The take.
     * @param  ItemTakePrice  $price  What it would cost, as the preview's path priced it.
     *
     * @throws TakeRefused With `notFound` where the payer was merged into another person.
     */
    private function withCredit(ItemTake $take, ItemTakePrice $price): ItemTakePrice
    {
        $credit = $this->ledger->creditToApply($price->payer, $take->withoutCharge ? 0 : $price->charge());
        if ($credit instanceof Refusal) {
            throw new TakeRefused($credit);
        }

        return $price->withCredit($credit);
    }

    /**
     * The words that refuse a take while an earlier one's charge is not settled: to the person who pays, of
     * their own first payment; to the holder who does not pay, or to an admin, of the payer's first
     * payment by name where who acts was found to see that same payer, and of the first payment where they
     * may not, or where the payer read under the item's lock is another person than the one checked.
     *
     * @param  ItemTake  $take  The take.
     * @param  ?Person  $by  Who acts; null for an integration key, which is told as an admin is.
     * @param  Person  $payer  Who pays for the holder.
     */
    private function waitWords(ItemTake $take, ?Person $by, Person $payer): string
    {
        $whose = match (true) {
            $by !== null && $by->id === $payer->id => 'your',
            $payer->id === $take->holder->id => 'their',
            $take->shownPayerKey === $payer->id => "{$payer->display_name}'s",
            default => 'the',
        };
        $what = $by !== null && ($by->id === $payer->id || $by->id === $take->holder->id) ? 'buy this again' : "give {$take->holder->display_name} this again";

        return "You can't {$what} until {$whose} first payment for it has gone through.";
    }

    /**
     * Why a take at a price is refused before anything is written, if it is.
     *
     * @param  Item  $item  The price's item.
     * @param  ItemPrice  $term  The price.
     * @param  Person  $holder  Who would hold it, or give it.
     * @param  bool  $assigned  Whether an admin assigns it.
     * @param  ?int  $amount  The amount the giver chose; null for none.
     */
    private function takeRefusal(Item $item, ItemPrice $term, Person $holder, bool $assigned, ?int $amount): ?Refusal
    {
        if (! $item->offered || ! $term->offered || (! $assigned && $item->taken_by === ItemTakenBy::AdminsAssign)
            || ($assigned && ($item->donation || $term->term === ItemPriceTerm::Once))) {
            return new Refusal(RefusalCode::UnknownReference, 'That item is not offered at that price.', 'The price, or its item, is not offered now, only admins give the item, or a donation or a price paid once is assigned.', ['itemPriceId' => 'Not a price offered now.']);
        }
        if ($term->price_amount === null && $amount === null) {
            return new Refusal(RefusalCode::InvalidArgument, 'Give the amount you choose.', 'The price has no amount of its own, so amount is needed.', ['amount' => 'Needed for this price.']);
        }
        if ($term->price_amount !== null && $amount !== null) {
            return new Refusal(RefusalCode::InvalidArgument, 'This price has its own amount, so no other amount is given.', 'amount is given only for a price with no amount of its own.', ['amount' => 'Not for this price.']);
        }
        if (! $assigned && $item->taken_by !== ItemTakenBy::Anyone && $this->statuses->getStatusNow($holder)->status !== MembershipStatus::Good) {
            return new Refusal(RefusalCode::NotInGoodStanding, 'This item is taken by a member in good standing.', 'The holder\'s standing is not good (SVC-1).');
        }

        return null;
    }

    /**
     * The first free unit of an item, its row locked; refused where none is.
     *
     * @param  Item  $item  The item, its row locked.
     *
     * @throws TakeRefused With `noUnitFree` where every unit is held or retired.
     */
    private function freeUnit(Item $item): ItemUnit
    {
        foreach ($this->units->free($item) as $free) {
            $unit = ItemUnit::query()->whereKey($free->id)->lockForUpdate()->firstOrFail();
            if (! $unit->isRetired() && $this->reader->heldUnitKeys([$unit->id]) === []) {
                return $unit;
            }
        }
        throw new TakeRefused(new Refusal(RefusalCode::NoUnitFree, 'Every unit of this service is taken.', 'No unit of the service is neither held nor retired.'));
    }

    /**
     * Who pays for a person's holding: whoever pays for the membership that covers them, the household's
     * payer for a household; the person where none does.
     *
     * @param  Person  $holder  The person.
     */
    private function payerOf(Person $holder): Person
    {
        $membership = $this->statuses->getStatusNow($holder)->membership;
        if ($membership === null) {
            return $holder;
        }
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        $payerKey = $household instanceof Household ? $household->payer_person_id : $membership->payer_person_id;

        return Person::query()->whereKey($payerKey)->first() ?? $holder;
    }

    /**
     * The day a person's recurring item is counted from: for a donation, today, the day it is given
     * (PAY-18); for any other, their membership's account's billing day, where one was begun, and today
     * otherwise, which begins a day of the recurring item's own.
     *
     * @param  Person  $holder  The person.
     * @param  Item  $item  The item.
     */
    private function billingDayOf(Person $holder, Item $item): BillingDay
    {
        if ($item->donation) {
            return new BillingDay($this->days->today());
        }
        $membership = $this->statuses->getStatusNow($holder)->membership;

        return ($membership === null ? null : $this->billingDays->forMembership($membership)) ?? new BillingDay($this->days->today());
    }

    /**
     * The days of a take's first part of a term, from today to the day before the next billing day, and
     * their price, prorated by the day and rounded down (PAY-33, PAY-42). A donation's first term is
     * counted from today, so it is charged whole (PAY-18). A price paid once pays for no days, at its
     * amount.
     *
     * @param  BillingDay  $billingDay  The day it is counted from.
     * @param  Item  $item  The item.
     * @param  ItemPrice  $term  The price.
     * @param  ?int  $amount  The amount the giver chose; null for the price's own.
     * @return array{0: ?LineTerm, 1: Money}
     */
    private function firstPart(BillingDay $billingDay, Item $item, ItemPrice $term, ?int $amount): array
    {
        $cost = $this->amountOf($term, $amount);
        $length = $term->term->recurs();
        if ($length === null) {
            return [null, $cost];
        }
        $today = $this->days->today();
        $whole = new Term($billingDay, $length, $billingDay->onOrBefore($today));

        return [new LineTerm($today, $whole->lastDay), $item->donation ? $cost : Proration::partTerm($whole, $today, $cost)->amount];
    }

    /**
     * A take's first part, or a price paid once, priced: the one path the preview and the take share, so a
     * take charges what its preview answered for the same price and chosen amount at that moment. Its days
     * from today to the day before the next billing day, or a donation's whole first term, or none for a
     * price paid once; where its holder has room on a row of the included units today, ending with the
     * included term, without charge (SVC-11). The take asks it under the item's lock, once the unit is
     * chosen. A price paid once is priced as billed, for its item under its words; a recurring price for
     * the price, under its words, and a take bills it for its holding under its own ({@see naming()}).
     *
     * @param  Item  $item  The price's item.
     * @param  ItemPrice  $term  The price.
     * @param  Person  $holder  Who would hold it, or give it.
     * @param  Person  $payer  Who would pay.
     * @param  BillingDay  $billingDay  The day its terms are counted from.
     * @param  ?int  $amount  The amount the giver chose; null for the price's own.
     * @param  ?int  $freeUnits  How many units are free to the holder, for the preview; null otherwise.
     * @return array{0: ItemTakePrice, 1: ?IncludedCover}|Refusal What the price quote refuses.
     */
    private function quoted(Item $item, ItemPrice $term, Person $holder, Person $payer, BillingDay $billingDay, ?int $amount, ?int $freeUnits): array|Refusal
    {
        [$days, $cost] = $this->firstPart($billingDay, $item, $term, $amount);
        $cover = $days === null ? null : $this->included->roomFor($item, $holder, $this->days->today());
        if ($days !== null && $cover !== null) {
            $days = new LineTerm($days->startsOn, $cover->endsOn($days->lastDay()));
        }
        // A price paid once is billed for its item, so a rule asks of the same record in the preview and the
        // take; a recurring price for a holding that does not exist before the take, so for its price.
        $forId = $term->term === ItemPriceTerm::Once ? $item->public_id : $term->public_id;
        $line = $this->priced(new DueItem(ItemLineWords::typeOf($item, $term->term), $forId, ItemLineWords::of($item, $term->term, null), $cost, $days, ItemLineWords::taxClassKeyOf($item), classOfType: ItemLineWords::classOfTypeOf($item)), $days === null ? $this->days->today() : $days->startsOn, $payer);
        if ($line instanceof Refusal) {
            return $line;
        }

        return [new ItemTakePrice($days, $line, $payer, $billingDay, $freeUnits, $cover?->with), $cover];
    }

    /**
     * A line as it was priced, billed for another record under other words: what it costs, its adjustments
     * and its taxes are the same, so what is charged is what was worked out and compared.
     *
     * @param  PricedLine  $line  The line as priced.
     * @param  string  $forId  The public id of what it is billed for: the holding.
     * @param  string  $words  What it says, for the payer.
     */
    private static function naming(PricedLine $line, string $forId, string $words): PricedLine
    {
        $item = $line->item;

        return new PricedLine(new DueItem($item->type, $forId, $words, $item->amount, $item->term, $item->taxClassKey, $item->givesBackTaxes, $item->givesBackClassKey, $item->givesBackLineId, $item->classOfType), $line->adjustments, $line->taxes, $line->taxClassKey);
    }

    /**
     * Hold a take to the amount its caller was shown, worked out under the item's lock and the payer's before
     * anything is written: what it charges less the payer's credit that comes off, and nothing where it is
     * given without charge, included, or priced at nothing ({@see ShownTotal}).
     *
     * @param  ItemTake  $take  The take.
     * @param  ItemTakePrice  $price  What it would cost, as the preview's path priced it.
     *
     * @throws TakeRefused With `priceChanged` where the amount shown is not what it would charge.
     */
    private function heldToShown(ItemTake $take, ItemTakePrice $price): void
    {
        $refusal = ShownTotal::refusal($take->expectedTotal, $take->withoutCharge ? 0 : $price->amountDue(), $price->line->total()->currency);
        if ($refusal !== null) {
            throw new TakeRefused($refusal);
        }
    }

    /**
     * What one term at a price costs: the amount the giver chose, or the price's own.
     *
     * @param  ItemPrice  $term  The price.
     * @param  ?int  $amount  The amount the giver chose; null for the price's own.
     *
     * @throws \LogicException When neither is there, which the refusals of a take never let by.
     */
    private function amountOf(ItemPrice $term, ?int $amount): Money
    {
        return $amount === null
            ? ($term->price() ?? throw new \LogicException('A price with no amount is taken with the amount the giver chose.'))
            : new Money($amount, $term->price_currency);
    }

    /**
     * One thing to bill as the price quote prices it.
     *
     * @param  DueItem  $item  The thing.
     * @param  string  $onDay  The day it is priced on.
     * @param  Person  $payer  Who would pay.
     * @return PricedLine|Refusal What the price quote refuses.
     */
    private function priced(DueItem $item, string $onDay, Person $payer): PricedLine|Refusal
    {
        $lines = $this->quotes->quote(new PriceRequest([$item], $onDay, $payer->public_id));

        return $lines instanceof Refusal ? $lines : $lines[0];
    }

    /**
     * Record a paid span of a holding, and announce that it began, the first span, or was renewed; a
     * holding's first span also sends its notice, by a job, unless it is a donation's.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  LineTerm  $days  The days paid for.
     * @param  ?int  $lineKey  The line that paid for them; null for none.
     * @param  ?IncludedCover  $cover  The included units they were given under, with the membership; null
     *                                 for none.
     */
    private function addPeriod(RecurringItem $holding, LineTerm $days, ?int $lineKey, ?IncludedCover $cover = null): void
    {
        $first = ! RecurringItemPeriod::query()->where('recurring_item_id', $holding->id)->exists();
        $under = $cover === null ? [] : ['item_included_unit_id' => $cover->with->row->id, 'membership_id' => $cover->membership?->id];
        (new RecurringItemPeriod(['recurring_item_id' => $holding->id, 'starts_on' => $days->startsOn, 'ends_on' => $days->endsOn, 'invoice_line_id' => $lineKey, ...$under]))->save();
        $this->hooks->announce($first ? HookName::RecurringItemStarted : HookName::RecurringItemRenewed, [...$this->about($holding), 'paidThrough' => $days->endsOn]);
        if ($first && ! Item::query()->whereKey($holding->item_id)->where('donation', true)->exists()) {
            $this->jobs->dispatch(new SendRecurringItemNotice($holding->item_unit_id === null ? RecurringItemNotices::TAKEN : RecurringItemNotices::UNIT_ASSIGNED, $holding->public_id));
        }
    }

    /**
     * What a hook about a holding names.
     *
     * @param  RecurringItem  $holding  The holding.
     * @return array<string, string|int|bool|null>
     */
    private function about(RecurringItem $holding): array
    {
        return [
            'recurringItemId' => $holding->public_id,
            'itemId' => (string) Item::query()->whereKey($holding->item_id)->value('public_id'),
            'personId' => (string) Person::query()->whereKey($holding->holder_person_id)->value('public_id'),
        ];
    }
}
