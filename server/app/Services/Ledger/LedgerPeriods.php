<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerMovementSource;
use App\Enums\ReadIn\ExternalSaleChannel;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\ReadIn\ExternalSale;
use App\Models\ReadIn\ExternalSaleRefund;
use App\Services\Memberships\MembershipDays;
use App\Services\ReadIn\ExternalSales;
use App\Services\ReadIn\ExternalSalesTable;
use App\Support\Billing\Term;
use App\Support\Ledger\FiguresQuery;
use App\Support\Ledger\LedgerMovement;
use App\Support\Ledger\OwedLine;
use App\Support\Ledger\RefundShares;
use App\Support\Memberships\Money;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The ledger read over a period, for the money reports (docs/design.md REP-1, REP-2, PAY-69, D310): what
 * moved into and out of each account on each day, and what was owed of each line at a day's end. It is the
 * one place these are worked out, so every money report counts the same thing the same way. Nothing is
 * stored (P6) and nothing is written (P7): each answer is read from the ledger's rows when asked.
 *
 * Money counts on the day it moves (D310). A payment counts on the day it was received: what it paid of
 * a line under the line's type and taxes, what it paid of no line as Credit. A refund counts on the day it
 * was given back: what it gave back of a line's price and of each tax as the refund's own rows split it,
 * and what it took back of credit, or what neither could take, as Credit. Credit paid out to its payer
 * is a refund of the credit (PAY-41): it counts as refunded of Credit, for its order's amount, on the day
 * the payout was confirmed. Everything else moves money
 * between accounts on the day its row was made: credit spent on a line, from Credit to the line; a line
 * that gives back spent on another line, from the one to the other; what such a line left as credit, and
 * what a void gave back as credit, from the line to Credit. Credit given by hand, or brought by an import
 * with no payment behind it, is no money received, and counts nothing until it moves.
 *
 * What moved of a line is split between its price and each of its taxes as a refund is
 * ({@see RefundShares::share()}): each tax takes its share of all that has moved of the line so far, less
 * what it took of what moved before, so a line paid in parts gives each tax to the minor unit, as it was
 * charged.
 *
 * A sale read in from a payment company outside this system, at its own register or on one of its own
 * invoices (PAY-61, PAY-63, PAY-64, PAY-18, PAY-69), is counted beside the ledger's rows and never as
 * one of them, once, on the day it was taken: its price, the amount less its tax and its donation, under
 * no type; its tax, under no name and no rate, since the company reports a sum and neither; and its
 * donation as a donation. What was given back of it counts the same three parts on the day it went back.
 * Each names the member the sale belongs to, or nobody, and the sale's channel. Nothing of them pays a
 * line, moves credit or is owed, so what is owed is the ledger's alone.
 */
final readonly class LedgerPeriods
{
    /** The most lines read at once for what is owed. */
    private const int CHUNK = 500;

    /** The account Credit's words. */
    public const string CREDIT_WORDS = 'Credit';

    /**
     * @param  ConnectionResolverInterface  $connections  The database the rows are in. Its default connection is asked at each call.
     * @param  MembershipDays  $days  The organization's days.
     * @param  LedgerReader  $reader  What each line came to at a moment.
     * @param  ExternalSalesTable  $externalSalesTable  Whether the tables of the sales read in are there yet.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MembershipDays $days,
        private LedgerReader $reader,
        private ExternalSalesTable $externalSalesTable,
    ) {}

    /**
     * Every amount moved into or out of an account on the days of a period, both counted, in the order of
     * their days, and within a day in the order they were written, the ledger's before the sales read in.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`, not before the first.
     * @return list<LedgerMovement>
     */
    public function movements(string $from, string $to): array
    {
        [$after, $until] = $this->bounds($from, $to);
        $payments = Payment::query()->whereBetween('received_on', [$from, $to])->orderBy('id')->get()->keyBy('id');
        $paid = PaymentAllocation::query()->whereIn('payment_id', $payments->keys()->all())->orderBy('id')->get();
        $spent = PaymentAllocation::query()->whereNotNull('credit_id')->where('created_at', '>', $after)->where('created_at', '<=', $until)->orderBy('id')->get();
        $lineSpent = PaymentAllocation::query()->whereNotNull('from_line_id')->where('created_at', '>', $after)->where('created_at', '<=', $until)->orderBy('id')->get();
        $credits = Credit::query()->where(static fn (Builder $query): Builder => $query->whereNotNull('given_back_of_line_id')->orWhereNotNull('from_line_id'))
            ->where('created_at', '>', $after)->where('created_at', '<=', $until)->orderBy('id')->get();
        $refunds = $this->refunds($from, $to);
        $outside = $this->outsideMovements($from, $to);

        $lineKeys = [
            ...$paid->pluck('invoice_line_id')->all(), ...$spent->pluck('invoice_line_id')->all(),
            ...$lineSpent->pluck('invoice_line_id')->all(), ...$lineSpent->pluck('from_line_id')->all(),
            ...$credits->pluck('given_back_of_line_id')->all(), ...$credits->pluck('from_line_id')->all(),
        ];
        $lineKeys = array_values(array_unique(array_filter(array_map(static fn (mixed $key): int => (int) $key, $lineKeys))));
        $lines = InvoiceLine::query()->whereIn('id', $lineKeys)->get()->keyBy('id');
        $taxes = $this->taxesOf($lineKeys);
        $invoices = Invoice::query()->whereIn('id', $lines->pluck('invoice_id')->all())->get()->keyBy('id');
        $splits = $this->splits($lineKeys, $lines->all(), $taxes, $invoices->all());
        $spentCredits = Credit::query()->whereIn('id', $spent->pluck('credit_id')->all())->get()->keyBy('id');

        $movements = [];
        $line = function (int $lineKey, int $sign, string $split, string $day, LedgerMovementSource $source, int $payerKey, ?int $paymentKey, ?int $creditKey) use ($lines, $taxes, $invoices, $splits, &$movements): void {
            $row = $lines->get($lineKey);
            $invoice = $row instanceof InvoiceLine ? $invoices->get($row->invoice_id) : null;
            if (! $row instanceof InvoiceLine || ! $invoice instanceof Invoice) {
                return;
            }
            [$price, $byTax] = $splits[$split] ?? [0, []];
            $taxed = ($taxes[$lineKey] ?? []) !== [];
            if ($price !== 0) {
                $movements[] = new LedgerMovement($day, $invoice->currency, $row->type, null, null, $sign * $price, 0, $source, $payerKey, $paymentKey, null, $creditKey, $invoice->id, $row->id, $row->tax_class_key, $taxed, $row->words);
            }
            foreach ($taxes[$lineKey] ?? [] as $tax) {
                $amount = $byTax[$tax->id] ?? 0;
                if ($amount !== 0) {
                    $movements[] = new LedgerMovement($day, $invoice->currency, null, $tax->name, $tax->rate_millionths, $sign * $amount, 0, $source, $payerKey, $paymentKey, null, $creditKey, $invoice->id, $row->id, null, $taxed, $row->words);
                }
            }
        };
        $credit = static function (string $day, string $currency, int $received, int $givenBack, LedgerMovementSource $source, int $payerKey, ?int $paymentKey, ?int $refundKey, ?int $creditKey, string $words) use (&$movements): void {
            if ($received !== 0 || $givenBack !== 0) {
                $movements[] = new LedgerMovement($day, $currency, null, null, null, $received, $givenBack, $source, $payerKey, $paymentKey, $refundKey, $creditKey, null, null, null, false, $words);
            }
        };

        $byPayment = $paid->groupBy('payment_id');
        foreach ($payments as $payment) {
            $allocations = $byPayment->get($payment->id, collect());
            foreach ($allocations as $allocation) {
                $line($allocation->invoice_line_id, 1, "in:{$allocation->id}", $payment->received_on, LedgerMovementSource::Payment, $payment->payer_person_id, $payment->id, null);
            }
            $credit($payment->received_on, $payment->currency, $payment->amount - array_sum(array_map(static fn (PaymentAllocation $allocation): int => $allocation->amount, $allocations->all())), 0, LedgerMovementSource::Payment, $payment->payer_person_id, $payment->id, null, null, 'Overpayment');
        }
        foreach ($spent as $allocation) {
            $from = $spentCredits->get((int) $allocation->credit_id);
            if (! $from instanceof Credit) {
                continue;
            }
            $day = $this->days->dayOf($allocation->created_at);
            $credit($day, $from->currency, -$allocation->amount, 0, LedgerMovementSource::CreditSpent, $from->payer_person_id, $from->from_payment_id, null, $from->id, $from->reason);
            $line($allocation->invoice_line_id, 1, "in:{$allocation->id}", $day, LedgerMovementSource::CreditSpent, $from->payer_person_id, $from->from_payment_id, $from->id);
        }
        // What an invoice's own line that gives back paid of it is named to the person the invoice belongs to (MEM-2).
        $whose = FiguresQuery::whose($this->connections->connection(), array_values(array_unique(array_map(static fn (PaymentAllocation $allocation): int => (int) $lines->get($allocation->invoice_line_id)?->invoice_id, $lineSpent->all()))));
        foreach ($lineSpent as $allocation) {
            $invoice = $invoices->get($lines->get($allocation->invoice_line_id)?->invoice_id);
            if (! $invoice instanceof Invoice) {
                continue;
            }
            $day = $this->days->dayOf($allocation->created_at);
            $payerKey = $whose[$invoice->id] ?? $invoice->payer_person_id;
            $line((int) $allocation->from_line_id, -1, "out:a{$allocation->id}", $day, LedgerMovementSource::LineSpent, $payerKey, null, null);
            $line($allocation->invoice_line_id, 1, "in:{$allocation->id}", $day, LedgerMovementSource::LineSpent, $payerKey, null, null);
        }
        foreach ($credits as $row) {
            $day = $this->days->dayOf($row->created_at);
            if ($row->given_back_of_line_id !== null) {
                $line($row->given_back_of_line_id, -1, "back:{$row->id}", $day, LedgerMovementSource::VoidGivenBack, $row->payer_person_id, $row->from_payment_id, $row->id);
                $credit($day, $row->currency, $row->amount, 0, LedgerMovementSource::VoidGivenBack, $row->payer_person_id, $row->from_payment_id, null, $row->id, $row->reason);
            } elseif ($row->from_line_id !== null) {
                $line($row->from_line_id, -1, "out:c{$row->id}", $day, LedgerMovementSource::LineLeftCredit, $row->payer_person_id, null, $row->id);
                $credit($day, $row->currency, $row->amount, 0, LedgerMovementSource::LineLeftCredit, $row->payer_person_id, null, null, $row->id, $row->reason);
            }
        }
        $movements = [...$movements, ...$this->refundMovements($refunds), ...$this->payoutMovements($after, $until), ...$outside];
        usort($movements, static fn (LedgerMovement $one, LedgerMovement $other): int => $one->day <=> $other->day);

        return $movements;
    }

    /**
     * The refunds given back on the days of a period, both counted, each with its day, in the order of
     * their days and then of their rows: a refund counts on the day it went back (D310), as an admin
     * recorded it by hand, or as the payment company said for one ordered here, and otherwise on the day
     * it was recorded.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`, not before the first.
     * @return list<array{refund: Refund, day: string}>
     */
    public function refunds(string $from, string $to): array
    {
        [$after, $until] = $this->bounds($from, $to);
        $rows = Refund::query()->from('refunds')
            ->leftJoin('refund_orders', 'refund_orders.public_id', '=', 'refunds.reference')
            ->whereNested(self::givenBackWithin($from, $to, $after, $until))
            ->orderBy('refunds.id')
            ->select('refunds.*')
            ->selectRaw(self::refundDay('null').' as given_back_day')
            ->get();
        $answer = [];
        foreach ($rows as $refund) {
            $given = $refund->getAttribute('given_back_day');
            $answer[] = ['refund' => $refund, 'day' => is_string($given) ? $given : $this->days->dayOf($refund->created_at)];
        }
        usort($answer, static fn (array $one, array $other): int => [$one['day'], $one['refund']->id] <=> [$other['day'], $other['refund']->id]);

        return $answer;
    }

    /**
     * The sales read in from a payment company outside this system that were taken on the days of a period,
     * and what was given back of any sale on those days, each with the sale it is of (PAY-61, D310): a sale on
     * the day it was taken, a refund on the day it went back, each in the order of its day and then of its
     * row. A sale the ledger holds now is left out, with what was given back of it, since its money is
     * counted there ({@see ExternalSales::ledgerHolds()}). Nothing while the tables are not there yet, since
     * nothing was read in before.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`, not before the first.
     * @return array{sales: list<ExternalSale>, refunds: list<array{refund: ExternalSaleRefund, sale: ExternalSale}>}
     */
    public function externalSales(string $from, string $to): array
    {
        if (! $this->externalSalesTable->isThere()) {
            return ['sales' => [], 'refunds' => []];
        }
        /** @var list<ExternalSale> $sales */
        $sales = array_values(ExternalSale::query()->whereBetween('sold_on', [$from, $to])->whereNot(ExternalSales::ledgerHolds('external_sales.plugin_id', 'external_sales.provider_reference'))->orderBy('sold_on')->orderBy('id')->get()->all());
        /** @var list<ExternalSaleRefund> $given */
        $given = array_values(ExternalSaleRefund::query()->whereBetween('refunded_on', [$from, $to])->orderBy('refunded_on')->orderBy('id')->get()->all());
        $ofRefunds = ExternalSale::query()->whereIn('id', array_values(array_unique(array_map(static fn (ExternalSaleRefund $refund): int => $refund->external_sale_id, $given))))->whereNot(ExternalSales::ledgerHolds('external_sales.plugin_id', 'external_sales.provider_reference'))->get()->keyBy('id');
        $refunds = [];
        foreach ($given as $refund) {
            $sale = $ofRefunds->get($refund->external_sale_id);
            if ($sale instanceof ExternalSale) {
                $refunds[] = ['refund' => $refund, 'sale' => $sale];
            }
        }

        return ['sales' => $sales, 'refunds' => $refunds];
    }

    /**
     * The one rule of the day a refund went back, as an expression on `refunds` joined to `refund_orders` by
     * its reference (D310): the day an admin recorded by hand, or else the day the payment company said for
     * one ordered here, `Y-m-d`, or else what the caller gives for the moment it was recorded. Both
     * {@see refunds()} and {@see totalsByMonth()} read a refund's day from it, so the two never part.
     *
     * @param  literal-string  $recorded  An expression of the refund's recorded moment: `null` where the day of
     *                                    `refunds.created_at` is worked out after the read, or one that begins
     *                                    with its month, `Y-m`, where only the month is read.
     * @return literal-string
     */
    private static function refundDay(string $recorded): string
    {
        return "case when refunds.given_back_on is not null then to_char(refunds.given_back_on, 'YYYY-MM-DD')"
            .' when refund_orders.given_back_on is not null then refund_orders.given_back_on'
            ." else {$recorded} end";
    }

    /**
     * The one rule of the day a refund went back, as a condition on `refunds` joined to `refund_orders` by
     * its reference, that the day falls in a period (D310): the day an admin recorded by hand, or else the
     * day the payment company said for one ordered here, or else the day it was recorded.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`.
     * @param  string  $after  The moment the period starts after, as the database compares it.
     * @param  string  $until  The last moment of the period, as the database compares it.
     * @return \Closure(QueryBuilder): QueryBuilder
     */
    private static function givenBackWithin(string $from, string $to, string $after, string $until): \Closure
    {
        return static fn (QueryBuilder $query): QueryBuilder => $query
            ->whereBetween('refunds.given_back_on', [$from, $to])
            ->orWhere(static fn (QueryBuilder $inner): QueryBuilder => $inner->whereNull('refunds.given_back_on')->whereBetween('refund_orders.given_back_on', [$from, $to]))
            ->orWhere(static fn (QueryBuilder $inner): QueryBuilder => $inner->whereNull('refunds.given_back_on')->whereNull('refund_orders.given_back_on')
                ->where('refunds.created_at', '>', $after)->where('refunds.created_at', '<=', $until));
    }

    /**
     * What money came in and went out on the days of a period, by month and currency, summed in the
     * database in three statements, whatever the period holds: what payments were received on their days;
     * what refunds gave back on their days, each whole, by the one rule of {@see refunds()}, of lines, of
     * credit and what neither could take, in the payment's currency, which is its lines' too; and what
     * payouts of credit paid out on the days they were confirmed (PAY-41). It reads no row into PHP. Over
     * any month's days it counts exactly what {@see movements()} nets over the same days of the ledger's
     * own rows: what was received, less what was refunded and paid out, since every other movement is from
     * one account to another. The sales read in from a register are no payment of the ledger, and are not
     * in it.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`, not before the first.
     * @return array<string, array<string, array{received: int, refunded: int, paidOut: int}>> By month,
     *                                                                                         `Y-m`, then by
     *                                                                                         currency; one
     *                                                                                         where nothing
     *                                                                                         moved is left
     *                                                                                         out.
     */
    public function totalsByMonth(string $from, string $to): array
    {
        [$after, $until] = $this->bounds($from, $to);
        // The month a moment falls in, by the organization's days: each month of the period ends at the
        // first moment of the next, set on that day as the ledger's days are.
        $ends = [];
        $months = [];
        $month = substr($from, 0, 7).'-01';
        while (substr($month, 0, 7) <= substr($to, 0, 7)) {
            $next = (new \DateTimeImmutable($month, new \DateTimeZone('UTC')))->modify('first day of next month')->format('Y-m-d');
            $ends[] = '"'.$this->days->startOf($next)->format('Y-m-d H:i:s.uP').'"';
            $months[] = '"'.substr($month, 0, 7).'"';
            $month = $next;
        }
        $monthBounds = ['{'.implode(',', $ends).'}', '{'.implode(',', $months).'}'];
        $sums = ['received' => [], 'refunded' => [], 'paidOut' => []];
        $add = static function (iterable $rows, string $field) use (&$sums): void {
            foreach ($rows as $row) {
                /** @var object{month: string, currency: string, amount: int|string|null} $row */
                $sums[$field][(string) $row->month][(string) $row->currency] = (int) $row->amount;
            }
        };

        $add($this->connections->connection()->table('payments')->whereBetween('received_on', [$from, $to])
            ->selectRaw("to_char(received_on, 'YYYY-MM') as month, currency, sum(amount) as amount")
            ->groupByRaw('1, 2')->get(), 'received');

        $lines = $this->connections->connection()->table('refund_lines')->selectRaw('refund_id, sum(amount) as amount')->groupBy('refund_id');
        $credits = $this->connections->connection()->table('refund_credits')->selectRaw('refund_id, sum(amount) as amount')->groupBy('refund_id');
        $add($this->connections->connection()->table('refunds')
            ->join('payments', 'payments.id', '=', 'refunds.payment_id')
            ->leftJoin('refund_orders', 'refund_orders.public_id', '=', 'refunds.reference')
            ->leftJoinSub($lines, 'refunded_lines', 'refunded_lines.refund_id', '=', 'refunds.id')
            ->leftJoinSub($credits, 'refunded_credits', 'refunded_credits.refund_id', '=', 'refunds.id')
            ->whereNested(self::givenBackWithin($from, $to, $after, $until))
            ->selectRaw('left('.self::refundDay('(select bounds.month from unnest(?::timestamptz[], ?::text[]) as bounds(ends, month) where refunds.created_at < bounds.ends order by bounds.ends limit 1)').', 7) as month,'
                .' payments.currency as currency,'
                .' sum(refunds.unapplied_amount + coalesce(refunded_lines.amount, 0) + coalesce(refunded_credits.amount, 0)) as amount', $monthBounds)
            ->groupByRaw('1, 2')->get(), 'refunded');

        $add($this->connections->connection()->table('credit_payouts')
            ->join('credit_payout_orders', 'credit_payout_orders.id', '=', 'credit_payouts.credit_payout_order_id')
            ->where('credit_payouts.created_at', '>', $after)->where('credit_payouts.created_at', '<=', $until)
            ->selectRaw('(select bounds.month from unnest(?::timestamptz[], ?::text[]) as bounds(ends, month) where credit_payouts.created_at < bounds.ends order by bounds.ends limit 1) as month,'
                .' credit_payout_orders.currency as currency, sum(credit_payout_orders.amount) as amount', $monthBounds)
            ->groupByRaw('1, 2')->get(), 'paidOut');

        $totals = [];
        foreach ($sums as $byMonth) {
            foreach ($byMonth as $month => $byCurrency) {
                foreach (array_keys($byCurrency) as $currency) {
                    $totals[(string) $month][(string) $currency] = [
                        'received' => $sums['received'][$month][$currency] ?? 0,
                        'refunded' => $sums['refunded'][$month][$currency] ?? 0,
                        'paidOut' => $sums['paidOut'][$month][$currency] ?? 0,
                    ];
                }
            }
        }
        ksort($totals, SORT_STRING);

        return $totals;
    }

    /**
     * What was owed of each line at the end of a day, of the lines that owed something then (PAY-5,
     * REP-2): read from the rows on file by that day's end, or now for today, with whose its invoice is
     * now ({@see FiguresQuery::whose()}) and its due day. The lines are read a batch at a time, so the cost of a batch does not grow with
     * the ledger.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return list<OwedLine>
     */
    public function owedAt(string $day): array
    {
        $at = $this->days->momentOf($day);
        $owed = [];
        InvoiceLine::query()->where('amount', '>', 0)->where('created_at', '<=', $at->format('Y-m-d H:i:s.uP'))->orderBy('id')->select(['id', 'invoice_id'])
            ->chunkById(self::CHUNK, function (iterable $chunk) use ($at, &$owed): void {
                $invoiceOf = [];
                foreach ($chunk as $line) {
                    $invoiceOf[$line->id] = $line->invoice_id;
                }
                $figures = $this->reader->figures(array_keys($invoiceOf), $at);
                $owing = array_filter($figures, static fn (mixed $figure): bool => $figure->owed() > 0);
                if ($owing === []) {
                    return;
                }
                $invoices = [];
                $keys = array_values(array_unique(array_intersect_key($invoiceOf, $owing)));
                foreach ($this->connections->connection()->table('invoices')->whereIn('id', $keys)->select(['invoices.id', 'invoices.payer_person_id', 'invoices.currency', 'invoices.due_on'])->get() as $invoice) {
                    $invoices[(int) $invoice->id] = $invoice;
                }
                // Whose each is now (MEM-2): one paid since by its payer then stays theirs, so the day's debt is
                // named to them and not to a household's later payer.
                $whose = FiguresQuery::whose($this->connections->connection(), $keys);
                foreach ($owing as $lineKey => $figure) {
                    $invoice = $invoices[$invoiceOf[$lineKey]] ?? null;
                    if ($invoice !== null) {
                        $owed[] = new OwedLine($whose[(int) $invoice->id] ?? (int) $invoice->payer_person_id, (int) $invoice->id, (string) $invoice->currency, (string) $invoice->due_on, $figure->owed());
                    }
                }
            });

        return $owed;
    }

    /**
     * The moments a period's days lie between: after the last moment of the day before its first, and up
     * to the last moment of its last day, or now for today.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`.
     * @return array{0: string, 1: string} Each as a database compares it.
     */
    private function bounds(string $from, string $to): array
    {
        return [
            $this->days->momentOf(Term::addDays($from, -1))->format('Y-m-d H:i:s.uP'),
            $this->days->momentOf($to)->format('Y-m-d H:i:s.uP'),
        ];
    }

    /**
     * What refunds gave back, as movements: what each gave back of a line's price under the line's type
     * and of each tax under the tax, as the refund's rows split it, and what it took back of credit and
     * what nothing could take as Credit.
     *
     * @param  list<array{refund: Refund, day: string}>  $refunds  The refunds with their days.
     * @return list<LedgerMovement>
     */
    private function refundMovements(array $refunds): array
    {
        if ($refunds === []) {
            return [];
        }
        $keys = array_map(static fn (array $one): int => $one['refund']->id, $refunds);
        $refundLines = RefundLine::query()->whereIn('refund_id', $keys)->orderBy('id')->get()->groupBy('refund_id');
        $fromCredit = RefundCredit::query()->whereIn('refund_id', $keys)->selectRaw('refund_id, sum(amount) as amount')->groupBy('refund_id')->pluck('amount', 'refund_id')->all();
        $payments = Payment::query()->whereIn('id', array_map(static fn (array $one): int => $one['refund']->payment_id, $refunds))->get()->keyBy('id');
        $lineKeys = array_values(array_unique(array_map(static fn (mixed $key): int => (int) $key, RefundLine::query()->whereIn('refund_id', $keys)->pluck('invoice_line_id')->all())));
        $lines = InvoiceLine::query()->whereIn('id', $lineKeys)->get()->keyBy('id');
        $taxes = InvoiceLineTax::query()->whereIn('invoice_line_id', $lineKeys)->get()->keyBy('id');
        $taxed = array_flip(array_map(static fn (mixed $key): int => (int) $key, $taxes->pluck('invoice_line_id')->all()));
        $invoices = Invoice::query()->whereIn('id', $lines->pluck('invoice_id')->all())->get()->keyBy('id');
        $movements = [];
        foreach ($refunds as ['refund' => $refund, 'day' => $day]) {
            $payment = $payments->get($refund->payment_id);
            if (! $payment instanceof Payment) {
                continue;
            }
            foreach ($refundLines->get($refund->id, collect()) as $part) {
                $line = $lines->get($part->invoice_line_id);
                $invoice = $line instanceof InvoiceLine ? $invoices->get($line->invoice_id) : null;
                if (! $line instanceof InvoiceLine || ! $invoice instanceof Invoice) {
                    continue;
                }
                $tax = $part->invoice_line_tax_id === null ? null : $taxes->get($part->invoice_line_tax_id);
                $movements[] = $tax instanceof InvoiceLineTax
                    ? new LedgerMovement($day, $invoice->currency, null, $tax->name, $tax->rate_millionths, 0, $part->amount, LedgerMovementSource::Refund, $payment->payer_person_id, $payment->id, $refund->id, null, $invoice->id, $line->id, null, true, $line->words)
                    : new LedgerMovement($day, $invoice->currency, $line->type, null, null, 0, $part->amount, LedgerMovementSource::Refund, $payment->payer_person_id, $payment->id, $refund->id, null, $invoice->id, $line->id, $line->tax_class_key, isset($taxed[$line->id]), $line->words);
            }
            $ofCredit = (int) ($fromCredit[$refund->id] ?? 0) + $refund->unapplied_amount;
            if ($ofCredit > 0) {
                $movements[] = new LedgerMovement($day, $payment->currency, null, null, null, 0, $ofCredit, LedgerMovementSource::Refund, $payment->payer_person_id, $payment->id, $refund->id, null, null, null, null, false, 'Credit refunded');
            }
        }

        return $movements;
    }

    /**
     * What payouts of credit confirmed between two moments paid out, as movements (PAY-41): each a refund
     * of Credit, for its order's amount, on the day it was confirmed.
     *
     * @param  string  $after  The moment after which a payout counts, as a database compares it.
     * @param  string  $until  The last moment at which a payout counts, as a database compares it.
     * @return list<LedgerMovement>
     */
    private function payoutMovements(string $after, string $until): array
    {
        $payouts = CreditPayout::query()->where('created_at', '>', $after)->where('created_at', '<=', $until)->orderBy('id')->get();
        $orders = CreditPayoutOrder::query()->whereIn('id', $payouts->pluck('credit_payout_order_id')->all())->get()->keyBy('id');
        $movements = [];
        foreach ($payouts as $payout) {
            $order = $orders->get($payout->credit_payout_order_id);
            if ($order instanceof CreditPayoutOrder) {
                $movements[] = new LedgerMovement($this->days->dayOf($payout->created_at), $order->currency, null, null, null, 0, $order->amount, LedgerMovementSource::CreditPayout, $order->payer_person_id, null, null, null, null, null, null, false, 'Credit paid out', $payout->id);
            }
        }

        return $movements;
    }

    /**
     * What the sales read in took and gave back on the days of a period, as movements ({@see self::externalSales()}):
     * for each sale on the day it was taken, its price, the amount less its tax and its donation, under no
     * type, its tax where it has one, and its donation where it has one, as a donation; for each refund on
     * the day it went back, the same three parts as given back. A part of nothing is left out. Each carries
     * the sale's channel. Its words are the company's name for the place it was taken, or else what it is.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`.
     * @return list<LedgerMovement>
     */
    private function outsideMovements(string $from, string $to): array
    {
        ['sales' => $sales, 'refunds' => $refunds] = $this->externalSales($from, $to);
        $movements = [];
        $parts = static function (string $day, ExternalSale $sale, int $amount, ?int $tax, ?int $donation, bool $received, ?int $refundKey) use (&$movements): void {
            $source = $refundKey === null ? LedgerMovementSource::ExternalSale : LedgerMovementSource::ExternalSaleRefund;
            $words = $sale->location ?? self::outsideWords($sale->channel, $refundKey === null);
            $price = $amount - ($tax ?? 0) - ($donation ?? 0);
            $taxed = ($sale->tax ?? 0) > 0;
            foreach ([[null, $price, false], [null, (int) $tax, true], [InvoiceLineType::Donation, (int) $donation, false]] as [$type, $part, $isTax]) {
                if ($part !== 0) {
                    $movements[] = new LedgerMovement($day, $sale->currency, $type, null, null, $received ? $part : 0, $received ? 0 : $part, $source, $sale->person_id, null, null, null, null, null, null, $taxed, $words,
                        externalSaleKey: $sale->id, externalSaleRefundKey: $refundKey, externalTax: $isTax, externalChannel: $sale->channel);
                }
            }
        };
        foreach ($sales as $sale) {
            $parts($sale->sold_on, $sale, $sale->amount, $sale->tax, $sale->donation, true, null);
        }
        foreach ($refunds as ['refund' => $refund, 'sale' => $sale]) {
            $parts($refund->refunded_on, $sale, $refund->amount, $refund->tax, $refund->donation, false, $refund->id);
        }

        return $movements;
    }

    /**
     * What a sale read in, or what was given back of one, is, for a person, where the company named no place.
     *
     * @param  ExternalSaleChannel  $channel  Where the sale was taken.
     * @param  bool  $sale  Whether it is the sale; false for what was given back of it.
     */
    public static function outsideWords(ExternalSaleChannel $channel, bool $sale): string
    {
        return match ($channel) {
            ExternalSaleChannel::Register => $sale ? 'Sale at a register' : 'Refund at a register',
            ExternalSaleChannel::Invoice => $sale ? 'Invoice paid elsewhere' : 'Refund of an invoice paid elsewhere',
        };
    }

    /**
     * The taxes of some lines, by the line's row key, each in its order.
     *
     * @param  list<int>  $lineKeys  The lines' row keys.
     * @return array<int, list<InvoiceLineTax>>
     */
    private function taxesOf(array $lineKeys): array
    {
        $taxes = [];
        foreach (InvoiceLineTax::query()->whereIn('invoice_line_id', $lineKeys)->orderBy('position')->get() as $tax) {
            $taxes[$tax->invoice_line_id][] = $tax;
        }

        return $taxes;
    }

    /**
     * How each amount that moved of some lines splits between the line's price and each of its taxes, by
     * the amount's key: `in:<allocation>` for what paid a line, `back:<credit>` for what a void of it gave
     * back, `out:a<allocation>` and `out:c<credit>` for what a line that gives back spent or left as
     * credit. Every row that ever moved money of each line is walked, the oldest first, so each tax's
     * share of an amount is its share of all that has moved of the line with it, less its share of all
     * that moved before it. Each split is of the amount's size, its parts carrying its direction: where
     * a tax's share rounds up on the amount, the price's part may run the other way, and keeps its sign,
     * so the parts always add up to the amount. Its sign as a whole is the caller's.
     *
     * @param  list<int>  $lineKeys  The lines' row keys.
     * @param  array<int, InvoiceLine>  $lines  The lines, by row key.
     * @param  array<int, list<InvoiceLineTax>>  $taxes  Their taxes, by the line's row key.
     * @param  array<int, Invoice>  $invoices  The lines' invoices, by row key: each line's currency.
     * @return array<string, array{0: int, 1: array<int, int>}> The price's part and each tax's, by the tax's row key.
     */
    private function splits(array $lineKeys, array $lines, array $taxes, array $invoices): array
    {
        if ($lineKeys === []) {
            return [];
        }
        $history = [];
        $add = static function (int $lineKey, string $key, \DateTimeInterface $made, int $order, int $id, int $amount) use (&$history): void {
            $history[$lineKey][] = [$made->format('Y-m-d H:i:s.u'), $order, $id, $key, $amount];
        };
        foreach (PaymentAllocation::query()->whereIn('invoice_line_id', $lineKeys)->get() as $allocation) {
            $add($allocation->invoice_line_id, "in:{$allocation->id}", $allocation->created_at, 0, $allocation->id, $allocation->amount);
        }
        foreach (Credit::query()->whereIn('given_back_of_line_id', $lineKeys)->get() as $credit) {
            $add((int) $credit->given_back_of_line_id, "back:{$credit->id}", $credit->created_at, 1, $credit->id, -$credit->amount);
        }
        foreach (PaymentAllocation::query()->whereIn('from_line_id', $lineKeys)->get() as $allocation) {
            $add((int) $allocation->from_line_id, "out:a{$allocation->id}", $allocation->created_at, 0, $allocation->id, $allocation->amount);
        }
        foreach (Credit::query()->whereIn('from_line_id', $lineKeys)->whereNull('given_back_of_line_id')->get() as $credit) {
            $add((int) $credit->from_line_id, "out:c{$credit->id}", $credit->created_at, 1, $credit->id, $credit->amount);
        }
        $splits = [];
        foreach ($history as $lineKey => $rows) {
            $line = $lines[$lineKey] ?? null;
            if (! $line instanceof InvoiceLine) {
                continue;
            }
            $currency = $invoices[$line->invoice_id]->currency;
            $lineTaxes = $taxes[$lineKey] ?? [];
            $total = abs($line->amount + array_sum(array_map(static fn (InvoiceLineTax $tax): int => $tax->amount, $lineTaxes)));
            sort($rows);
            $moved = 0;
            foreach ($rows as [, , , $key, $amount]) {
                $before = $moved;
                $moved = max(0, $moved + $amount);
                $byTax = [];
                $price = $moved - $before;
                foreach ($lineTaxes as $tax) {
                    $part = $total === 0 ? 0 : RefundShares::share(new Money(min($moved, $total), $currency), abs($tax->amount), $total)->minus(RefundShares::share(new Money(min($before, $total), $currency), abs($tax->amount), $total))->amount;
                    $byTax[$tax->id] = $part;
                    $price -= $part;
                }
                $direction = $moved < $before ? -1 : 1;
                $splits[$key] = [$direction * $price, array_map(static fn (int $part): int => $direction * $part, $byTax)];
            }
        }

        return $splits;
    }
}
