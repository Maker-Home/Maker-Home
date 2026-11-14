<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\SettingsReader;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundLine;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Ledger\InvoiceFilter;
use App\Support\Ledger\InvoiceView;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\LineFigures;
use App\Support\Ledger\LineView;
use App\Support\Ledger\PaidLineShare;
use App\Support\Ledger\PaidShare;
use App\Support\Ledger\PayerBalance;
use App\Support\Ledger\PaymentView;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Reads the ledger (docs/design.md PAY-5, PAY-13, PAY-32, P6): what a line and an invoice come to, what a
 * payer owes and has in credit, the open lines for a thing, a payment with what it paid, and the lists.
 * Nothing it answers is stored: each figure is added up from the rows when it is asked, and a list kept to
 * one state is filtered by the same sums worked out in the query.
 *
 * What is owed on a line is its total with tax, less its adjustments, less what was paid of it by
 * payments, credits and the invoice's lines that give back. A refund gives money back and takes the same
 * off what the line charges, so what is owed is where it was. A payer owes the sum of what is owed on
 * their lines; their credit is their credits, but those awaiting a decision, less each use of them.
 */
final readonly class LedgerReader
{
    /**
     * @param  ConnectionInterface  $database  The database the rows are in.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @param  CursorPager  $pager  Pages the lists and seals their cursors.
     * @param  SettingsReader  $settings  The organization's currency.
     */
    public function __construct(
        private ConnectionInterface $database,
        private MembershipDays $days,
        private CursorPager $pager,
        private SettingsReader $settings,
    ) {}

    /**
     * An invoice, by its public id; null for one not on file.
     *
     * @param  string  $publicId  The id.
     */
    public function invoice(string $publicId): ?Invoice
    {
        return Invoice::query()->where('public_id', $publicId)->first();
    }

    /**
     * A payment, by its public id; null for one not on file.
     *
     * @param  string  $publicId  The id.
     */
    public function payment(string $publicId): ?Payment
    {
        return Payment::query()->where('public_id', $publicId)->first();
    }

    /**
     * A payment, by the system's own reference for it; null for none.
     *
     * @param  string  $reference  The reference.
     */
    public function paymentByReference(string $reference): ?Payment
    {
        return Payment::query()->where('reference', $reference)->first();
    }

    /**
     * An order to pay credit out, by its public id; null for one not on file.
     *
     * @param  string  $publicId  The id.
     */
    public function payoutOrder(string $publicId): ?CreditPayoutOrder
    {
        return CreditPayoutOrder::query()->where('public_id', $publicId)->first();
    }

    /**
     * An order to pay credit out in words, for the page of the fresh proof that confirms it (SEC-59): its
     * amount, its payer and how it is paid, as stored; null for an order not on file.
     *
     * @param  string  $publicId  The order's id.
     */
    public function payoutWords(string $publicId): ?string
    {
        $order = $this->payoutOrder($publicId);
        $payer = $order === null ? null : Person::query()->whereKey($order->payer_person_id)->first();
        if ($order === null || $payer === null) {
            return null;
        }

        return 'A payout of '.LedgerAmounts::words(new Money($order->amount, $order->currency))." to {$payer->name} by {$order->method->value}";
    }

    /**
     * The confirmation of an order to pay credit out; null while it is not confirmed.
     *
     * @param  CreditPayoutOrder  $order  The order.
     */
    public function payoutOf(CreditPayoutOrder $order): ?CreditPayout
    {
        return CreditPayout::query()->where('credit_payout_order_id', $order->id)->first();
    }

    /**
     * The public id of a person, by row key; null for none.
     *
     * @param  ?int  $personKey  The person's row key.
     */
    public function personId(?int $personKey): ?PublicId
    {
        return $personKey === null ? null : Person::query()->whereKey($personKey)->first()?->publicId();
    }

    /**
     * The lines of an invoice, in their order.
     *
     * @param  Invoice  $invoice  The invoice.
     * @return list<InvoiceLine>
     */
    public function linesOf(Invoice $invoice): array
    {
        return array_values(InvoiceLine::query()->where('invoice_id', $invoice->id)->orderBy('position')->get()->all());
    }

    /**
     * A line of an invoice, by its public id; null for one that is not that invoice's.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  string  $publicId  The line's id.
     */
    public function lineOf(Invoice $invoice, string $publicId): ?InvoiceLine
    {
        return InvoiceLine::query()->where('invoice_id', $invoice->id)->where('public_id', $publicId)->first();
    }

    /**
     * What each line comes to now.
     *
     * @param  list<int>  $lineKeys  The lines' row keys.
     * @return array<int, LineFigures> By row key, for each line asked.
     */
    public function figures(array $lineKeys): array
    {
        if ($lineKeys === []) {
            return [];
        }
        $amounts = InvoiceLine::query()->whereIn('id', $lineKeys)->pluck('amount', 'id')->all();
        $tax = $this->sums('invoice_line_taxes', $lineKeys);
        $adjusted = $this->sums('invoice_adjustments', $lineKeys);
        $paid = $this->sums('payment_allocations', $lineKeys);
        $refunded = $this->sums('refund_lines', $lineKeys);
        $figures = [];
        foreach ($lineKeys as $key) {
            $lineTax = $tax[$key] ?? 0;
            $figures[$key] = new LineFigures((int) ($amounts[$key] ?? 0) + $lineTax, $lineTax, $adjusted[$key] ?? 0, $paid[$key] ?? 0, $refunded[$key] ?? 0);
        }

        return $figures;
    }

    /**
     * An invoice with its lines, what each comes to and what each payment paid of it.
     *
     * @param  Invoice  $invoice  The invoice.
     *
     * @throws \LogicException When its payer is not on file, which a payer never leaves.
     */
    public function view(Invoice $invoice): InvoiceView
    {
        $payer = Person::query()->whereKey($invoice->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('An invoice\'s payer is always on file.');
        }
        $lines = $this->linesOf($invoice);
        $keys = array_map(static fn (InvoiceLine $line): int => $line->id, $lines);
        $figures = $this->figures($keys);
        $changes = $this->byLine(InvoiceLinePriceChange::query()->whereIn('invoice_line_id', $keys)->orderBy('position')->get()->all());
        $taxes = $this->byLine(InvoiceLineTax::query()->whereIn('invoice_line_id', $keys)->orderBy('position')->get()->all());
        $adjustments = $this->byLine(InvoiceAdjustment::query()->whereIn('invoice_line_id', $keys)->orderBy('id')->get()->all());
        $views = [];
        foreach ($lines as $line) {
            $views[] = new LineView($line, $changes[$line->id] ?? [], $taxes[$line->id] ?? [], $adjustments[$line->id] ?? [], $figures[$line->id]);
        }
        $shares = [];
        $byPayment = PaymentAllocation::query()->whereIn('invoice_line_id', $keys)->whereNotNull('payment_id')
            ->selectRaw('payment_id, sum(amount) as paid')->groupBy('payment_id')->orderBy('payment_id')->get();
        $payments = Payment::query()->whereIn('id', $byPayment->pluck('payment_id')->all())->get()->keyBy('id');
        foreach ($byPayment as $row) {
            $payment = $payments->get((int) $row->getAttribute('payment_id'));
            if ($payment instanceof Payment) {
                $shares[] = new PaidShare($payment, (int) $row->getAttribute('paid'));
            }
        }

        $raisedBy = $invoice->raised_by_person_id === null ? null : Person::query()->whereKey($invoice->raised_by_person_id)->first();

        return new InvoiceView($invoice, $payer, $views, $shares, $this->days->today(), $raisedBy);
    }

    /**
     * A payment with each line it paid, each refund of it and what it left as credit.
     *
     * @param  Payment  $payment  The payment.
     *
     * @throws \LogicException When its payer is not on file, which a payer never leaves.
     */
    public function paymentView(Payment $payment): PaymentView
    {
        $payer = Person::query()->whereKey($payment->payer_person_id)->first();
        if ($payer === null) {
            throw new \LogicException('A payment\'s payer is always on file.');
        }
        $allocations = PaymentAllocation::query()->where('payment_id', $payment->id)->orderBy('id')->get()->all();
        $lineKeys = array_values(array_unique(array_map(static fn (PaymentAllocation $allocation): int => $allocation->invoice_line_id, $allocations)));
        $lines = InvoiceLine::query()->whereIn('id', $lineKeys)->get()->keyBy('id');
        $invoices = Invoice::query()->whereIn('id', $lines->pluck('invoice_id')->all())->get()->keyBy('id');
        $taxes = $this->byLine(InvoiceLineTax::query()->whereIn('invoice_line_id', $lineKeys)->orderBy('position')->get()->all());
        $paid = [];
        foreach ($allocations as $allocation) {
            $line = $lines->get($allocation->invoice_line_id);
            $invoice = $line instanceof InvoiceLine ? $invoices->get($line->invoice_id) : null;
            if ($line instanceof InvoiceLine && $invoice instanceof Invoice) {
                $paid[] = new PaidLineShare($line, $invoice, $taxes[$line->id] ?? [], $allocation->amount);
            }
        }
        $refunds = [];
        foreach (Refund::query()->where('payment_id', $payment->id)->orderBy('id')->get() as $refund) {
            $refunds[] = ['refund' => $refund, 'amount' => (int) RefundLine::query()->where('refund_id', $refund->id)->sum('amount')];
        }

        return new PaymentView($payment, $payer, $paid, $refunds, Credit::query()->where('from_payment_id', $payment->id)->first());
    }

    /**
     * What a payer owes, how much of it is past its due day, and what they have in credit.
     *
     * @param  Person  $payer  The payer.
     */
    public function balance(Person $payer): PayerBalance
    {
        $currency = $this->currency();
        $today = $this->days->today();
        $owed = 0;
        $overdue = 0;
        foreach ($this->invoiceFigures()->where('invoices.payer_person_id', $payer->id)->get() as $row) {
            $owing = max(0, (int) $row->charged - (int) $row->paid);
            $owed += $owing;
            if ((string) $row->due_on < $today) {
                $overdue += $owing;
            }
        }
        $credits = Credit::query()->where('payer_person_id', $payer->id);
        $given = (int) (clone $credits)->where('awaiting_decision', false)->sum('amount');
        $held = (int) (clone $credits)->where('awaiting_decision', true)->sum('amount');
        $used = (int) PaymentAllocation::query()->whereIn('credit_id', (clone $credits)->select('id'))->sum('amount');
        $paidOut = (int) CreditPayoutOrder::query()->where('payer_person_id', $payer->id)
            ->whereIn('id', CreditPayout::query()->select('credit_payout_order_id'))->sum('amount');

        return new PayerBalance(new Money($owed, $currency), new Money($overdue, $currency), new Money($given - $used - $paidOut, $currency), new Money($held, $currency));
    }

    /**
     * The credits of a payer that still have something to spend, the oldest first, each with what is left
     * of it. A payout is taken from the oldest first, as a spend is.
     *
     * @param  Person  $payer  The payer.
     * @return list<array{credit: Credit, left: int}>
     */
    public function creditsToSpend(Person $payer): array
    {
        $credits = array_values(Credit::query()->where('payer_person_id', $payer->id)->where('awaiting_decision', false)->orderBy('id')->get()->all());
        $used = PaymentAllocation::query()->whereIn('credit_id', array_map(static fn (Credit $credit): int => $credit->id, $credits))
            ->selectRaw('credit_id, sum(amount) as used')->groupBy('credit_id')->pluck('used', 'credit_id')->all();
        $paidOut = (int) CreditPayoutOrder::query()->where('payer_person_id', $payer->id)
            ->whereIn('id', CreditPayout::query()->select('credit_payout_order_id'))->sum('amount');
        $left = [];
        foreach ($credits as $credit) {
            $remaining = $credit->amount - (int) ($used[$credit->id] ?? 0);
            $fromPayouts = min($remaining, $paidOut);
            $paidOut -= $fromPayouts;
            $remaining -= $fromPayouts;
            if ($remaining > 0) {
                $left[] = ['credit' => $credit, 'left' => $remaining];
            }
        }

        return $left;
    }

    /**
     * The lines for one thing that still owe something, the oldest first (PAY-34): what a recovery case
     * or a renewal asks about.
     *
     * @param  InvoiceLineKind  $kind  The kind of line.
     * @param  string  $forId  The public id of the thing.
     * @return list<InvoiceLine>
     */
    public function openLinesFor(InvoiceLineKind $kind, string $forId): array
    {
        $lines = array_values(InvoiceLine::query()->where('kind', $kind->value)->where('for_record', $forId)->where('amount', '>', 0)->orderBy('id')->get()->all());
        $figures = $this->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));

        return array_values(array_filter($lines, static fn (InvoiceLine $line): bool => $figures[$line->id]->owed() > 0));
    }

    /**
     * One page of invoices, the newest first, kept to the filter.
     *
     * @param  InvoiceFilter  $filter  What to keep the list to.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Invoice>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function invoices(InvoiceFilter $filter, PageRequest $page): Page|Refusal
    {
        $inner = $this->invoiceFigures()->select('invoices.*');
        if ($filter->payer !== null) {
            $inner->where('invoices.payer_person_id', $filter->payer->id);
        }
        if ($filter->kind !== null) {
            $inner->where('invoices.kind', $filter->kind->value);
        }
        if ($filter->raisedFrom !== null) {
            $inner->where('invoices.raised_at', '>=', $filter->raisedFrom);
        }
        if ($filter->raisedBefore !== null) {
            $inner->where('invoices.raised_at', '<', $filter->raisedBefore);
        }
        $owed = 'greatest(0, coalesce(figures.charged, 0) - coalesce(figures.paid, 0))';
        if ($filter->state !== null) {
            match ($filter->state) {
                LedgerInvoiceState::Open => $inner->whereRaw("{$owed} > 0 and coalesce(figures.paid, 0) = 0"),
                LedgerInvoiceState::PartPaid => $inner->whereRaw("{$owed} > 0 and coalesce(figures.paid, 0) > 0"),
                LedgerInvoiceState::Paid => $inner->whereRaw("{$owed} = 0 and coalesce(figures.paid, 0) > 0"),
                LedgerInvoiceState::Void => $inner->whereRaw("{$owed} = 0 and coalesce(figures.paid, 0) = 0"),
            };
        }
        if ($filter->overdue !== null) {
            $filter->overdue
                ? $inner->whereRaw("{$owed} > 0")->where('invoices.due_on', '<', $this->days->today())
                : $inner->where(fn (QueryBuilder $query): QueryBuilder => $query->whereRaw("{$owed} = 0")->orWhere('invoices.due_on', '>=', $this->days->today()));
        }
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Invoice::query()->fromSub($inner, 'invoices')->orderByDesc('id');

        /** @var Page<Invoice>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * One page of payments, the newest first; of one payer where one is named.
     *
     * @param  ?Person  $payer  The payer; null for every payment.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Payment>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function payments(?Person $payer, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Payment::query()->orderByDesc('id');
        if ($payer !== null) {
            $query->where('payer_person_id', $payer->id);
        }

        /** @var Page<Payment>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Invoices joined to what their lines charge and what was paid of them: for each, `charged` (what its
     * lines above nothing charge after their adjustments) and `paid` (what was paid of those lines).
     */
    private function invoiceFigures(): QueryBuilder
    {
        $lines = $this->database->table('invoice_lines as l')
            ->leftJoinSub($this->database->table('invoice_line_taxes')->selectRaw('invoice_line_id, sum(amount) as amount')->groupBy('invoice_line_id'), 't', 't.invoice_line_id', '=', 'l.id')
            ->leftJoinSub($this->database->table('invoice_adjustments')->selectRaw('invoice_line_id, sum(amount) as amount')->groupBy('invoice_line_id'), 'a', 'a.invoice_line_id', '=', 'l.id')
            ->leftJoinSub($this->database->table('payment_allocations')->selectRaw('invoice_line_id, sum(amount) as amount')->groupBy('invoice_line_id'), 'p', 'p.invoice_line_id', '=', 'l.id')
            ->where('l.amount', '>', 0)
            ->selectRaw('l.invoice_id, sum(greatest(0, l.amount + coalesce(t.amount, 0) - coalesce(a.amount, 0))) as charged, sum(coalesce(p.amount, 0)) as paid')
            ->groupBy('l.invoice_id');

        return $this->database->table('invoices')->leftJoinSub($lines, 'figures', 'figures.invoice_id', '=', 'invoices.id')
            ->addSelect(['invoices.due_on', 'figures.charged', 'figures.paid']);
    }

    /**
     * The sum of `amount` of a table's rows for each line.
     *
     * @param  string  $table  The table, which has `invoice_line_id` and `amount`.
     * @param  list<int>  $lineKeys  The lines.
     * @return array<int, int> By line row key; a line with no row is left out.
     */
    private function sums(string $table, array $lineKeys): array
    {
        $sums = [];
        foreach ($this->database->table($table)->whereIn('invoice_line_id', $lineKeys)->selectRaw('invoice_line_id, sum(amount) as amount')->groupBy('invoice_line_id')->get() as $row) {
            $sums[(int) $row->invoice_line_id] = (int) $row->amount;
        }

        return $sums;
    }

    /**
     * Rows that name a line, grouped by the line.
     *
     * @template TRow of InvoiceLinePriceChange|InvoiceLineTax|InvoiceAdjustment
     *
     * @param  array<array-key, TRow>  $rows  The rows, in the order wanted.
     * @return array<int, list<TRow>>
     */
    private function byLine(array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row->invoice_line_id][] = $row;
        }

        return $grouped;
    }

    /**
     * The currency the organization charges in.
     */
    public function currency(): string
    {
        return $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
    }
}
