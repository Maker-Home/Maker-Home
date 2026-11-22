<?php

declare(strict_types=1);

namespace App\Services\ReadIn;

use App\Contracts\Capabilities\PaymentOutsidePayment;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\NamedLock;
use App\Contracts\People\AddressOnFile;
use App\Enums\Memberships\Standing;
use App\Models\People\Person;
use App\Models\ReadIn\OutsideSale;
use App\Models\ReadIn\OutsideSaleRefund;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\Memberships\MembershipDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The sales taken at a payment company outside this system, read in (docs/design.md PAY-61 to PAY-63,
 * PAY-18, P7): each written once, through the audit path, and never changed, and what was given back of it
 * later written as its own refund rows, each once. Nothing here writes to the ledger: a sale pays no
 * invoice and counts for nobody's standing.
 *
 * A payment the ledger holds already is never written (PAY-62): one that carries the system's reference,
 * or whose company id the ledger holds for a payment of the same plugin, of any type: a charge taken here,
 * a payment of a subscription the company runs itself, or a payment the import brought. A sale read again
 * is the one already written, whatever it says the second time, but for what was given back of it, which
 * can only grow; where its amount, tax, donation, place or channel now differ, a warning says so.
 *
 * The person a sale belongs to is found once, when it is first written, from the customer's address the
 * company gives: the one person on file for it who holds a membership at the sale's moment (PAY-61, MEM-6).
 * The address is asked and dropped: no address, customer id or name of the company's is kept or logged.
 */
final readonly class OutsideSales
{
    /** How long a write waits for another write of the same sale, in seconds. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /** The most company ids asked about in one statement. */
    private const int BATCH = 1_000;

    /**
     * The start of the ledger's reference for a payment of a subscription a plugin's company runs itself,
     * as the database writes it from the plugin's public id ({@see LegacySubscriptionPayments::reference()}).
     */
    private const string SUBSCRIPTION_REFERENCE = "'subscription:' || plugins.public_id || ':'";

    /** The sums of what was given back, by their columns in a refund row. */
    private const array GIVEN_BACK = ['amount', 'tax', 'donation'];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each sale. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Keeps two writes of one sale apart.
     * @param  AddressOnFile  $addresses  The people an address is on file for.
     * @param  MembershipStandings  $standings  Who holds a membership at a moment.
     * @param  MembershipDays  $days  The organization's day of a moment.
     * @param  ClockInterface  $clock  The moment of a read, for a refund the company gives no time for.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private AddressOnFile $addresses,
        private MembershipStandings $standings,
        private MembershipDays $days,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Write a sale a plugin reported where it is not written already, and what was given back of it since
     * it was last read.
     *
     * @param  int  $pluginKey  The row key of the plugin that reported it.
     * @param  PaymentOutsidePayment  $payment  The payment, as the plugin reported it.
     * @return list<OutsideSale|OutsideSaleRefund> The rows written, the sale first where it was new; none
     *                                             where the payment is this system's own, or nothing of it
     *                                             is new.
     *
     * @throws \RuntimeException When another write of the same sale holds its lock past the wait.
     */
    public function record(int $pluginKey, PaymentOutsidePayment $payment): array
    {
        return $this->recordAll($pluginKey, [$payment]);
    }

    /**
     * Write each of a page of sales a plugin reported, as {@see record()} writes one. Which of them the
     * ledger holds already is asked once for the whole page.
     *
     * @param  int  $pluginKey  The row key of the plugin that reported them.
     * @param  list<PaymentOutsidePayment>  $payments  The payments, as the plugin reported them.
     * @return list<OutsideSale|OutsideSaleRefund> The rows written, in the page's order, each new sale before its refund.
     *
     * @throws \RuntimeException When another write of one of the sales holds its lock past the wait.
     */
    public function recordAll(int $pluginKey, array $payments): array
    {
        $onLedger = $this->onLedger($pluginKey, $payments);
        $written = [];
        foreach ($payments as $payment) {
            if ($payment->reference !== null || isset($onLedger[$payment->companyReference])) {
                $this->log->debug('A payment this system started at the payment company is on the ledger already, so it is not read in', ['companyReference' => $payment->companyReference]);

                continue;
            }
            array_push($written, ...$this->write($pluginKey, $payment));
        }

        return $written;
    }

    /**
     * Write one sale that is not on the ledger, or what was given back of it since it was last read.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  PaymentOutsidePayment  $payment  The payment.
     * @return list<OutsideSale|OutsideSaleRefund>
     *
     * @throws \RuntimeException When another write of the same sale holds its lock past the wait.
     */
    private function write(int $pluginKey, PaymentOutsidePayment $payment): array
    {
        return $this->connections->connection()->transaction(function () use ($pluginKey, $payment): array {
            if (! $this->locks->takeForTransaction('readIn.outsideSale.'.$pluginKey.'.'.hash('sha256', $payment->companyReference), self::LOCK_WAIT_SECONDS)) {
                throw new \RuntimeException('Another write of this sale is still at work.');
            }
            $sale = $this->find($pluginKey, $payment->companyReference);
            if ($sale !== null) {
                $this->sayChanged($sale, $payment);
                $refund = $this->givenBackSince($sale, $payment);

                return $refund === null ? [] : [$refund];
            }
            $at = CarbonImmutable::instance($payment->at)->utc();
            $sale = new OutsideSale([
                'plugin_id' => $pluginKey,
                'company_reference' => $payment->companyReference,
                'sold_at' => $at,
                'sold_on' => $this->days->dayOf($at),
                'currency' => $payment->amount->currency,
                'amount' => $payment->amount->amount,
                'tax' => $payment->tax?->amount,
                'donation' => $payment->donation?->amount,
                'place' => $payment->place,
                'channel' => $payment->channel,
                'person_id' => $this->memberOf($payment)?->id,
            ]);
            $sale->save();
            $refund = $this->givenBackSince($sale, $payment);

            return $refund === null ? [$sale] : [$sale, $refund];
        });
    }

    /**
     * A sale of a plugin, by the payment company's own id for it; null where none was read.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $companyReference  The company's id for the payment.
     */
    public function find(int $pluginKey, string $companyReference): ?OutsideSale
    {
        return OutsideSale::query()->where('plugin_id', $pluginKey)->where('company_reference', $companyReference)->first();
    }

    /**
     * What was given back of a sale, its rows in the order written.
     *
     * @param  OutsideSale  $sale  The sale.
     * @return list<OutsideSaleRefund>
     */
    public function refundsOf(OutsideSale $sale): array
    {
        /** @var list<OutsideSaleRefund> */
        return array_values(OutsideSaleRefund::query()->where('outside_sale_id', $sale->id)->orderBy('id')->get()->all());
    }

    /**
     * The company ids of a page of payments that the ledger holds already for a payment of the plugin
     * (PAY-62), by the one rule of {@see ledgerHolds()}. One statement for each batch of ids.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  list<PaymentOutsidePayment>  $payments  The payments.
     * @return array<string, true> The company ids the ledger holds, as keys.
     */
    private function onLedger(int $pluginKey, array $payments): array
    {
        $references = [];
        foreach ($payments as $payment) {
            if ($payment->reference === null) {
                $references[$payment->companyReference] = true;
            }
        }
        $held = [];
        foreach (array_chunk(array_map(strval(...), array_keys($references)), self::BATCH) as $batch) {
            $read = $this->connections->connection()->table('plugins')->newQuery()
                ->fromRaw('(SELECT ?::bigint AS plugin_id, asked.value AS company_reference FROM jsonb_array_elements_text(?::jsonb) AS asked) AS sold', [$pluginKey, json_encode($batch, JSON_THROW_ON_ERROR)])
                ->where(self::ledgerHolds('sold.plugin_id', 'sold.company_reference'))
                ->pluck('sold.company_reference');
            foreach ($read as $reference) {
                $held[(string) $reference] = true;
            }
        }

        return $held;
    }

    /**
     * The one rule of a sale of a payment company's register that the ledger holds (PAY-62), as a
     * condition on a query whose rows carry a plugin's row key and the company's id for a payment. The
     * ledger holds it where it holds, under that id, whatever type of payment: the id of a charge taken
     * here through the plugin; the id in the ledger's reference of a payment of a subscription the company
     * runs itself, held under the plugin ({@see LegacySubscriptionPayments::reference()}); or the id the
     * import brought for a payment, where the payment names the plugin or names none. An imported payment
     * that names no plugin is matched by the id alone: where two payment companies gave one id, a true
     * sale of the other is then left out, which is accepted as the safer side, since money counted twice is
     * worse than a sale not listed. The reading skips a payment it holds, and every reader that counts the
     * sales leaves out a sale it holds now, with its refunds, since the ledger can come to hold the payment
     * after the sale was read in. It adds no statement: it is a condition of the statement it is put on.
     *
     * @param  literal-string  $plugin  The column of the plugin's row key, qualified by its table.
     * @param  literal-string  $reference  The column of the company's id, qualified by its table.
     * @return \Closure(Builder<OutsideSale>|QueryBuilder): void
     */
    public static function ledgerHolds(string $plugin, string $reference): \Closure
    {
        return static function (Builder|QueryBuilder $query) use ($plugin, $reference): void {
            $query->whereExists(static fn (QueryBuilder $charges): QueryBuilder => $charges->selectRaw('1')->from('charges')
                ->whereColumn('charges.plugin_id', $plugin)->whereColumn('charges.company_reference', $reference))
                ->orWhereExists(static fn (QueryBuilder $imported): QueryBuilder => $imported->selectRaw('1')->from('imported_payment_details')
                    ->join('payments', 'payments.id', '=', 'imported_payment_details.payment_id')
                    ->whereColumn('imported_payment_details.company_reference', $reference)
                    ->where(static fn (QueryBuilder $named): QueryBuilder => $named->whereNull('payments.plugin')
                        ->orWhereIn('payments.plugin', static fn (QueryBuilder $plugins): QueryBuilder => $plugins->select('plugins.public_id')->from('plugins')->whereColumn('plugins.id', $plugin))))
                ->orWhereExists(static fn (QueryBuilder $subscribed): QueryBuilder => $subscribed->selectRaw('1')->from('payments')
                    ->join('plugins', 'plugins.public_id', '=', 'payments.plugin')
                    ->whereColumn('plugins.id', $plugin)
                    ->whereRaw('payments.reference = '.self::SUBSCRIPTION_REFERENCE.' || '.$reference));
        };
    }

    /**
     * Say where a sale read again differs from what was written of it: its amount, tax, donation, place or channel,
     * as where the company's order was edited or a tip added. The row stays as it was written; the warning
     * names the sale by its public id here and which values differ, never an amount.
     *
     * @param  OutsideSale  $sale  The sale, as written.
     * @param  PaymentOutsidePayment  $payment  The payment, as it now stands.
     */
    private function sayChanged(OutsideSale $sale, PaymentOutsidePayment $payment): void
    {
        $differ = array_keys(array_filter([
            'amount' => $payment->amount->amount !== $sale->amount,
            'tax' => $payment->tax?->amount !== $sale->tax,
            'donation' => $payment->donation?->amount !== $sale->donation,
            'place' => $payment->place !== $sale->place,
            'channel' => $payment->channel !== $sale->channel,
        ]));
        if ($differ !== []) {
            $this->log->warning('A sale read again differs from what was written of it, which is kept as it was', ['sale' => $sale->public_id, 'values' => $differ]);
        }
    }

    /**
     * Write what was given back of a sale beyond what its refunds hold so far, as one refund: for each of
     * the amount, the tax and the donation given back, what it grew by since what is written, and nothing
     * for one that did not grow. Where none grew, nothing is written. A sum that is now less than what is
     * written gives nothing to the row, and a warning names it, since what was written is never taken back;
     * the others are written as ever.
     *
     * To confirm, against each payment company's own page for what it reports as refunded: whether the
     * figure given back counts a refund still pending that may later fail. Where it does, a refund written
     * from it stays in the totals for good once the refund fails, and the remedy would be a row that takes
     * it back. The plugin's reading of the figure cites its company's page.
     *
     * @param  OutsideSale  $sale  The sale, as written.
     * @param  PaymentOutsidePayment  $payment  The payment, as it now stands.
     */
    private function givenBackSince(OutsideSale $sale, PaymentOutsidePayment $payment): ?OutsideSaleRefund
    {
        if ($payment->amount->currency !== $sale->currency) {
            $this->log->warning('A sale read again is in another currency than when it was first read, so nothing given back of it is written', ['sale' => $sale->public_id]);

            return null;
        }
        $refunds = $this->refundsOf($sale);
        $now = ['amount' => $payment->givenBack, 'tax' => $payment->givenBackTax, 'donation' => $payment->givenBackDonation];
        $grown = [];
        $less = [];
        foreach (self::GIVEN_BACK as $column) {
            $written = array_sum(array_map(static fn (OutsideSaleRefund $refund): int => (int) $refund->getAttribute($column), $refunds));
            $given = $now[$column] === null ? 0 : $now[$column]->amount;
            if ($given < $written) {
                $less[] = $column;
            }
            $grown[$column] = max(0, $given - $written);
        }
        if ($less !== []) {
            $this->log->warning('A sale read again gives back less than its refunds already hold, so that is not written', ['sale' => $sale->public_id, 'values' => $less]);
        }
        if (array_sum($grown) === 0) {
            return null;
        }
        $at = $payment->changedAt !== null && $payment->changedAt >= $sale->sold_at
            ? CarbonImmutable::instance($payment->changedAt)->utc()
            : CarbonImmutable::instance($this->clock->now())->utc();
        $refund = new OutsideSaleRefund([
            'outside_sale_id' => $sale->id,
            'amount' => $grown['amount'],
            'tax' => $grown['tax'] === 0 ? null : $grown['tax'],
            'donation' => $grown['donation'] === 0 ? null : $grown['donation'],
            'refunded_at' => $at,
            'refunded_on' => $this->days->dayOf($at),
        ]);
        $refund->save();

        return $refund;
    }

    /**
     * The member a payment belongs to (PAY-61): of the people its customer's address is on file for, the
     * one who holds a membership at the payment's moment, a standing other than ended; null where there is
     * no address, nobody holds one, or more than one does.
     *
     * @param  PaymentOutsidePayment  $payment  The payment.
     */
    private function memberOf(PaymentOutsidePayment $payment): ?Person
    {
        if ($payment->payerAddress === null || $payment->payerAddress === '') {
            return null;
        }
        $people = $this->addresses->recordsOf($payment->payerAddress);
        if ($people === []) {
            return null;
        }
        $standings = $this->standings->peopleStandingsAt($people, $payment->at);
        $members = array_values(array_filter($people, static function (Person $person) use ($standings): bool {
            $standing = $standings[$person->id] ?? null;

            return $standing !== null && $standing->membership !== null && $standing->standing !== null && $standing->standing !== Standing::Ended;
        }));

        return count($members) === 1 ? $this->heldForTheWrite($members[0]) : null;
    }

    /**
     * The person a sale is to name, their row locked against a merge until the sale is written, so a merge
     * under way is finished first; where it merged them away, the person it kept.
     *
     * @param  Person  $person  The person matched.
     */
    private function heldForTheWrite(Person $person): ?Person
    {
        $locked = Person::query()->whereKey($person->id)->sharedLock()->first();
        if ($locked === null || $locked->merged_into_person_id === null) {
            return $locked;
        }

        return Person::query()->whereKey($locked->merged_into_person_id)->sharedLock()->first();
    }
}
