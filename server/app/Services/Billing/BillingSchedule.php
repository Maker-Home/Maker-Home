<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Billing\BilledThing;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\NamedLock;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Billing\BillingRunOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Integrations\PluginRecords;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentMethods;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Billing\BillingRun;
use App\Support\Billing\RenewalNotRaised;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Payments\ChargeOrder;
use App\Support\Refusal;
use App\Support\Stubs\DueItemSources;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * The one decider of what is due and when (docs/design.md PAY-6, PAY-7, PAY-13, PAY-33, PAY-41, MIG-27;
 * decision 30 of the plan). Each part that bills something answers through its source what falls due
 * ({@see DueItemSources}); for a payer and a day the schedule asks every source, prices what they answer,
 * raises one invoice and orders one charge. A job asks it and decides nothing.
 *
 * The invoice and the charge both carry an origin key made from the payer and the day, so two runs at
 * once, a job tried again and an admin charging the account now all raise one invoice and order one
 * charge; what was raised for the day is answered again. A day the job missed is billed once by the next
 * run, since a source answers a term due on that day, or before it and not yet invoiced, and a term
 * invoiced is due no more.
 *
 * In one transaction, under its own lock of the payer, taken first, and then the payer's lock of their
 * charges and of their ledger, in the order a charge's worker takes them, so that a line paid in full
 * from credit, whose handler takes the billing account's lock, never holds that lock before a payer's
 * lock this run still takes: it prices what fell due, raises the
 * invoice, spends the payer's credit on it before any payment company is asked (PAY-41), and orders a
 * charge of the payer's saved method for what is still owed, with nobody waiting, so it is never dropped
 * unsent. A membership that renews by invoice is invoiced and not charged, and the ledger's
 * `invoice.raised` tells the payer (PAY-13, MIG-27). A payer with no saved method that can be charged now
 * is invoiced, and each thing on the invoice gets a case of its own (PAY-8). Where the price or the charge
 * is refused, nothing is written but the run's row, which says why.
 */
final readonly class BillingSchedule
{
    /** The start of each payer's lock while their account is billed; the rest is the payer's row key. */
    public const string LOCK = 'billing.run.';

    /** How long a run waits for another run of the same payer, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The run's transaction. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The payer's lock while their account is billed.
     * @param  DueItemSources  $sources  The parts that bill something.
     * @param  PriceQuotes  $quotes  Prices what fell due.
     * @param  Ledger  $ledger  Raises the invoice and spends credit.
     * @param  LedgerReader  $reader  The invoice's lines and what each owes.
     * @param  Charger  $charger  Orders the charge.
     * @param  PaymentMethods  $methods  The payer's saved method.
     * @param  RenewalsByInvoice  $byInvoice  Which memberships renew by invoice.
     * @param  MembershipRepository  $memberships  The memberships invoiced.
     * @param  RenewalCases  $cases  The cases of a payer with nothing to charge.
     * @param  BillingRunRows  $rows  What each run did.
     * @param  LoggerInterface  $log  The log.
     * @param  PluginRecords  $pluginRecords  Holds the saved method's plugin on while the run is made.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private DueItemSources $sources,
        private PriceQuotes $quotes,
        private Ledger $ledger,
        private LedgerReader $reader,
        private Charger $charger,
        private PaymentMethods $methods,
        private RenewalsByInvoice $byInvoice,
        private MembershipRepository $memberships,
        private RenewalCases $cases,
        private BillingRunRows $rows,
        private LoggerInterface $log,
        private PluginRecords $pluginRecords,
    ) {}

    /**
     * The origin key of the invoice and the charge for a payer and a day.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $onDay  The day, `Y-m-d`.
     */
    public static function originKey(Person $payer, string $onDay): string
    {
        return 'renewal:'.$payer->public_id.':'.$onDay;
    }

    /**
     * The payers any source names with something due on a day, or before it and not yet invoiced, each once.
     *
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the things asked about.
     * @return list<string> The payers' public ids.
     */
    public function payersDue(string $onDay, MembershipBiller $biller): array
    {
        $payers = [];
        foreach ($this->sources->all() as $source) {
            foreach ($source->listPayersDue($onDay, $biller) as $payer) {
                $payers[$payer] = true;
            }
        }

        return array_map(strval(...), array_keys($payers));
    }

    /**
     * What every source answers as due for a payer on a day, in the order the sources were registered.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  MembershipBiller  $biller  Who bills the things asked about.
     * @return list<DueItem>
     */
    public function itemsDue(string $payerPersonId, string $onDay, MembershipBiller $biller): array
    {
        return $this->listItemsDueByPayer([$payerPersonId => [$onDay]], $biller)[$payerPersonId][$onDay] ?? [];
    }

    /**
     * What every source answers as due for each of some payers on each day asked of them, in the order the
     * sources were registered, each source asked once for them all.
     *
     * @param  array<string, list<string>>  $daysByPayer  The days asked of each payer, `Y-m-d`, by the payer's public id.
     * @param  MembershipBiller  $biller  Who bills the things asked about.
     * @return array<string, array<string, list<DueItem>>> By the payer's public id, then the day; a payer or a day with nothing due is left out.
     */
    public function listItemsDueByPayer(array $daysByPayer, MembershipBiller $biller): array
    {
        $items = [];
        foreach ($this->sources->all() as $source) {
            foreach ($source->listItemsDueByPayer($daysByPayer, $biller) as $payerPersonId => $days) {
                foreach ($days as $onDay => $due) {
                    $items[$payerPersonId][$onDay] = [...$items[$payerPersonId][$onDay] ?? [], ...$due];
                }
            }
        }

        return $items;
    }

    /**
     * Everything billed to a payer, as every source answers it.
     *
     * @param  string  $payerPersonId  The payer's public id.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @return list<BilledThing>
     */
    public function billedThings(string $payerPersonId, string $onDay): array
    {
        return $this->billedThingsOf([$payerPersonId], $onDay)[$payerPersonId] ?? [];
    }

    /**
     * Everything billed to each of some payers, as every source answers it, in the order the sources were
     * registered, each source asked once for them all.
     *
     * @param  list<string>  $payerPersonIds  The payers' public ids.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @return array<string, list<BilledThing>> By the payer's public id; a payer with nothing billed is left out.
     */
    public function billedThingsOf(array $payerPersonIds, string $onDay): array
    {
        $things = [];
        foreach ($this->sources->all() as $source) {
            foreach ($source->listBilledThingsByPayer($payerPersonIds, $onDay) as $payerPersonId => $theirs) {
                $things[$payerPersonId] = [...$things[$payerPersonId] ?? [], ...$theirs];
            }
        }

        return $things;
    }

    /**
     * Bill what fell due for a payer on a day: one invoice and one charge, or what was raised for that
     * payer and day before. It runs in a transaction of its own, a savepoint inside an operation's, so a
     * refused price or charge rolls back whatever the run wrote and leaves only its row.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  ?ActedBy  $orderedBy  The admin or the integration key who charges the account now; null for the schedule's own run.
     * @return BillingRun|Refusal A refusal with code `nothingOwed` where nothing is due; `notFound` for a
     *                            payer merged into another; `unavailable` while another run of the payer
     *                            holds them past the wait; `priceUnavailable`, `codeRefused` or
     *                            `currencyRefused` where the price is refused; and what the charger
     *                            refuses an order with: `currencyRefused`, `inChargeElsewhere` or
     *                            `pluginNotOffered`.
     */
    public function run(Person $payer, string $onDay, ?ActedBy $orderedBy = null): BillingRun|Refusal
    {
        try {
            return $this->connections->connection()->transaction(fn (): BillingRun|Refusal => $this->billing($payer, $onDay, $orderedBy));
        } catch (RenewalNotRaised $notRaised) {
            $this->rows->write($onDay, $payer, BillingRunOutcome::NotInvoiced, null, null, $notRaised->refusal->message);
            $this->log->warning('What fell due was not invoiced', ['payerPersonId' => $payer->public_id, 'onDay' => $onDay, 'code' => $notRaised->refusal->code->value]);

            return $notRaised->refusal;
        }
    }

    /**
     * The run, inside its transaction.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  ?ActedBy  $orderedBy  The admin or the integration key who charges the account now; null for the schedule.
     *
     * @throws RenewalNotRaised When the price or the charge is refused, so the transaction rolls back.
     */
    private function billing(Person $payer, string $onDay, ?ActedBy $orderedBy): BillingRun|Refusal
    {
        if (! $this->locks->acquireForTransaction(self::LOCK.$payer->id, self::LOCK_WAIT_SECONDS)
            || ! $this->locks->acquireForTransaction(PaymentMethods::personLock($payer->id), self::LOCK_WAIT_SECONDS)
            || ! $this->locks->acquireForTransaction(Ledger::payerLock($payer->id), self::LOCK_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, 'This account is being billed already. Try again shortly.', 'Another run or charge of the payer\'s account held it past the wait.');
        }
        // The saved method is read under the payment-methods lock, and its plugin's row then, before any row,
        // so the plugin is not switched off before the charge commits (INT-15).
        $method = $this->methods->savedFor($payer);
        $pluginOn = $method !== null && $this->pluginRecords->isOnForTransaction($method->plugin_id);
        $standing = Person::query()->whereKey($payer->id)->sharedLock()->first();
        if ($standing === null || $standing->merged_into_person_id !== null) {
            return StandardRefusals::notFound();
        }
        $key = self::originKey($payer, $onDay);
        $before = Invoice::query()->where('origin_key', $key)->first();
        if ($before !== null) {
            $charge = Charge::query()->where('origin_key', $key)->first();

            return new BillingRun($charge !== null ? BillingRunOutcome::Charged : ($this->rows->of($onDay, $payer) ?? BillingRunOutcome::Invoiced), $before, $charge, 'Billed already for this day.');
        }
        $items = $this->itemsDue($payer->public_id, $onDay, MembershipBiller::Here);
        if ($items === []) {
            return new Refusal(RefusalCode::NothingOwed, 'Nothing is due on this account now.', 'No source answers anything due for the payer on the day.');
        }
        $priced = $this->quotes->quote(new PriceRequest($items, $onDay, $payer->public_id));
        if ($priced instanceof Refusal) {
            throw new RenewalNotRaised($priced);
        }
        $byInvoice = $this->byInvoiceOf($items);
        $plugin = $method === null ? null : $this->methods->pluginOf($method);
        $chargeable = $pluginOn && $plugin !== null && $plugin->fits() === true && $plugin->state === PluginState::InUse;
        $invoice = $this->ledger->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, $priced, $onDay, originKey: $key, chargeOrdered: $chargeable && $byInvoice === []));
        if ($invoice instanceof Refusal) {
            throw new RenewalNotRaised($invoice);
        }
        $spent = $this->ledger->spendCredit($invoice);
        if ($spent instanceof Refusal) {
            throw new RenewalNotRaised($spent);
        }
        $owing = $this->owing($invoice, $byInvoice);
        if ($owing === []) {
            [$outcome, $words] = $byInvoice !== [] && $this->reader->view($invoice)->owed() > 0
                ? [BillingRunOutcome::Invoiced, 'Invoiced and told to the payer, who pays by invoice.']
                : [BillingRunOutcome::PaidInFull, 'Invoiced and paid in full, with nothing to charge.'];

            return $this->ran($onDay, $payer, $outcome, $invoice, null, $words);
        }
        if (! $chargeable) {
            $this->cases->noSavedMethod($payer, $owing);

            return $this->ran($onDay, $payer, BillingRunOutcome::NoSavedMethod, $invoice, null, 'Invoiced; the payer has no saved payment method that can be charged now.');
        }
        $charge = $this->charger->chargeSavedPaymentMethod(new ChargeOrder($payer, $owing, PaymentsChargeOrigin::Renewal, 'Renewal due '.$onDay, false, $key, $orderedBy));
        if ($charge instanceof Refusal) {
            throw new RenewalNotRaised($charge);
        }

        return $this->ran($onDay, $payer, BillingRunOutcome::Charged, $invoice, $charge, $byInvoice === [] ? 'Invoiced and charged to the saved payment method.' : 'Invoiced; what renews by invoice is told to the payer and the rest is charged to the saved payment method.');
    }

    /**
     * Write the run's row and answer it.
     *
     * @param  string  $onDay  The day.
     * @param  Person  $payer  The payer.
     * @param  BillingRunOutcome  $outcome  What it came to.
     * @param  Invoice  $invoice  The invoice.
     * @param  ?Charge  $charge  The charge; null for none.
     * @param  string  $words  Why.
     */
    private function ran(string $onDay, Person $payer, BillingRunOutcome $outcome, Invoice $invoice, ?Charge $charge, string $words): BillingRun
    {
        $this->rows->write($onDay, $payer, $outcome, $invoice->public_id, $charge?->public_id, $words);
        $this->log->info('Account billed', ['payerPersonId' => $payer->public_id, 'onDay' => $onDay, 'outcome' => $outcome->value, 'invoiceId' => $invoice->public_id, 'chargeId' => $charge?->public_id]);

        return new BillingRun($outcome, $invoice, $charge, $words);
    }

    /**
     * The lines of the invoice still owed on that are charged: not of a membership that renews by invoice.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  list<string>  $byInvoice  The public ids of the memberships that renew by invoice.
     * @return list<InvoiceLine>
     */
    private function owing(Invoice $invoice, array $byInvoice): array
    {
        $lines = array_values(array_filter($this->reader->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0
            && ! ($line->type === InvoiceLineType::MembershipTerm && in_array($line->for_record, $byInvoice, true))));
        $figures = $this->reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));

        return array_values(array_filter($lines, static fn (InvoiceLine $line): bool => $figures[$line->id]->owed() > 0));
    }

    /**
     * The public ids of the memberships due that renew by invoice.
     *
     * @param  list<DueItem>  $items  What fell due.
     * @return list<string>
     */
    private function byInvoiceOf(array $items): array
    {
        $memberships = [];
        foreach ($items as $item) {
            if ($item->type === InvoiceLineType::MembershipTerm) {
                $membership = $this->memberships->find($item->forId);
                if ($membership instanceof Membership) {
                    $memberships[] = $membership;
                }
            }
        }

        return $this->byInvoice->byInvoiceOf($memberships);
    }
}
