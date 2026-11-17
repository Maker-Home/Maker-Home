<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Memberships\Standing;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Services\ServiceHoldingState;
use App\Enums\Services\ServiceTakenBy;
use App\Jobs\Services\SendServiceHoldingNotice;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Services\Service;
use App\Models\Services\ServiceHolding;
use App\Models\Services\ServiceHoldingPeriod;
use App\Models\Services\ServiceTerm;
use App\Models\Services\ServiceUnit;
use App\Models\Services\UnitRelease;
use App\Services\Billing\BillingDays;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\Charger;
use App\Support\Api\StandardRefusals;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Proration;
use App\Support\Billing\Term;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PaidLine;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeOrder;
use App\Support\Refusal;
use App\Support\Services\ServiceTake;
use App\Support\Services\ServiceTaken;
use App\Support\Services\ServiceTakePrice;
use App\Support\Services\TakeRefused;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * The holdings of extra services (docs/design.md SVC-2 to SVC-6, SVC-8, MIG-28; decisions 11, 36 and 63
 * of the plan): the one place a holding is taken, assigned, paid for, ended, undone, brought by an import
 * and switched to this system's billing, and a unit found empty. Who may do each is the permission
 * function's and the operation's; each change is audited.
 *
 * A take locks its service's row and then its unit's, so two takes of one service take turns and a unit is
 * never retired as it is taken; the unit is held from the moment the take is written, inside the
 * transaction that orders its charge, so of two people taking the last unit one holds it and the other is
 * refused before any charge is ordered (decision 11). The units the service's waitlist asks are free to
 * nobody else, and a person holding a live offer takes the unit held for them; a take by a person on the
 * waitlist ends their entry, whether or not its charge then succeeds (SVC-10). A unit found empty is
 * offered to the waitlist under the same lock. The payer's lock comes after, taken by the ledger
 * and the charger, so the order of locks is the one every path keeps. A take charges the days up to the
 * day before the next billing day of the holder's account, prorated (PAY-33), so the holding then falls
 * into step and renews with whatever else is due on that day; a take the price quote prices at nothing
 * raises no invoice and orders no charge, and its days are recorded at once. A take whose charge fails or
 * is dropped is undone: the holding ends, its unit is free at once, and its line is voided, so nobody is
 * chased for a service they never held; it opens no recovery case. Everything that can refuse is checked
 * inside the take's transaction, and a refusal there undoes the whole take ({@see TakeRefused}).
 */
final readonly class ServiceHoldings
{
    /** The beginning of the origin key of a take's invoice and charge, unique across the parts. */
    public const string ORIGIN_KEY_PREFIX = 'serviceTaken:';

    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  ServiceHoldingReader  $reader  The holdings as they stand.
     * @param  ServiceUnits  $units  The free units.
     * @param  ServiceWaitlists  $waitlists  The units the waitlist asks, the offer a holder holds, and a unit offered on.
     * @param  MembershipStandings  $standings  The holder's standing.
     * @param  BillingDays  $billingDays  The billing day of the holder's account.
     * @param  PriceQuotes  $quotes  The price of a take.
     * @param  Ledger  $ledger  Raises a take's invoice, and voids its line when it is undone.
     * @param  LedgerReader  $ledgerReader  The lines of an invoice, and what each owes.
     * @param  Charger  $charger  Orders a take's charge.
     * @param  HookAnnouncer  $hooks  Announces a holding begun, renewed and ended.
     * @param  Dispatcher  $jobs  Pushes the notice a take sends.
     * @param  MembershipDays  $days  Today, and the moment now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ServiceHoldingReader $reader,
        private ServiceUnits $units,
        private ServiceWaitlists $waitlists,
        private MembershipStandings $standings,
        private BillingDays $billingDays,
        private PriceQuotes $quotes,
        private Ledger $ledger,
        private LedgerReader $ledgerReader,
        private Charger $charger,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * What taking a service now would charge, written nowhere.
     *
     * @param  Person  $holder  Who would hold it.
     * @param  ServiceTerm  $term  The term it would be billed on.
     * @param  bool  $assigned  Whether an admin would assign it, so a service only admins give is priced and
     *                          the holder's standing is not asked.
     * @return ServiceTakePrice|Refusal A refusal: `unknownReference` naming `serviceTermId` for a term or a
     *                                  service not offered, or one only admins give to a member's own take;
     *                                  `notInGoodStanding` for a member's own take by a holder not in good
     *                                  standing; what the price quote refuses.
     */
    public function price(Person $holder, ServiceTerm $term, bool $assigned): ServiceTakePrice|Refusal
    {
        $service = Service::query()->whereKey($term->service_id)->firstOrFail();
        $refusal = $this->takeRefusal($service, $term, $holder, $assigned);
        if ($refusal !== null) {
            return $refusal;
        }
        $payer = $this->payerOf($holder);
        $billingDay = $this->billingDayOf($holder);
        [$days, $amount] = $this->firstPart($billingDay, $term);
        $line = $this->priced(new DueItem(InvoiceLineType::ServiceTerm, $term->public_id, $this->words($service, $term, null), $amount, $days, $service->tax_class_key), $days->startsOn, $payer);
        if ($line instanceof Refusal) {
            return $line;
        }

        return new ServiceTakePrice($days, $line, $payer, $billingDay, $service->numbered ? $this->waitlists->freeTo($service, $holder) : null);
    }

    /**
     * Take a service, or assign it: the holding, its unit held, and its first part of a term charged to the
     * saved method of the person who pays for the holder, recorded under the admin who orders it for them,
     * or given without charge, or priced at nothing.
     *
     * @param  ServiceTake  $take  The take.
     * @return ServiceTaken|Refusal A refusal: `unknownReference` naming `serviceTermId` for a term or a
     *                              service not offered, or one only admins give to a member's own take;
     *                              `notInGoodStanding` for a member's own take by a holder not in good
     *                              standing; `noUnitFree` where no unit is free to the holder, every one
     *                              held, retired or asked by the waitlist; `offerRanOut` for that where
     *                              the last offer the holder's entry was given ran out; what the
     *                              price quote, the ledger or the charger refuses (`noSavedMethod` among
     *                              them); `permissionMissing` where nobody but a key acts and a charge
     *                              would be ordered. Nothing is written where it refuses.
     */
    public function take(ServiceTake $take): ServiceTaken|Refusal
    {
        try {
            return $this->database->transaction(fn (): ServiceTaken => $this->taking($take));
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
            || ServiceHoldingPeriod::query()->where('invoice_line_id', $line->id)->exists()) {
            return;
        }
        $this->addPeriod($holding, new LineTerm($line->term_starts_on, $line->term_ends_on), $line->id);
    }

    /**
     * Undo the takes a charge was for, where it failed or was dropped: each holding it paid for that has no
     * paid span yet ends now, its unit free at once, and what is left of its line is voided, so nothing is
     * owed for it. Told by the charge worker inside the transaction that records the outcome; it opens no
     * recovery case, and does nothing for a charge that succeeded.
     *
     * @param  Charge  $charge  The charge, settled.
     */
    public function undoFailedTakes(Charge $charge): void
    {
        if (! in_array($charge->state, [PaymentsChargeState::Failed, PaymentsChargeState::Dropped], true)) {
            return;
        }
        $lineKeys = ChargeLine::query()->where('charge_id', $charge->id)->orderBy('position')->pluck('invoice_line_id')->all();
        foreach (InvoiceLine::query()->whereIn('id', $lineKeys)->where('type', InvoiceLineType::ServiceTerm->value)->orderBy('id')->get() as $line) {
            $holding = $this->reader->find($line->for_record);
            if ($holding === null || $holding->isUndone() || ServiceHoldingPeriod::query()->where('service_holding_id', $holding->id)->exists()) {
                continue;
            }
            $holding->undone_at = CarbonImmutable::instance($this->days->now());
            $holding->save();
            $figures = $this->ledgerReader->figures([$line->id])[$line->id];
            $left = $figures->total - $figures->voided;
            $invoice = Invoice::query()->whereKey($line->invoice_id)->firstOrFail();
            if ($left > 0 && ! $figures->void) {
                $voided = $this->ledger->adjust($invoice, $line, LedgerAdjustmentType::Void, $left, 'The service was not taken, as the charge for it did not go through.', null);
                if ($voided instanceof Refusal) {
                    $this->log->warning('The line of a take undone was not voided', ['serviceHoldingId' => $holding->public_id, 'code' => $voided->code->value]);
                }
            }
            $this->log->info('Take of a service undone', ['serviceHoldingId' => $holding->public_id, 'chargeId' => $charge->public_id, 'state' => $charge->state->value]);
        }
    }

    /**
     * Ask to end a holding (SVC-8): it renews no more and runs to the end of what is paid; its unit stays
     * held until an admin finds it empty. A holding asked to end already, or ended, is answered as it is.
     *
     * @param  ServiceHolding  $holding  The holding; it is given the stored values after the change.
     */
    public function end(ServiceHolding $holding): ServiceHolding
    {
        return $this->database->transaction(function () use ($holding): ServiceHolding {
            $stored = ServiceHolding::query()->whereKey($holding->id)->lockForUpdate()->firstOrFail();
            if ($stored->ending_asked_at === null && $this->reader->view($stored)->stateOn($this->days->today()) !== ServiceHoldingState::Ended) {
                $stored->ending_asked_at = CarbonImmutable::instance($this->days->now());
                $stored->save();
            }
            $holding->setRawAttributes($stored->getAttributes(), true);

            return $holding;
        });
    }

    /**
     * Confirm a unit found empty (SVC-8): its holding has ended or expired, and the unit is free from now
     * on. The holding then stands ended, its end is announced, and the unit is offered to the service's
     * waitlist (SVC-10). The service's lock is taken first, as every path that takes or frees a unit does.
     *
     * @param  ServiceUnit  $unit  The unit.
     * @param  ?Person  $by  The admin who confirms it.
     * @return UnitRelease|Refusal A refusal: `unitNotHeld` for a unit no holding holds; `holdingStillRuns`
     *                             for a unit whose holding is active or in grace.
     */
    public function confirmEmpty(ServiceUnit $unit, ?Person $by): UnitRelease|Refusal
    {
        return $this->database->transaction(function () use ($unit, $by): UnitRelease|Refusal {
            $service = Service::query()->whereKey($unit->service_id)->lockForUpdate()->firstOrFail();
            ServiceUnit::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();
            $holding = $this->reader->holdingOfUnit($unit);
            if ($holding === null) {
                return new Refusal(RefusalCode::UnitNotHeld, 'No holding holds this unit, so it is free already.', 'The unit is held by no holding that was not undone or found empty.');
            }
            $state = $this->reader->view($holding)->stateOn($this->days->today());
            if (in_array($state, [ServiceHoldingState::Active, ServiceHoldingState::Grace], true)) {
                return new Refusal(RefusalCode::HoldingStillRuns, 'This unit\'s holding still runs, so it is found empty only once the holding has ended or expired.', "The holding is {$state->value}.");
            }
            $release = new UnitRelease(['service_unit_id' => $unit->id, 'service_holding_id' => $holding->id, 'confirmed_by_person_id' => $by?->id, 'confirmed_at' => $this->days->now()]);
            $release->save();
            $this->hooks->announce(HookName::ServiceEnded, $this->about($holding));
            $this->waitlists->offer($service);

            return $release;
        });
    }

    /**
     * Bring a holding the import found (MIG-28): billed by the store it was paid at, paid through a day,
     * announced to nobody (MIG-22). It is billed here only once it is switched ({@see switchToHere()}).
     *
     * @param  Person  $holder  Who holds it, who also pays for it.
     * @param  ServiceTerm  $term  The term it is billed on there.
     * @param  ?ServiceUnit  $unit  The unit it holds, for a service with numbered units; null otherwise.
     * @param  string  $startedOn  The day it began, `Y-m-d`.
     * @param  string  $paidThrough  The last day paid for there, `Y-m-d`, on or after the day it began.
     * @return ServiceHolding|Refusal A refusal with code `noUnitFree` naming `unit` for a unit held already or retired.
     *
     * @throws \LogicException When a unit is given for a service with no numbered units, or not given for one with them.
     */
    public function bring(Person $holder, ServiceTerm $term, ?ServiceUnit $unit, string $startedOn, string $paidThrough): ServiceHolding|Refusal
    {
        $service = Service::query()->whereKey($term->service_id)->firstOrFail();
        if ($service->numbered !== ($unit !== null) || ($unit !== null && $unit->service_id !== $service->id)) {
            throw new \LogicException('A holding of a service with numbered units holds one of its units, and only then.');
        }

        return $this->database->transaction(function () use ($holder, $term, $unit, $startedOn, $paidThrough): ServiceHolding|Refusal {
            Service::query()->whereKey($term->service_id)->lockForUpdate()->firstOrFail();
            if ($unit !== null) {
                $stored = ServiceUnit::query()->whereKey($unit->id)->lockForUpdate()->firstOrFail();
                if ($stored->isRetired() || $this->reader->heldUnitKeys([$stored->id]) !== []) {
                    return new Refusal(RefusalCode::NoUnitFree, 'That unit is held already or deleted.', 'A unit is held by one holding at most.', ['unit' => 'Held or deleted.']);
                }
            }
            $holding = new ServiceHolding([
                'service_id' => $term->service_id,
                'service_term_id' => $term->id,
                'service_unit_id' => $unit?->id,
                'holder_person_id' => $holder->id,
                'payer_person_id' => $holder->id,
                'billed_by' => MembershipBiller::ImportSource,
                'counted_from' => MembershipFacts::addDays($paidThrough, 1),
                'started_on' => $startedOn,
                'assigned_without_charge' => false,
            ]);
            $holding->save();
            (new ServiceHoldingPeriod(['service_holding_id' => $holding->id, 'starts_on' => $startedOn, 'ends_on' => $paidThrough, 'invoice_line_id' => null]))->save();

            return $holding;
        });
    }

    /**
     * Switch a holding the store billed to this system's billing (MIG-28), in the step that stops the
     * charge there: from its next due day it is billed here. One billed here already is answered as it is.
     *
     * @param  ServiceHolding  $holding  The holding; it is given the stored values after the change.
     */
    public function switchToHere(ServiceHolding $holding): ServiceHolding
    {
        return $this->database->transaction(function () use ($holding): ServiceHolding {
            $stored = ServiceHolding::query()->whereKey($holding->id)->lockForUpdate()->firstOrFail();
            if ($stored->billed_by !== MembershipBiller::Here) {
                $stored->billed_by = MembershipBiller::Here;
                $stored->save();
            }
            $holding->setRawAttributes($stored->getAttributes(), true);

            return $holding;
        });
    }

    /**
     * The take, inside its transaction.
     *
     * @param  ServiceTake  $take  The take.
     *
     * @throws TakeRefused Where anything refuses, so every write of the take is undone.
     */
    private function taking(ServiceTake $take): ServiceTaken
    {
        $service = Service::query()->whereKey($take->term->service_id)->lockForUpdate()->firstOrFail();
        $term = ServiceTerm::query()->whereKey($take->term->id)->firstOrFail();
        $refusal = $this->takeRefusal($service, $term, $take->holder, $take->assigned);
        if ($refusal !== null) {
            throw new TakeRefused($refusal);
        }
        $entry = null;
        if ($service->numbered) {
            [$entry, $room] = $this->waitlists->forTake($service, $take->holder);
            if ($room <= 0) {
                throw new TakeRefused($this->waitlists->noUnitFor($entry));
            }
        }
        $unit = $service->numbered ? $this->freeUnit($service) : null;
        $payer = $this->payerOf($take->holder);
        $billingDay = $this->billingDayOf($take->holder);
        [$days, $amount] = $this->firstPart($billingDay, $term);
        $holding = new ServiceHolding([
            'service_id' => $service->id,
            'service_term_id' => $term->id,
            'service_unit_id' => $unit?->id,
            'holder_person_id' => $take->holder->id,
            'payer_person_id' => $payer->id,
            'billed_by' => MembershipBiller::Here,
            'counted_from' => $billingDay->countedFrom,
            'started_on' => $days->startsOn,
            'assigned_by_person_id' => $take->assigned ? $take->by?->id : null,
            'assigned_without_charge' => $take->withoutCharge,
            'assignment_reason' => $take->reason,
        ]);
        $holding->save();
        if ($entry !== null) {
            $this->waitlists->accepted($entry, $take->by, $holding->id);
        }
        if ($take->withoutCharge) {
            $this->addPeriod($holding, $days, null);

            return new ServiceTaken($holding, null);
        }
        $words = $this->words($service, $term, $unit);
        $line = $this->priced(new DueItem(InvoiceLineType::ServiceTerm, $holding->public_id, $words, $amount, $days, $service->tax_class_key), $days->startsOn, $payer);
        if ($line instanceof Refusal) {
            throw new TakeRefused($line);
        }
        if ($line->total()->amount <= 0) {
            $this->addPeriod($holding, $days, null);

            return new ServiceTaken($holding, null);
        }
        if ($take->by === null) {
            throw new TakeRefused(StandardRefusals::permissionMissing(Permission::MoneyInvoicePay));
        }
        $originKey = self::ORIGIN_KEY_PREFIX.$holding->public_id;
        $invoice = $this->ledger->raise(new NewInvoice($payer, LedgerInvoiceType::PlanChange, [$line], $days->startsOn, originKey: $originKey, chargeOrdered: true));
        if ($invoice instanceof Refusal) {
            throw new TakeRefused($invoice);
        }
        $orderedBy = $take->by->id === $payer->id ? null : $take->by;
        $charge = $this->charger->chargeSavedMethod(new ChargeOrder($payer, $this->ledgerReader->linesOf($invoice), PaymentsChargeOrigin::ServiceTaken, $words, $orderedBy === null, $originKey, $orderedBy));
        if ($charge instanceof Refusal) {
            throw new TakeRefused($charge);
        }

        return new ServiceTaken($holding, $charge);
    }

    /**
     * Why a take of a term is refused before anything is written, if it is.
     *
     * @param  Service  $service  The term's service.
     * @param  ServiceTerm  $term  The term.
     * @param  Person  $holder  Who would hold it.
     * @param  bool  $assigned  Whether an admin assigns it.
     */
    private function takeRefusal(Service $service, ServiceTerm $term, Person $holder, bool $assigned): ?Refusal
    {
        if (! $service->offered || ! $term->offered || (! $assigned && $service->taken_by === ServiceTakenBy::AdminsAssign)) {
            return new Refusal(RefusalCode::UnknownReference, 'That service is not offered on that term.', 'The term, or its service, is not offered now, or only admins give the service.', ['serviceTermId' => 'Not a term offered now.']);
        }
        if (! $assigned && $this->standings->personNow($holder)->standing !== Standing::Good) {
            return new Refusal(RefusalCode::NotInGoodStanding, 'An extra service is taken by a member in good standing.', 'The holder\'s standing is not good (SVC-1).');
        }

        return null;
    }

    /**
     * The first free unit of a service, its row locked; refused where none is.
     *
     * @param  Service  $service  The service, its row locked.
     *
     * @throws TakeRefused With `noUnitFree` where every unit is held or retired.
     */
    private function freeUnit(Service $service): ServiceUnit
    {
        foreach ($this->units->free($service) as $free) {
            $unit = ServiceUnit::query()->whereKey($free->id)->lockForUpdate()->firstOrFail();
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
        $membership = $this->standings->personNow($holder)->membership;
        if ($membership === null) {
            return $holder;
        }
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        $payerKey = $household instanceof Household ? $household->payer_person_id : $membership->payer_person_id;

        return Person::query()->whereKey($payerKey)->first() ?? $holder;
    }

    /**
     * The billing day a person's holding is counted from: their membership's account's, where one was
     * begun; today otherwise, which begins a day of the holding's own.
     *
     * @param  Person  $holder  The person.
     */
    private function billingDayOf(Person $holder): BillingDay
    {
        $membership = $this->standings->personNow($holder)->membership;

        return ($membership === null ? null : $this->billingDays->forMembership($membership)) ?? new BillingDay($this->days->today());
    }

    /**
     * The days of a take's first part of a term, from today to the day before the next billing day, and
     * their price, prorated by the day and rounded down (PAY-33, PAY-42).
     *
     * @param  BillingDay  $billingDay  The billing day it is counted from.
     * @param  ServiceTerm  $term  The term.
     * @return array{0: LineTerm, 1: Money}
     */
    private function firstPart(BillingDay $billingDay, ServiceTerm $term): array
    {
        $today = $this->days->today();
        $whole = new Term($billingDay, $term->term, $billingDay->onOrBefore($today));

        return [new LineTerm($today, $whole->lastDay), Proration::partTerm($whole, $today, $term->price())->amount];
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
     * holding's first span also sends its notice, by a job.
     *
     * @param  ServiceHolding  $holding  The holding.
     * @param  LineTerm  $days  The days paid for.
     * @param  ?int  $lineKey  The line that paid for them; null for none.
     */
    private function addPeriod(ServiceHolding $holding, LineTerm $days, ?int $lineKey): void
    {
        $first = ! ServiceHoldingPeriod::query()->where('service_holding_id', $holding->id)->exists();
        (new ServiceHoldingPeriod(['service_holding_id' => $holding->id, 'starts_on' => $days->startsOn, 'ends_on' => $days->endsOn, 'invoice_line_id' => $lineKey]))->save();
        $this->hooks->announce($first ? HookName::ServiceStarted : HookName::ServiceRenewed, [...$this->about($holding), 'paidThrough' => $days->endsOn]);
        if ($first) {
            $this->jobs->dispatch(new SendServiceHoldingNotice($holding->service_unit_id === null ? ServiceHoldingNotices::TAKEN : ServiceHoldingNotices::UNIT_ASSIGNED, $holding->public_id));
        }
    }

    /**
     * What a hook about a holding names.
     *
     * @param  ServiceHolding  $holding  The holding.
     * @return array<string, string|int|bool|null>
     */
    private function about(ServiceHolding $holding): array
    {
        return [
            'serviceHoldingId' => $holding->public_id,
            'serviceId' => (string) Service::query()->whereKey($holding->service_id)->value('public_id'),
            'personId' => (string) Person::query()->whereKey($holding->holder_person_id)->value('public_id'),
        ];
    }

    /**
     * What a holding's line says: the service, by the month or the year, and its unit.
     *
     * @param  Service  $service  The service.
     * @param  ServiceTerm  $term  The term.
     * @param  ?ServiceUnit  $unit  The unit; null for none.
     */
    private function words(Service $service, ServiceTerm $term, ?ServiceUnit $unit): string
    {
        $words = mb_substr($service->name, 0, 150).($term->term === PlanTerm::Monthly ? ', by the month' : ', by the year');

        return $unit === null ? $words : $words.', unit '.mb_substr($unit->number, 0, 30);
    }
}
