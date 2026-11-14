<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginWork;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\Payments\CarryOutCharge;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\Payments\BilledElsewhere;
use App\Support\Payments\ChargeOrder;
use App\Support\Payments\PaymentsQueue;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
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
 * twice. Every order takes the payer's lock for its transaction, and reads the payer's row under a shared
 * lock, as the ledger's writes do, so an order and a merge of its payer never overlap: one that meets a
 * merge waits for it and is refused (MEM-14).
 */
final readonly class Charger
{
    /**
     * @param  ConnectionInterface  $database  The ordering transaction.
     * @param  NamedLock  $locks  Each payer's lock.
     * @param  LedgerReader  $ledger  What each line owes, and the currency.
     * @param  BilledElsewhere  $billedElsewhere  Who bills what each line is for.
     * @param  PaymentMethods  $methods  The payer's saved method.
     * @param  Dispatcher  $jobs  Pushes the job that carries the charge out.
     * @param  PaymentsQueue  $queue  The queue it goes on.
     * @param  ClockInterface  $clock  When it is ordered.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private LedgerReader $ledger,
        private BilledElsewhere $billedElsewhere,
        private PaymentMethods $methods,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private ClockInterface $clock,
        private LoggerInterface $log,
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
     *                        that its source still bills; `nothingOwed` where the lines owe nothing;
     *                        `noSavedMethod` for a payer with no saved method; `pluginNotOffered` where the
     *                        method's plugin charges nothing now; `notFound` for a payer merged into another
     *                        person while the order was on its way, whose rows were moved. An order made
     *                        before answers its charge.
     *
     * @throws \LogicException Outside a transaction, or for a line that is not on an invoice the payer pays.
     */
    public function chargeSavedMethod(ChargeOrder $order): Charge|Refusal
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A charge is ordered inside the transaction of what it is for.');
        }
        $payer = $order->payer;
        if (! $this->locks->takeForTransaction(PaymentMethods::personLock($payer->id), 10.0)) {
            throw new \RuntimeException('Another order of this payer\'s charges took too long.');
        }
        $standing = Person::query()->whereKey($payer->id)->sharedLock()->first();
        if ($standing === null || $standing->merged_into_person_id !== null) {
            return new Refusal(RefusalCode::NotFound, 'That person is not on file.', 'The payer was merged into another person while the charge was on its way (MEM-14).');
        }
        if ($order->originKey !== null) {
            $before = Charge::query()->where('origin_key', $order->originKey)->first();
            if ($before !== null) {
                if ($before->person_id !== $payer->id) {
                    throw new \LogicException('An origin key names a charge of another payer.');
                }

                return $before;
            }
        }
        $currency = $this->ledger->currency();
        foreach ($order->lines as $line) {
            $invoiceCurrency = $this->currencyOf($line, $payer->id);
            if ($invoiceCurrency !== $currency) {
                return new Refusal(RefusalCode::CurrencyRefused, 'This invoice is not in the currency the organization charges in, so it is not charged here.', "An invoice in {$invoiceCurrency} is never charged while the organization charges in {$currency} (PAY-5).");
            }
            if ($this->isBilledElsewhere($line)) {
                return new Refusal(RefusalCode::InChargeElsewhere, 'This is billed by another system, so it is not charged here.', 'A line for something another system bills is never charged here (MIG-14).');
            }
        }
        $open = $this->openChargeOf($order->lines);
        if ($open !== null) {
            return $open;
        }
        $figures = $this->ledger->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $order->lines));
        $parts = [];
        foreach ($order->lines as $line) {
            $owed = $figures[$line->id]->owed();
            if ($owed > 0) {
                $parts[] = [$line, $owed];
            }
        }
        if ($parts === []) {
            return new Refusal(RefusalCode::NothingOwed, 'Nothing is owed on this, so there is nothing to pay.', 'Every line of the order owes nothing.');
        }
        $method = $this->methods->savedFor($payer);
        if ($method === null) {
            return new Refusal(RefusalCode::NoSavedMethod, 'There is no saved payment method to charge.', 'The payer has no saved method (PAY-3).');
        }
        $plugin = $this->methods->pluginOf($method);
        if ($plugin === null || $plugin->fits() !== true || ! PluginWork::Ongoing->allowedIn($plugin->state)) {
            return new Refusal(RefusalCode::PluginNotOffered, 'The saved payment method cannot be charged now.', 'The saved method\'s plugin is not installed, does not fit, or charges nothing in its state (INT-15).');
        }

        $charge = new Charge([
            'person_id' => $payer->id,
            'plugin_id' => $method->plugin_id,
            'payment_method_id' => $method->id,
            'origin' => $order->origin,
            'origin_key' => $order->originKey,
            'state' => PaymentsChargeState::Ordered,
            'amount' => array_sum(array_map(static fn (array $part): int => $part[1], $parts)),
            'currency' => $currency,
            'description' => $order->description,
            'payer_present' => $order->payerPresent,
            'ordered_by_person_id' => $order->orderedBy?->id,
            'ordered_at' => $this->clock->now(),
        ]);
        $charge->save();
        foreach ($parts as $position => [$line, $amount]) {
            (new ChargeLine(['charge_id' => $charge->id, 'invoice_line_id' => $line->id, 'position' => $position, 'amount' => $amount]))->save();
        }
        $this->jobs->dispatch((new CarryOutCharge($charge->public_id))->onQueue($this->queue->name));
        $this->log->info('Charge ordered', ['chargeId' => $charge->public_id, 'origin' => $order->origin->value, 'amount' => $charge->amount, 'lines' => count($parts)]);

        return $charge;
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
     * The charge not yet settled that pays one of the lines; null for none.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     */
    private function openChargeOf(array $lines): ?Charge
    {
        $keys = array_map(static fn (InvoiceLine $line): int => $line->id, $lines);

        return Charge::query()
            ->whereIn('state', [PaymentsChargeState::Ordered->value, PaymentsChargeState::Sending->value, PaymentsChargeState::Pending->value])
            ->whereIn('id', ChargeLine::query()->whereIn('invoice_line_id', $keys)->select('charge_id'))
            ->orderBy('id')->first();
    }

    /**
     * The currency of the invoice a line is on, every amount of which is in it (PAY-5), stopping at a line
     * that is not on an invoice the payer pays.
     *
     * @param  InvoiceLine  $line  The line.
     * @param  int  $payerKey  The payer's row key.
     *
     * @throws \LogicException When it is not.
     */
    private function currencyOf(InvoiceLine $line, int $payerKey): string
    {
        $invoice = Invoice::query()->whereKey($line->invoice_id)->first(['payer_person_id', 'currency']);
        if ($invoice === null || $invoice->payer_person_id !== $payerKey) {
            throw new \LogicException('A charge pays only lines of invoices its payer pays.');
        }

        return $invoice->currency;
    }
}
