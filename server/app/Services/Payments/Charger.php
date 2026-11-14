<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderWork;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\Payments\CarryOutCharge;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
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
 * The one place a payment provider is told to charge (docs/design.md PAY-16, MIG-14; decisions 19 and 21
 * of the plan). Code that wants money taken orders the charge here, inside the transaction of whatever
 * else it changes: the order is a charge row with its lines and the job that carries it out
 * ({@see ChargeWorker}), on the queue of calls to a payment company, so the charge exists if and only if
 * that transaction commits, and no transaction waits on a payment company.
 *
 * An order charges each of its lines what it owes when it is made, and refuses a line for something
 * another system bills ({@see BilledElsewhere}), with no override. The same order made twice is one
 * charge: an order whose origin key was ordered before answers that charge, and an order of a line that a
 * charge not yet settled is already paying answers that charge, so a double press, a retried job and two
 * admins at once never charge a line twice. Every order takes the payer's lock for its transaction.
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
     * @return Charge|Refusal A refusal with code `inChargeElsewhere` for a line of something another
     *                        system bills; `nothingOwed` where the lines owe nothing; `noSavedMethod` for a
     *                        payer with no saved method; `providerNotOffered` where the method's provider
     *                        charges nothing now. An order made before answers its charge.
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
        if ($order->originKey !== null) {
            $before = Charge::query()->where('origin_key', $order->originKey)->first();
            if ($before !== null) {
                if ($before->person_id !== $payer->id) {
                    throw new \LogicException('An origin key names a charge of another payer.');
                }

                return $before;
            }
        }
        foreach ($order->lines as $line) {
            $this->refuseStranger($line, $payer->id);
            if ($this->billedElsewhere->bills($line)) {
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
        $provider = $this->methods->providerOf($method);
        if ($provider === null || $provider->fits() !== true || ! ProviderWork::Ongoing->allowedIn($provider->state)) {
            return new Refusal(RefusalCode::ProviderNotOffered, 'The saved payment method cannot be charged now.', 'The saved method\'s provider is not installed, does not fit, or charges nothing in its state (INT-15).');
        }

        $charge = new Charge([
            'person_id' => $payer->id,
            'provider_id' => $method->provider_id,
            'payment_method_id' => $method->id,
            'origin' => $order->origin,
            'origin_key' => $order->originKey,
            'state' => PaymentsChargeState::Ordered,
            'amount' => array_sum(array_map(static fn (array $part): int => $part[1], $parts)),
            'currency' => $this->ledger->currency(),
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
     * Stop at a line that is not on an invoice the payer pays.
     *
     * @param  InvoiceLine  $line  The line.
     * @param  int  $payerKey  The payer's row key.
     *
     * @throws \LogicException When it is not.
     */
    private function refuseStranger(InvoiceLine $line, int $payerKey): void
    {
        if ((int) Invoice::query()->whereKey($line->invoice_id)->value('payer_person_id') !== $payerKey) {
            throw new \LogicException('A charge pays only lines of invoices its payer pays.');
        }
    }
}
