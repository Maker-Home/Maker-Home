<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\SettingsReader;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Models\Integrations\PluginRecord;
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
use App\Services\Imports\MoneyImport;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Ledger\InvoiceFilter;
use App\Support\Ledger\InvoiceSummary;
use App\Support\Ledger\InvoiceView;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\LineFigures;
use App\Support\Ledger\LineView;
use App\Support\Ledger\PaidLineShare;
use App\Support\Ledger\PaidShare;
use App\Support\Ledger\PayerBalance;
use App\Support\Ledger\PaymentSummary;
use App\Support\Ledger\PaymentView;
use App\Support\Ledger\PresentPayer;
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
 * What a line comes to, whether it is paid in full or void, and where an invoice stands are decided in one
 * place, {@see LineFigures()}, which every figure and every list reads through. A refund gives money back
 * and leaves what is owed where it was. A payer owes the sum of what is owed on their lines; their credit
 * is their credits, but those awaiting a decision, less each use of them.
 */
final readonly class LedgerReader
{
    /**
     * Where an invoice stands, over the figures {@see invoiceFigures()} joins as `figures`: open or part
     * paid while something is owed, by whether anything was paid; void once nothing is owed where a line
     * was voided whole and none is paid in full; paid otherwise, which takes in an invoice of only lines
     * that give back, which was never voided.
     */
    private const string INVOICE_STATE = "case when coalesce(figures.owed, 0) > 0 then (case when coalesce(figures.paid, 0) > 0 then 'partPaid' else 'open' end) when coalesce(figures.void, 0) = 1 and coalesce(figures.paid_in_full, 0) = 0 then 'void' else 'paid' end";

    /** The import's key for an invoice it brought, as {@see MoneyImport::invoiceKey()} makes it: the public id of the source's plugin record first. */
    private const string IMPORTED_INVOICE_KEY = '/^import:([^:]+):invoice:/';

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
     * An order to pay credit out in words, for the page of the reauthentication that confirms it (SEC-59): its
     * amount, its payer and how it is paid, as stored; null where its payer is not on file. It names a
     * person and an amount, so it is asked only for a caller who may be given both ({@see PayoutReauthenticationWords}).
     *
     * @param  CreditPayoutOrder  $order  The order.
     */
    public function payoutWords(CreditPayoutOrder $order): ?string
    {
        $payer = $this->payerOf($order);
        if ($payer === null) {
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
     * The person an order pays credit out to; null where they are not on file.
     *
     * @param  CreditPayoutOrder  $order  The order.
     */
    public function payerOf(CreditPayoutOrder $order): ?Person
    {
        return Person::query()->whereKey($order->payer_person_id)->first();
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
     * What each line comes to now, as {@see LineFigures()} decides it.
     *
     * @param  list<int>  $lineKeys  The lines' row keys.
     * @return array<int, LineFigures> By row key, for each line asked that is on file.
     */
    public function figures(array $lineKeys): array
    {
        if ($lineKeys === []) {
            return [];
        }
        $figures = [];
        foreach ($this->lineFigures($lineKeys)->get() as $row) {
            $figures[(int) $row->id] = new LineFigures(
                (int) $row->total,
                (int) $row->tax,
                (int) $row->voided,
                (int) $row->waived,
                (int) $row->paid,
                (int) $row->refunded,
                (int) $row->charged,
                (int) $row->owed,
                (int) $row->paid_in_full === 1,
                (int) $row->void === 1,
            );
        }

        return $figures;
    }

    /**
     * An invoice with its lines, what each comes to and what each payment paid of it: what it allocated to
     * the invoice's lines, less what voids of them gave back of it as credit, so the shares add up to what
     * the invoice answers as paid by payments. Its payer is who pays it now ({@see PresentPayer}).
     *
     * @param  Invoice  $invoice  The invoice.
     *
     * @throws \LogicException When its payer is not on file, which a payer never leaves.
     */
    public function view(Invoice $invoice): InvoiceView
    {
        $payer = Person::query()->whereKey($invoice->presentPayerKey())->first();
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
        $givenBack = Credit::query()->whereIn('given_back_of_line_id', $keys)->whereNotNull('from_payment_id')
            ->selectRaw('from_payment_id, sum(amount) as amount')->groupBy('from_payment_id')->pluck('amount', 'from_payment_id')->all();
        $payments = Payment::query()->whereIn('id', $byPayment->pluck('payment_id')->all())->get()->keyBy('id');
        foreach ($byPayment as $row) {
            $paymentKey = (int) $row->getAttribute('payment_id');
            $payment = $payments->get($paymentKey);
            if ($payment instanceof Payment) {
                $shares[] = new PaidShare($payment, (int) $row->getAttribute('paid') - (int) ($givenBack[$paymentKey] ?? 0));
            }
        }

        $raisedBy = $invoice->raised_by_person_id === null ? null : Person::query()->whereKey($invoice->raised_by_person_id)->first();
        $figured = $this->invoiceFigures($keys)->where('invoices.id', $invoice->id)->first();
        $state = LedgerInvoiceState::from($figured === null ? LedgerInvoiceState::Void->value : (string) $figured->state);

        return new InvoiceView($invoice, $payer, $views, $shares, $state, $this->days->today(), $raisedBy);
    }

    /**
     * A payment with each line it paid, each refund of it and what it left as credit: each line's share is
     * what it allocated to the line less what a void of the line gave back of it as credit, and what it
     * left as credit is what it paid beyond what was owed and what voids gave back of it.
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
        $givenBack = Credit::query()->where('from_payment_id', $payment->id)->whereNotNull('given_back_of_line_id')
            ->selectRaw('given_back_of_line_id, sum(amount) as amount')->groupBy('given_back_of_line_id')->pluck('amount', 'given_back_of_line_id')->all();
        $paid = [];
        foreach ($allocations as $allocation) {
            $line = $lines->get($allocation->invoice_line_id);
            $invoice = $line instanceof InvoiceLine ? $invoices->get($line->invoice_id) : null;
            if ($line instanceof InvoiceLine && $invoice instanceof Invoice) {
                $paid[] = new PaidLineShare($line, $invoice, $taxes[$line->id] ?? [], $allocation->amount - (int) ($givenBack[$line->id] ?? 0));
            }
        }
        $refunds = [];
        foreach (Refund::query()->where('payment_id', $payment->id)->orderBy('id')->get() as $refund) {
            $refunds[] = ['refund' => $refund, 'amount' => (int) RefundLine::query()->where('refund_id', $refund->id)->sum('amount')];
        }

        return new PaymentView($payment, $payer, $paid, $refunds, Credit::query()->where('from_payment_id', $payment->id)->whereNull('given_back_of_line_id')->first(), array_sum(array_map(static fn (mixed $amount): int => (int) $amount, $givenBack)));
    }

    /**
     * What a payer owes, how much of it is past its due day, and what they have in credit: of the invoices
     * they pay now ({@see PresentPayer}), a household's among them.
     *
     * @param  Person  $payer  The payer.
     */
    public function balance(Person $payer): PayerBalance
    {
        $currency = $this->currency();
        $today = $this->days->today();
        $owed = 0;
        $overdue = 0;
        $lines = $this->database->table('invoice_lines')->select('invoice_lines.id')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->whereRaw(PresentPayer::ofInvoice().' = ?', [$payer->id]);
        foreach ($this->invoiceFigures($lines)->whereRaw(PresentPayer::ofInvoice().' = ?', [$payer->id])->get() as $row) {
            $owing = (int) $row->owed;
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
     * of it. A payout is taken from the oldest first, as a spend is. A credit an import brought is left out:
     * it is spent on nothing and paid out to nobody until the design says it may be (MIG-2, PAY-41).
     *
     * @param  Person  $payer  The payer.
     * @return list<array{credit: Credit, left: int}>
     */
    public function creditsToSpend(Person $payer): array
    {
        $credits = array_values(Credit::query()->where('payer_person_id', $payer->id)->where('awaiting_decision', false)->where('brought_by_import', false)->orderBy('id')->get()->all());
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
     * Whether an invoice was brought by an import and is still billed at its source (docs/design.md MIG-14,
     * MIG-23): the one answer to it, which every write that takes money for an invoice asks, the ledger's
     * own and the charger's. It is so while the source that brought it, named by the import's key for it
     * ({@see MoneyImport::invoiceKey()}), is in use or closing; a source kept for its history only, or off,
     * bills nothing, and an invoice whose key names no source on record is billed at none. Nothing is
     * stored: the source's state is read when asked.
     *
     * @param  Invoice  $invoice  The invoice.
     */
    public function billedAtSource(Invoice $invoice): bool
    {
        if (! $invoice->brought_by_import || $invoice->origin_key === null || preg_match(self::IMPORTED_INVOICE_KEY, $invoice->origin_key, $match) !== 1) {
            return false;
        }

        return PluginRecord::query()->where('public_id', $match[1])->whereIn('state', [PluginState::InUse->value, PluginState::Closing->value])->exists();
    }

    /**
     * The lines for one thing that still owe something, the oldest first (PAY-34): what a recovery case
     * or a renewal asks about.
     *
     * @param  InvoiceLineType  $type  The type of line.
     * @param  string  $forId  The public id of the thing.
     * @return list<InvoiceLine>
     */
    public function openLinesFor(InvoiceLineType $type, string $forId): array
    {
        $lines = array_values(InvoiceLine::query()->where('type', $type->value)->where('for_record', $forId)->where('amount', '>', 0)->orderBy('id')->get()->all());
        $figures = $this->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));

        return array_values(array_filter($lines, static fn (InvoiceLine $line): bool => $figures[$line->id]->owed() > 0));
    }

    /**
     * One page of invoices, the newest first, kept to the filter. Where the filter names a payer, only that
     * payer's lines are added up, so a page costs what the payer's own ledger does.
     *
     * @param  InvoiceFilter  $filter  What to keep the list to.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Invoice>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function invoices(InvoiceFilter $filter, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->invoiceList($filter);

        /** @var Page<Invoice>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where an invoice stands in the list a filter keeps (docs/design.md ADM-1, R526): the invoices on
     * either side, its place and the total, placed by its own row whether or not the filter keeps it now.
     *
     * @param  InvoiceFilter  $filter  What the list is kept to.
     * @param  Invoice  $invoice  The invoice.
     * @return Neighbors<Invoice>
     */
    public function invoiceNeighbors(InvoiceFilter $filter, Invoice $invoice): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->invoiceList($filter);

        /** @var Neighbors<Invoice> */
        return $this->pager->neighbors($query, $invoice);
    }

    /**
     * The query of the invoices a filter keeps, the newest first, with where each stands worked out from
     * the ledger's rows. Where the filter names a payer, the list holds the invoices that payer pays now
     * ({@see PresentPayer}), a household's among them, and only their lines are added up.
     *
     * @param  InvoiceFilter  $filter  What to keep the list to.
     * @return Builder<Invoice>
     */
    private function invoiceList(InvoiceFilter $filter): Builder
    {
        $payerLines = $filter->payer === null ? null : $this->database->table('invoice_lines')->select('invoice_lines.id')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->whereRaw(PresentPayer::ofInvoice().' = ?', [$filter->payer->id]);
        $inner = $this->invoiceFigures($payerLines)->select('invoices.*');
        if ($filter->payer !== null) {
            $inner->whereRaw(PresentPayer::ofInvoice().' = ?', [$filter->payer->id]);
        }
        if ($filter->type !== null) {
            $inner->where('invoices.type', $filter->type->value);
        }
        if ($filter->raisedFrom !== null) {
            $inner->where('invoices.raised_at', '>=', $filter->raisedFrom);
        }
        if ($filter->raisedBefore !== null) {
            $inner->where('invoices.raised_at', '<', $filter->raisedBefore);
        }
        $owed = 'coalesce(figures.owed, 0)';
        if ($filter->state !== null) {
            $inner->whereRaw(self::INVOICE_STATE.' = ?', [$filter->state->value]);
        }
        if ($filter->overdue !== null) {
            $filter->overdue
                ? $inner->whereRaw("{$owed} > 0")->where('invoices.due_on', '<', $this->days->today())
                : $inner->where(fn (QueryBuilder $query): QueryBuilder => $query->whereRaw("{$owed} = 0")->orWhere('invoices.due_on', '>=', $this->days->today()));
        }

        return Invoice::query()->fromSub($inner, 'invoices')->orderByDesc('id');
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
     * What a short line shows of each of some invoices (docs/design.md ADM-13): who pays it now, what it
     * comes to and what is owed, worked out from the rows as {@see invoiceFigures()} does for a list, so
     * the invoices are read in two statements however many there are.
     *
     * @param  list<string>  $publicIds  The invoices' ids; one not on file is left out.
     * @return array<string, InvoiceSummary> By the invoice's id.
     */
    public function invoiceSummaries(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $lineKeys = $this->database->table('invoice_lines')->select('invoice_lines.id')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->whereIn('invoices.public_id', $publicIds);
        $rows = $this->invoiceFigures($lineKeys)->whereIn('invoices.public_id', $publicIds)
            ->addSelect(['invoices.public_id', 'invoices.currency', 'invoices.raised_at', 'figures.total'])
            ->selectRaw(PresentPayer::ofInvoice().' as present_payer')->get()->all();
        $payers = Person::query()->whereIn('id', array_map(static fn (object $row): int => (int) $row->present_payer, $rows))->get()->keyBy('id');
        $summaries = [];
        foreach ($rows as $row) {
            $payer = $payers->get((int) $row->present_payer);
            if ($payer instanceof Person) {
                $summaries[(string) $row->public_id] = new InvoiceSummary(
                    (string) $row->public_id,
                    $payer,
                    (string) $row->currency,
                    (int) $row->total,
                    (int) $row->owed,
                    new \DateTimeImmutable((string) $row->raised_at),
                    LedgerInvoiceState::from((string) $row->state),
                );
            }
        }

        return $summaries;
    }

    /**
     * What a short line shows of each of some payments (docs/design.md ADM-13): the payment, who paid it
     * and what its refunds gave back, in three statements however many there are.
     *
     * @param  list<string>  $publicIds  The payments' ids; one not on file is left out.
     * @return array<string, PaymentSummary> By the payment's id.
     */
    public function paymentSummaries(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $payments = Payment::query()->whereIn('public_id', $publicIds)->get()->all();
        $keys = array_map(static fn (Payment $payment): int => $payment->id, $payments);
        $refunded = $this->database->table('refund_lines')->join('refunds', 'refunds.id', '=', 'refund_lines.refund_id')
            ->whereIn('refunds.payment_id', $keys)->groupBy('refunds.payment_id')
            ->selectRaw('refunds.payment_id, sum(refund_lines.amount) as amount')->pluck('amount', 'payment_id')->all();
        $payers = Person::query()->whereIn('id', array_map(static fn (Payment $payment): int => $payment->payer_person_id, $payments))->get()->keyBy('id');
        $summaries = [];
        foreach ($payments as $payment) {
            $payer = $payers->get($payment->payer_person_id);
            if ($payer instanceof Person) {
                $summaries[$payment->public_id] = new PaymentSummary($payment, $payer, (int) ($refunded[$payment->id] ?? 0));
            }
        }

        return $summaries;
    }

    /**
     * One page of the orders to pay a person's credit out, the newest first, confirmed or not.
     *
     * @param  Person  $payer  Whose credit they pay out.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<CreditPayoutOrder>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function payoutOrders(Person $payer, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = CreditPayoutOrder::query()->where('payer_person_id', $payer->id)->orderByDesc('id');

        /** @var Page<CreditPayoutOrder>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Invoices joined to what their lines come to, as {@see LineFigures()} decides it: for each, `total`
     * (what its lines come to with tax), `owed` (what is still owed on its lines), `charged` (what its lines charge after their voids and amounts waived),
     * `paid` (what was paid of its lines, less what voids gave back) and `state` (where it stands).
     *
     * @param  list<int>|QueryBuilder|null  $lineKeys  The lines to work out, by row key or as a query of
     *                                                 them; every line when null. An invoice whose lines are
     *                                                 left out reads as owing nothing.
     */
    private function invoiceFigures(array|QueryBuilder|null $lineKeys = null): QueryBuilder
    {
        $lines = $this->database->table($this->lineFigures($lineKeys), 'f')
            ->selectRaw('f.invoice_id, sum(f.total) as total, sum(f.owed) as owed, sum(f.charged) as charged, sum(f.paid) as paid, max(f.paid_in_full) as paid_in_full, max(f.void) as void')
            ->groupBy('f.invoice_id');

        return $this->database->table('invoices')->leftJoinSub($lines, 'figures', 'figures.invoice_id', '=', 'invoices.id')
            ->addSelect(['invoices.due_on', 'figures.owed', 'figures.charged', 'figures.paid'])
            ->selectRaw(self::INVOICE_STATE.' as state');
    }

    /**
     * The one decider of what a line comes to (docs/design.md PAY-5, PAY-24, P6; decision 11 of the plan),
     * one row for each line, worked out from the rows alone, so the order they were written in never
     * changes the answer. Every figure the reader gives and every list it filters reads through it.
     *
     * A line stands at its total with tax less what voids took off it. What was paid of it is what was
     * allocated to it, by payments, credits and the invoice's lines that give back, less what voids gave
     * back of that as credit. What is owed is what it stands at, less what was waived, less what was
     * paid, and never below nothing. A line is void when voids took the whole of it: a void of part, with
     * the rest waived or not, leaves it standing. It is paid in full when nothing is owed of it and it is
     * not void: paid, waived, or priced at nothing. A line that gives back is neither, and owes nothing.
     *
     * Each row has `id`, `invoice_id`, `total`, `tax`, `voided`, `waived`, `paid`, `refunded`, `charged`,
     * `owed`, and `paid_in_full` and `void` as 1 or 0.
     *
     * @param  list<int>|QueryBuilder|null  $lineKeys  The lines to work out, by row key or as a query of
     *                                                 their keys; every line when null.
     */
    private function lineFigures(array|QueryBuilder|null $lineKeys = null): QueryBuilder
    {
        $kept = static fn (QueryBuilder $query, string $key): QueryBuilder => $lineKeys === null ? $query : $query->whereIn($key, $lineKeys);
        $summed = fn (string $table): QueryBuilder => $kept($this->database->table($table), 'invoice_line_id')
            ->selectRaw('invoice_line_id as line_id, sum(amount) as amount')->groupBy('invoice_line_id');
        $givenBack = $kept($this->database->table('credits'), 'given_back_of_line_id')->whereNotNull('given_back_of_line_id')
            ->selectRaw('given_back_of_line_id as line_id, sum(amount) as amount')->groupBy('given_back_of_line_id');
        $adjusted = $kept($this->database->table('invoice_adjustments'), 'invoice_line_id')
            ->selectRaw("invoice_line_id as line_id, sum(case when type = 'void' then amount else 0 end) as voided, sum(case when type = 'waive' then amount else 0 end) as waived")
            ->groupBy('invoice_line_id');
        $sums = $kept($this->database->table('invoice_lines as l'), 'l.id')
            ->leftJoinSub($summed('invoice_line_taxes'), 't', 't.line_id', '=', 'l.id')
            ->leftJoinSub($adjusted, 'a', 'a.line_id', '=', 'l.id')
            ->leftJoinSub($summed('payment_allocations'), 'p', 'p.line_id', '=', 'l.id')
            ->leftJoinSub($summed('refund_lines'), 'r', 'r.line_id', '=', 'l.id')
            ->leftJoinSub($givenBack, 'g', 'g.line_id', '=', 'l.id')
            ->selectRaw('l.id, l.invoice_id, l.amount + coalesce(t.amount, 0) as total, coalesce(t.amount, 0) as tax, coalesce(a.voided, 0) as voided, coalesce(a.waived, 0) as waived, coalesce(p.amount, 0) - coalesce(g.amount, 0) as paid, coalesce(r.amount, 0) as refunded');
        $judged = $this->database->table($sums, 's')->selectRaw(
            's.*, case when s.total < 0 then 0 else greatest(0, s.total - s.voided - s.waived) end as charged, '
            .'case when s.total < 0 then 0 else greatest(0, greatest(0, s.total - s.voided) - s.waived - s.paid) end as owed, '
            .'case when s.total >= 0 and s.voided > 0 and s.voided >= s.total then 1 else 0 end as void'
        );

        return $this->database->table($judged, 'j')
            ->selectRaw('j.*, case when j.total >= 0 and j.void = 0 and j.owed = 0 then 1 else 0 end as paid_in_full');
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
