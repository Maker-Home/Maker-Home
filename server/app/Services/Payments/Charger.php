<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginWork;
use App\Enums\Payments\PaymentPluginUse;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsDropReason;
use App\Jobs\Payments\CarryOutCharge;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Services\Billing\EndedTerms;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Payments\BilledElsewhere;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Payments\ChargeOrder;
use App\Support\Payments\EntryChargeOrder;
use App\Support\Payments\PaymentsQueue;
use App\Support\Payments\PurchaseChargeOrder;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The one place a payment plugin is told to charge (docs/design.md PAY-16, MIG-14; decisions 19 and 21
 * of the plan). Code that wants money taken orders the charge here, inside the transaction of whatever
 * else it changes: the order is a charge row with its lines and the job that carries it out
 * ({@see ChargeWorker}), on the queue of calls to a payment company, so the charge exists if and only if
 * that transaction commits, and no transaction waits on a payment company.
 *
 * An order charges each of its lines what it owes when it is made, in its invoice's currency, and
 * refuses a line of an invoice in another currency than the organization charges in now, a line for
 * something another system bills ({@see BilledElsewhere}) and a line of an invoice an import brought that
 * its source still bills, with no override; the worker asks the same again before it sends
 * ({@see isBilledElsewhere()}). The same order made twice is one charge: an order whose origin key was
 * ordered before answers that charge, and an order of a line that a charge not yet settled is already
 * paying answers that charge, so a double press, a retried job and two admins at once never charge a line
 * twice; but an order of a saved method made without the payer and not yet sent gives way to the payer's
 * own payment, and is dropped as replaced. Every order takes the payer's lock for its transaction, and reads the payer's row under a shared
 * lock, as the ledger's writes do, so an order and a merge of its payer never overlap: one that meets a
 * merge waits for it and is refused (MEM-14).
 *
 * An order is of one of two types: of the payer's saved method ({@see chargeSavedMethod()}), or with what
 * a payer's entry gave at a checkout ({@see chargeEntry()}), which names no saved method and takes the id
 * the checkout was begun under, so the worker completes that checkout at its plugin. Both keep the same
 * guards.
 */
final readonly class Charger
{
    /**
     * @param  ConnectionResolverInterface  $connections  The ordering transaction. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Each payer's lock.
     * @param  LedgerReader  $ledger  What each line owes, and the currency.
     * @param  BilledElsewhere  $billedElsewhere  Who bills what each line is for.
     * @param  EndedTerms  $endedTerms  Whether what each line's term is for has ended.
     * @param  PaymentMethods  $methods  The payer's saved method.
     * @param  Dispatcher  $jobs  Pushes the job that carries the charge out.
     * @param  PaymentsQueue  $queue  The queue it goes on.
     * @param  ChargeFollowUps  $followUps  Told of an order that gave way to its payer's own payment.
     * @param  ClockInterface  $clock  When it is ordered.
     * @param  LoggerInterface  $log  The log.
     * @param  KeyColumns  $keyColumns  Writes who did it, the integration key's column once it is there.
     * @param  PaymentPluginUses  $uses  Whether an admin may charge at the saved method's payment company.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private LedgerReader $ledger,
        private BilledElsewhere $billedElsewhere,
        private EndedTerms $endedTerms,
        private PaymentMethods $methods,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private ChargeFollowUps $followUps,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
        private PaymentPluginUses $uses,
    ) {}

    /**
     * Order a charge of the payer's saved method for lines of the ledger, carried out afterwards by the
     * worker. It is ordered in the caller's transaction, and the caller's code goes on: the charge is
     * pending until the worker records its outcome, which its origin's follow-up is told.
     *
     * @param  ChargeOrder  $order  The order.
     * @return Charge|Refusal A refusal with code `currencyRefused` for a line of an invoice in another
     *                        currency than the organization charges in now; `inChargeElsewhere` for a
     *                        line of something another system bills, or of an invoice an import brought
     *                        that its source still bills; `termEnded` where every line is of a term
     *                        whose membership or service has ended, as a line so ended is left out of the
     *                        charge and waits for its void, or where only such a line owes; `nothingOwed`
     *                        where the lines owe nothing;
     *                        `noSavedMethod` for a payer with no saved method; `pluginNotOffered` where the
     *                        method's plugin charges nothing now, or where an admin or an integration key
     *                        orders it for someone else at a plugin the payment settings do not allow them; `notFound` for a payer merged into another
     *                        person while the order was on its way, whose rows were moved. An order made
     *                        before answers its charge.
     *
     * @throws \LogicException Outside a transaction, or for a line that is not on an invoice the payer pays.
     */
    public function chargeSavedMethod(ChargeOrder $order): Charge|Refusal
    {
        $before = $this->guardPayer($order->payer, $order->originKey);
        if ($before !== null) {
            return $before;
        }
        $currency = $this->ledger->currency();
        $refused = $this->refusalOfLines($order->lines, $order->payer, $currency);
        if ($refused !== null) {
            return $refused;
        }
        // A line whose term has ended is left out and waits for its void; an order of nothing else is refused.
        $ended = $this->endedTerms->endedAmong($order->lines);
        $lines = array_values(array_filter($order->lines, static fn (InvoiceLine $line): bool => ! $ended[$line->id]));
        if ($lines === []) {
            return self::termEnded();
        }
        $open = $this->openChargeOf($lines, $order->payerPresent);
        if ($open !== null) {
            return $open;
        }
        $figures = $this->ledger->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $parts = [];
        foreach ($lines as $line) {
            $owed = $figures[$line->id]->owed();
            if ($owed > 0) {
                $parts[] = [$line, $owed];
            }
        }
        if ($parts === []) {
            return count($lines) < count($order->lines) ? self::termEnded() : new Refusal(RefusalCode::NothingOwed, 'Nothing is owed on this, so there is nothing to pay.', 'Every line of the order owes nothing.');
        }
        $method = $this->methods->savedFor($order->payer);
        if ($method === null) {
            return new Refusal(RefusalCode::NoSavedMethod, 'There is no saved payment method to charge.', 'The payer has no saved method (PAY-3).');
        }
        $plugin = $this->methods->pluginOf($method);
        if ($plugin === null || $plugin->fits() !== true || ! PluginWork::Ongoing->allowedIn($plugin->state)) {
            return new Refusal(RefusalCode::PluginNotOffered, 'The saved payment method cannot be charged now.', 'The saved method\'s plugin is not installed, does not fit, or charges nothing in its state (INT-15).');
        }
        // An admin, or an integration key, charges for someone else only at a company the payment settings
        // allow it at (PAY-4); the payer's own payment and the system's own renewal are not asked.
        $forSomeoneElse = $order->orderedBy !== null && ! $order->orderedBy->isSystem() && ! $order->orderedBy->isPerson($order->payer);
        if ($forSomeoneElse && ! $this->uses->allows($plugin, PaymentPluginUse::AdminCharges)) {
            return new Refusal(RefusalCode::PluginNotOffered, "You can't charge a saved payment method at {$plugin->name()} for someone else. Allow it in Payment settings first.", 'The payment settings give the saved method\'s plugin no yes for adminCharges, so nobody charges it for someone else (PAY-4).');
        }

        return $this->order(new Charge([
            'person_id' => $order->payer->id,
            'plugin_id' => $method->plugin_id,
            'payment_method_id' => $method->id,
            'origin' => $order->origin,
            'origin_key' => $order->originKey,
            'state' => PaymentsChargeState::Ordered,
            'amount' => array_sum(array_map(static fn (array $part): int => $part[1], $parts)),
            'currency' => $currency,
            'description' => $order->description,
            'payer_present' => $order->payerPresent,
            ...$this->keyColumns->columns($order->orderedBy ?? ActedBy::system(), 'charges', 'ordered'),
            'ordered_at' => $this->clock->now(),
        ]), $parts);
    }

    /**
     * Order a charge with what a payer's entry gave at a checkout, carried out afterwards by the worker
     * through the checkout's plugin (PAY-2, PAY-24): the charge takes the id the checkout was begun under,
     * and charges each line the part fixed when it was begun, so it is for the amount the plugin was begun
     * with. It keeps every guard of an order of a saved method: the payer's lock, a payer merged away, the
     * currency, a line billed elsewhere, and a charge not yet settled that already pays a line, which it
     * answers. The payer is always there, so an order never sent is dropped past its life.
     *
     * @param  EntryChargeOrder  $order  The order.
     * @return Charge|Refusal A refusal with code `currencyRefused`, `inChargeElsewhere`, `termEnded` or
     *                        `notFound` as for an order of a saved method; `nothingOwed` where a line owes less than its
     *                        part now; `pluginNotOffered` where the checkout's plugin takes no new
     *                        payment now. An order made before answers its charge; one of a line another
     *                        open charge pays answers that charge.
     *
     * @throws \LogicException Outside a transaction, or for a line that is not on an invoice the payer pays.
     */
    public function chargeEntry(EntryChargeOrder $order): Charge|Refusal
    {
        $before = $this->guardPayer($order->payer, $order->originKey);
        if ($before !== null) {
            return $before;
        }
        $lines = array_map(static fn (array $part): InvoiceLine => $part[0], $order->parts);
        $currency = $this->ledger->currency();
        $refused = $this->refusalOfLines($lines, $order->payer, $currency);
        if ($refused !== null) {
            return $refused;
        }
        if ($this->endedTerms->firstEnded($lines) !== null) {
            return self::termEnded();
        }
        $open = $this->openChargeOf($lines, true);
        if ($open !== null) {
            return $open;
        }
        $figures = $this->ledger->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        foreach ($order->parts as [$line, $amount]) {
            if (! isset($figures[$line->id]) || $figures[$line->id]->owed() < $amount) {
                return new Refusal(RefusalCode::NothingOwed, 'What is owed has changed since this payment was begun. Start it again.', 'A line owes less now than the part of it the checkout was begun for.');
            }
        }
        $plugin = $order->plugin;
        if ($plugin->recordId === null || $plugin->fits() !== true || ! PluginWork::New->allowedIn($plugin->state)) {
            return new Refusal(RefusalCode::PluginNotOffered, 'This way to pay cannot be used now.', 'The checkout\'s plugin is not installed, does not fit, or takes no new payment in its state (INT-15).');
        }
        $charge = new Charge([
            'person_id' => $order->payer->id,
            'plugin_id' => $plugin->recordId,
            'payment_method_id' => null,
            'origin' => $order->origin,
            'origin_key' => $order->originKey,
            'state' => PaymentsChargeState::Ordered,
            'amount' => array_sum(array_map(static fn (array $part): int => $part[1], $order->parts)),
            'currency' => $currency,
            'description' => $order->description,
            'payer_present' => true,
            ...$this->keyColumns->columns($order->orderedBy ?? ActedBy::system(), 'charges', 'ordered'),
            'ordered_at' => $this->clock->now(),
        ]);
        $charge->public_id = $order->reference;

        return $this->order($charge, $order->parts);
    }

    /**
     * Order a charge for a purchase before its invoice exists, with what a payer's entry gave at its
     * checkout (PAY-2, PAY-16): the charge takes the id the checkout was begun under and names no line, and
     * where the buyer is not on record yet it names no payer, so the worker places the purchase when it
     * succeeds. It takes the buyer's lock where one is on record, and refuses another currency and a plugin
     * that takes no new payment now. An order made before under the same origin key answers its charge.
     *
     * @param  PurchaseChargeOrder  $order  The order.
     * @return Charge|Refusal A refusal with code `currencyRefused`; `pluginNotOffered`; `notFound` for a buyer
     *                        merged into another person while the order was on its way.
     *
     * @throws \LogicException Outside a transaction, or for an origin key of another payer's charge.
     */
    public function chargePurchase(PurchaseChargeOrder $order): Charge|Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A charge is ordered inside the transaction of what it is for.');
        }
        $before = $order->payer !== null ? $this->guardPayer($order->payer, $order->originKey) : Charge::query()->where('origin_key', $order->originKey)->first();
        if ($before !== null) {
            return $before;
        }
        $currency = $this->ledger->currency();
        if ($order->amount->currency !== $currency) {
            return new Refusal(RefusalCode::CurrencyRefused, 'This is not in the currency the organization charges in, so it is not charged here.', "A purchase in {$order->amount->currency} is never charged while the organization charges in {$currency} (PAY-5).");
        }
        $plugin = $order->plugin;
        if ($plugin->recordId === null || $plugin->fits() !== true || ! PluginWork::New->allowedIn($plugin->state)) {
            return new Refusal(RefusalCode::PluginNotOffered, 'This way to pay cannot be used now.', 'The checkout\'s plugin is not installed, does not fit, or takes no new payment in its state (INT-15).');
        }
        $charge = new Charge([
            'person_id' => $order->payer?->id,
            'plugin_id' => $plugin->recordId,
            'payment_method_id' => null,
            'origin' => $order->origin,
            'origin_key' => $order->originKey,
            'state' => PaymentsChargeState::Ordered,
            'amount' => $order->amount->amount,
            'currency' => $currency,
            'description' => $order->description,
            'payer_present' => true,
            'ordered_by_person_id' => $order->orderedBy?->id,
            'ordered_at' => $this->clock->now(),
        ]);
        $charge->public_id = $order->reference;

        return $this->order($charge, []);
    }

    /**
     * Whether a line is never charged here: what it is for is billed by another system now, or its invoice
     * was brought by an import whose source still bills it (MIG-14, MIG-23). The order asks it, and the
     * worker asks it again before it sends; there is no override.
     *
     * @param  InvoiceLine  $line  The line.
     */
    public function isBilledElsewhere(InvoiceLine $line): bool
    {
        $invoice = Invoice::query()->whereKey($line->invoice_id)->first();

        return $this->billedElsewhere->bills($line) || ($invoice !== null && $this->ledger->billedAtSource($invoice));
    }

    /**
     * Take the payer's lock for the transaction and read the payer's row under a shared lock, and answer
     * an order made before under the same origin key.
     *
     * @param  Person  $payer  The payer.
     * @param  ?string  $originKey  The order's origin key; null for none.
     * @return Charge|Refusal|null The charge ordered before; a refusal with code `notFound` for a payer
     *                             merged away; null to go on.
     *
     * @throws \LogicException Outside a transaction, or for an origin key of another payer's charge.
     */
    private function guardPayer(Person $payer, ?string $originKey): Charge|Refusal|null
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A charge is ordered inside the transaction of what it is for.');
        }
        if (! $this->locks->takeForTransaction(PaymentMethods::personLock($payer->id), 10.0)) {
            throw new \RuntimeException('Another order of this payer\'s charges took too long.');
        }
        $standing = Person::query()->whereKey($payer->id)->sharedLock()->first();
        if ($standing === null || $standing->merged_into_person_id !== null) {
            return new Refusal(RefusalCode::NotFound, 'That person was not found.', 'The payer was merged into another person while the charge was on its way (MEM-14).');
        }
        if ($originKey === null) {
            return null;
        }
        $before = Charge::query()->where('origin_key', $originKey)->first();
        if ($before !== null && $before->person_id !== $payer->id) {
            throw new \LogicException('An origin key names a charge of another payer.');
        }

        return $before;
    }

    /**
     * The refusal of lines that are never charged here: of an invoice in another currency than the
     * organization charges in now, or billed elsewhere; none for lines that may be charged. A line of a
     * term whose thing has ended ({@see EndedTerms}) is each order's own to answer.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @param  Person  $payer  The payer.
     * @param  string  $currency  The organization's currency now.
     *
     * @throws \LogicException For a line that is not on an invoice the payer pays.
     */
    private function refusalOfLines(array $lines, Person $payer, string $currency): ?Refusal
    {
        foreach ($lines as $line) {
            $invoiceCurrency = $this->currencyOf($line, $payer->id);
            if ($invoiceCurrency !== $currency) {
                return new Refusal(RefusalCode::CurrencyRefused, 'This invoice is not in the currency the organization charges in, so it is not charged here.', "An invoice in {$invoiceCurrency} is never charged while the organization charges in {$currency} (PAY-5).");
            }
            if ($this->isBilledElsewhere($line)) {
                return new Refusal(RefusalCode::InChargeElsewhere, 'This is billed by another system, so it is not charged here.', 'A line for something another system bills is never charged here (MIG-14).');
            }
        }

        return null;
    }

    /**
     * The refusal of a line whose term is for something that has ended: a membership lapsed or ended, a
     * service expired or ended, so the term is not paid (PAY-29). A payment recorded by hand answers it too.
     */
    public static function termEnded(): Refusal
    {
        return new Refusal(RefusalCode::TermEnded, 'What this was for has ended, so it is not paid now. To come back, start a new term.', 'A line of a term whose membership lapsed or ended, or whose service expired or ended, is never paid (PAY-29).');
    }

    /**
     * Save a charge with its lines and push the job that carries it out.
     *
     * @param  Charge  $charge  The charge, not yet saved.
     * @param  list<array{0: InvoiceLine, 1: int}>  $parts  Each line it pays with the part of it.
     */
    private function order(Charge $charge, array $parts): Charge
    {
        $charge->save();
        foreach ($parts as $position => [$line, $amount]) {
            (new ChargeLine(['charge_id' => $charge->id, 'invoice_line_id' => $line->id, 'position' => $position, 'amount' => $amount]))->save();
        }
        $this->jobs->dispatch((new CarryOutCharge($charge->public_id))->onQueue($this->queue->name));
        $this->log->info('Charge ordered', ['chargeId' => $charge->public_id, 'origin' => $charge->origin->value, 'amount' => $charge->amount, 'lines' => count($parts)]);

        return $charge;
    }

    /**
     * The charge not yet settled that pays one of the lines; null for none. Where the payer is there, an
     * order of a saved method made without them and not yet sent gives way to their own payment: it is
     * dropped as replaced, under its row's lock, and its follow-up told, so a renewal waiting on its
     * payment company never blocks the payer for days.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @param  bool  $payerPresent  Whether the payer is there, paying themselves.
     */
    private function openChargeOf(array $lines, bool $payerPresent): ?Charge
    {
        $keys = array_map(static fn (InvoiceLine $line): int => $line->id, $lines);
        do {
            $open = Charge::query()
                ->whereIn('state', [PaymentsChargeState::Ordered->value, PaymentsChargeState::Sending->value, PaymentsChargeState::Pending->value])
                ->whereIn('id', ChargeLine::query()->whereIn('invoice_line_id', $keys)->select('charge_id'))
                ->orderBy('id')->lockForUpdate()->first();
            $givesWay = $open !== null && $payerPresent && ! $open->payer_present && $open->payment_method_id !== null && $open->state === PaymentsChargeState::Ordered;
            if ($givesWay) {
                $open->fill(['state' => PaymentsChargeState::Dropped, 'detail' => PaymentsDropReason::Replaced->value, 'settled_at' => $this->clock->now(), 'follow_up_told_at' => $this->clock->now()]);
                $open->save();
                $this->followUps->tell($open);
                $this->log->info('Charge dropped unsent', ['chargeId' => $open->public_id, 'reason' => PaymentsDropReason::Replaced->value]);
            }
        } while ($givesWay);

        return $open;
    }

    /**
     * The currency of the invoice a line is on, every amount of which is in it (PAY-5), stopping at a line
     * that is not on an invoice the payer pays now: a household's present payer pays its invoice (D218).
     *
     * @param  InvoiceLine  $line  The line.
     * @param  int  $payerKey  The payer's row key.
     *
     * @throws \LogicException When it is not.
     */
    private function currencyOf(InvoiceLine $line, int $payerKey): string
    {
        $invoice = Invoice::query()->whereKey($line->invoice_id)->first(['id', 'payer_person_id', 'currency']);
        if ($invoice === null || $invoice->presentPayerKey() !== $payerKey) {
            throw new \LogicException('A charge pays only lines of invoices its payer pays.');
        }

        return $invoice->currency;
    }
}
