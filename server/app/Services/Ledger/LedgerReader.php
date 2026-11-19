<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Ledger\RefundsUnderWay;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\Dispute;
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
use App\Support\PaymentReports\PaidOfLines;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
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
 * is their credits, but those awaiting a decision, less each use of them and what refunds took back of
 * them. A credit awaits a decision while it is marked so and has no release, less what refunds took of it.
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
     * @param  RefundsUnderWay  $underWay  What refunds on their way hold of a credit they name.
     * @param  PayerLegalNames  $legalNames  The payer's legal name an invoice or a payment keeps.
     */
    public function __construct(
        private ConnectionInterface $database,
        private MembershipDays $days,
        private CursorPager $pager,
        private SettingsReader $settings,
        private RefundsUnderWay $underWay,
        private PayerLegalNames $legalNames,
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

        return 'A payout of '.LedgerAmounts::words(new Money($order->amount, $order->currency))." to {$payer->display_name} by {$order->method->value}";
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
     * What each line comes to now, or at a moment, as {@see LineFigures()} decides it: at a moment, from
     * the rows on file by then alone (docs/design.md REP-2), so a report for a past day reads what was
     * owed at that day's end.
     *
     * @param  list<int>  $lineKeys  The lines' row keys.
     * @param  ?\DateTimeImmutable  $at  The moment; null for now, every row on file.
     * @return array<int, LineFigures> By row key, for each line asked that is on file, at the moment where one is given.
     */
    public function figures(array $lineKeys, ?\DateTimeImmutable $at = null): array
    {
        if ($lineKeys === []) {
            return [];
        }
        $figures = [];
        foreach ($this->lineFigures($lineKeys, $at)->get() as $row) {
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
                (int) $row->credited,
            );
        }

        return $figures;
    }

    /**
     * What is left to return of each of a line's taxes (PAY-69): the tax charged, less what refunds gave back
     * of it and the tax rows of the later lines not void that give back part of the line, by the line's tax
     * row key. A void returns no tax of its own, so it is not counted.
     *
     * @param  InvoiceLine  $line  The line.
     * @return array<int, int> In minor units, by the key of the line's tax row.
     */
    public function taxLeftOf(InvoiceLine $line): array
    {
        $taxes = InvoiceLineTax::query()->where('invoice_line_id', $line->id)->orderBy('position')->get();
        $refunded = RefundLine::query()->where('invoice_line_id', $line->id)->whereNotNull('invoice_line_tax_id')
            ->selectRaw('invoice_line_tax_id, sum(amount) as amount')->groupBy('invoice_line_tax_id')->pluck('amount', 'invoice_line_tax_id')->all();
        $givers = array_values(array_map(intval(...), InvoiceLine::query()->where('gives_back_of_line_id', $line->id)->pluck('id')->all()));
        $standing = array_keys(array_filter($this->figures($givers), static fn (LineFigures $giver): bool => ! $giver->void));
        $returned = [];
        foreach (InvoiceLineTax::query()->whereIn('invoice_line_id', $standing)->get() as $tax) {
            $returned[$tax->name] = ($returned[$tax->name] ?? 0) - $tax->amount;
        }
        $left = [];
        foreach ($taxes as $tax) {
            $left[$tax->id] = $tax->amount - (int) ($refunded[$tax->id] ?? 0) - ($returned[$tax->name] ?? 0);
        }

        return $left;
    }

    /**
     * The lines, of some, that were paid in full and then given back whole with a void among what gave them
     * back (docs/design.md PAY-7, PAY-10, PAY-42, P6): voids alone, or voids and refunds together, returned
     * everything that paid them, so nothing paid stays on them. A line given back by refunds alone is left
     * out, since whether that moves the paid-through day back is the refund's own answer (PAY-10). A line
     * voided before it was ever paid in full is left out, since it never paid for anything. Each comes with
     * the moment the last void or refund of it was written. Worked out from the rows each time it is asked.
     *
     * A line that is not void now was paid in full at some time exactly when it is paid in full now, since
     * nothing raises what a line owes once it is lower. A line void now was paid in full before the void that
     * made it void when what was allocated to it, what was waived of it and its earlier voids cover its total.
     *
     * @param  list<int>  $lineKeys  The lines' row keys.
     * @return array<int, CarbonImmutable> By row key; a line not given back so is left out.
     */
    public function givenBackWhole(array $lineKeys): array
    {
        $whole = array_filter($this->figures($lineKeys), static fn (LineFigures $line): bool => $line->total > 0 && $line->voided > 0 && $line->paid - $line->refunded <= 0);
        if ($whole === []) {
            return [];
        }
        $keys = array_keys($whole);
        $allocated = PaymentAllocation::query()->whereIn('invoice_line_id', $keys)->selectRaw('invoice_line_id, sum(amount) as amount')->groupBy('invoice_line_id')->pluck('amount', 'invoice_line_id')->all();
        $lastVoid = [];
        $at = [];
        foreach (InvoiceAdjustment::query()->whereIn('invoice_line_id', $keys)->where('type', LedgerAdjustmentType::Void->value)->orderBy('id')->get() as $void) {
            $lastVoid[$void->invoice_line_id] = $void->amount;
            $at[$void->invoice_line_id] = $void->created_at;
        }
        $refunded = RefundLine::query()->whereIn('refund_lines.invoice_line_id', $keys)->join('refunds', 'refunds.id', '=', 'refund_lines.refund_id')
            ->selectRaw('refund_lines.invoice_line_id, max(refunds.created_at) as at')->groupBy('refund_lines.invoice_line_id')->pluck('at', 'invoice_line_id')->all();
        $given = [];
        foreach ($whole as $key => $line) {
            $paidBefore = $line->void
                ? (int) ($allocated[$key] ?? 0) + $line->waived + $line->voided - ($lastVoid[$key] ?? 0) >= $line->total
                : $line->paidInFull;
            if (! $paidBefore || ! isset($at[$key])) {
                continue;
            }
            $refundedAt = isset($refunded[$key]) ? CarbonImmutable::parse((string) $refunded[$key]) : null;
            $given[$key] = $refundedAt !== null && $refundedAt > $at[$key] ? $refundedAt : $at[$key];
        }

        return $given;
    }

    /**
     * An invoice with its lines, what each comes to and what each payment paid of it: what it allocated to
     * the invoice's lines, less what voids of them gave back of it as credit, so the shares add up to what
     * the invoice answers as paid by payments. Its payer is who pays it now ({@see PresentPayer}); the
     * person it was raised for, and the legal name it keeps of them, are read beside.
     *
     * @param  Invoice  $invoice  The invoice.
     *
     * @throws \LogicException When its payer or the person it was raised for is not on file, which neither ever leaves.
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
        $raisedFor = $payer->id === $invoice->payer_person_id ? $payer : Person::query()->whereKey($invoice->payer_person_id)->first();
        if ($raisedFor === null) {
            throw new \LogicException('The person an invoice was raised for is always on file.');
        }
        $figured = $this->invoiceFigures($keys)->where('invoices.id', $invoice->id)->first();
        $state = LedgerInvoiceState::from($figured === null ? LedgerInvoiceState::Void->value : (string) $figured->state);

        return new InvoiceView($invoice, $payer, $raisedFor, $this->legalNames->of($invoice, $raisedFor), $views, $shares, $state, $this->days->today(), $raisedBy);
    }

    /**
     * A payment with each line it paid, each refund of it and what it left as credit: each line's share is
     * what it allocated to the line in all, in the order it first paid it, less once what a void of the
     * line gave back of it as credit, as a refund reads it ({@see PaidOfLines}), and what it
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
        // Its allocations to each line, less once what a void of the line gave back of it as credit.
        $ofLines = PaidOfLines::of(
            array_values(array_map(static fn (PaymentAllocation $allocation): array => ['payment' => $payment->id, 'line' => $allocation->invoice_line_id, 'amount' => $allocation->amount], $allocations)),
            [$payment->id => array_map(static fn (mixed $amount): int => (int) $amount, $givenBack)],
        );
        $paid = [];
        foreach ($ofLines[$payment->id] ?? [] as $lineKey => $amount) {
            $line = $lines->get($lineKey);
            $invoice = $line instanceof InvoiceLine ? $invoices->get($line->invoice_id) : null;
            if ($line instanceof InvoiceLine && $invoice instanceof Invoice) {
                $paid[] = new PaidLineShare($line, $invoice, $taxes[$line->id] ?? [], $amount);
            }
        }
        $refundRows = array_values(Refund::query()->where('payment_id', $payment->id)->orderBy('id')->get()->all());
        $totals = $this->refundTotals(array_map(static fn (Refund $refund): int => $refund->id, $refundRows));
        $disputes = Dispute::query()->whereIn('id', array_values(array_filter(array_map(static fn (Refund $refund): ?int => $refund->dispute_id, $refundRows))))->get()->keyBy('id');
        $refunds = array_map(static fn (Refund $refund): array => ['refund' => $refund, 'amount' => $totals[$refund->id] ?? 0, 'disputeId' => $refund->dispute_id === null ? null : $disputes->get($refund->dispute_id)?->publicId()], $refundRows);
        $credits = $this->creditsOf($payment);
        $takenBack = (int) RefundCredit::query()->whereIn('credit_id', array_map(static fn (array $credit): int => $credit['credit']->id, $credits))->sum('amount');
        $awaiting = array_sum(array_map(static fn (array $credit): int => $credit['awaiting'] ? $credit['left'] : 0, $credits));

        return new PaymentView($payment, $payer, $this->legalNames->of($payment, $payer), $paid, $refunds, Credit::query()->where('from_payment_id', $payment->id)->whereNull('given_back_of_line_id')->first(), array_sum(array_map(static fn (mixed $amount): int => (int) $amount, $givenBack)), $takenBack, $awaiting);
    }

    /**
     * The credits a payment left, the oldest first: what it paid beyond what was owed, what voids of the
     * lines it paid gave back of it, or the whole of it where it could not be applied. Each comes with what
     * is left of it and whether it awaits a decision. One that awaits is left all it was, less what
     * refunds took of it; any other is left what is left of it to spend ({@see creditsToSpend()}).
     *
     * @param  Payment  $payment  The payment.
     * @return list<array{credit: Credit, left: int, awaiting: bool}>
     */
    public function creditsOf(Payment $payment): array
    {
        $credits = array_values(Credit::query()->where('from_payment_id', $payment->id)->orderBy('id')->get()->all());
        if ($credits === []) {
            return [];
        }
        $keys = array_map(static fn (Credit $credit): int => $credit->id, $credits);
        $released = array_flip(array_map(static fn (mixed $key): int => (int) $key, CreditRelease::query()->whereIn('credit_id', $keys)->pluck('credit_id')->all()));
        $taken = $this->takenBack($keys);
        $spendable = [];
        foreach (array_unique(array_map(static fn (Credit $credit): int => $credit->payer_person_id, $credits)) as $payerKey) {
            $payer = Person::query()->whereKey($payerKey)->first();
            foreach ($payer === null ? [] : $this->creditsToSpend($payer) as ['credit' => $credit, 'left' => $left]) {
                $spendable[$credit->id] = $left;
            }
        }
        $answer = [];
        foreach ($credits as $credit) {
            $awaiting = $credit->awaiting_decision && ! isset($released[$credit->id]);
            $left = $awaiting ? max(0, $credit->amount - ($taken[$credit->id] ?? 0)) : ($spendable[$credit->id] ?? 0);
            $answer[] = ['credit' => $credit, 'left' => $left, 'awaiting' => $awaiting && $left > 0];
        }

        return $answer;
    }

    /**
     * The release of a credit awaiting a decision; null while it is not released.
     *
     * @param  Credit  $credit  The credit.
     */
    public function releaseOf(Credit $credit): ?CreditRelease
    {
        return CreditRelease::query()->where('credit_id', $credit->id)->first();
    }

    /**
     * The payments whose credit awaits a decision now, the oldest first (docs/design.md PAY-41, QUE-3): a
     * credit marked so, with no release, of which refunds have not taken the whole. Nothing is stored to
     * say a payment awaits: it is worked out from the rows when asked.
     *
     * @return Builder<Payment>
     */
    public function paymentsAwaitingDecision(): Builder
    {
        $awaiting = Credit::query()->select('from_payment_id')->whereNotNull('from_payment_id')->where('awaiting_decision', true)
            ->whereNotIn('id', CreditRelease::query()->select('credit_id'))
            ->whereRaw('credits.amount > coalesce((select sum(rc.amount) from refund_credits rc where rc.credit_id = credits.id), 0)');

        return Payment::query()->whereIn('id', $awaiting)->orderBy('id');
    }

    /**
     * What a refund gave back in all, in minor units: what it gave back of lines, what it took back of
     * credit, and what neither could take.
     *
     * @param  Refund  $refund  The refund.
     */
    public function refundTotal(Refund $refund): int
    {
        return $this->refundTotals([$refund->id])[$refund->id] ?? 0;
    }

    /**
     * What refunds took back of each of some credits, by the credit's row key.
     *
     * @param  list<int>  $creditKeys  The credits' row keys.
     * @return array<int, int> In minor units; a credit refunds took nothing of is left out.
     */
    private function takenBack(array $creditKeys): array
    {
        if ($creditKeys === []) {
            return [];
        }
        $taken = [];
        foreach (RefundCredit::query()->whereIn('credit_id', $creditKeys)->selectRaw('credit_id, sum(amount) as amount')->groupBy('credit_id')->get() as $row) {
            $taken[(int) $row->getAttribute('credit_id')] = (int) $row->getAttribute('amount');
        }

        return $taken;
    }

    /**
     * What each of some refunds gave back in all, by the refund's row key: what it gave back of lines, what
     * it took back of credit, and what neither could take.
     *
     * @param  list<int>  $refundKeys  The refunds' row keys.
     * @return array<int, int> In minor units.
     */
    private function refundTotals(array $refundKeys): array
    {
        if ($refundKeys === []) {
            return [];
        }
        $lines = RefundLine::query()->whereIn('refund_id', $refundKeys)->selectRaw('refund_id, sum(amount) as amount')->groupBy('refund_id')->pluck('amount', 'refund_id')->all();
        $credits = RefundCredit::query()->whereIn('refund_id', $refundKeys)->selectRaw('refund_id, sum(amount) as amount')->groupBy('refund_id')->pluck('amount', 'refund_id')->all();
        $totals = [];
        foreach (Refund::query()->whereIn('id', $refundKeys)->get(['id', 'unapplied_amount']) as $refund) {
            $totals[$refund->id] = (int) ($lines[$refund->id] ?? 0) + (int) ($credits[$refund->id] ?? 0) + $refund->unapplied_amount;
        }

        return $totals;
    }

    /**
     * What a payer owes, how much of it is past its due day, and what they have in credit: of the invoices
     * they pay now ({@see PresentPayer}), a household's among them. What a refund on its way holds of a
     * credit it names is not counted in the credit (PAY-41).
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
        $spendable = $this->spendable(clone $credits);
        $awaiting = (clone $credits)->where('awaiting_decision', true)->whereNotIn('id', CreditRelease::query()->select('credit_id'));
        $given = (int) (clone $spendable)->sum('amount');
        $held = (int) (clone $awaiting)->sum('amount') - (int) RefundCredit::query()->whereIn('credit_id', (clone $awaiting)->select('id'))->sum('amount');
        $used = (int) PaymentAllocation::query()->whereIn('credit_id', (clone $credits)->select('id'))->sum('amount');
        $takenBack = (int) RefundCredit::query()->whereIn('credit_id', (clone $spendable)->select('id'))->sum('amount');
        $paidOut = (int) CreditPayoutOrder::query()->where('payer_person_id', $payer->id)
            ->whereIn('id', CreditPayout::query()->select('credit_payout_order_id'))->sum('amount');
        $onItsWay = array_sum($this->underWay->creditsHeld(array_values(array_map(static fn (mixed $key): int => (int) $key, (clone $spendable)->pluck('id')->all()))));

        return new PayerBalance(new Money($owed, $currency), new Money($overdue, $currency), new Money($given - $used - $takenBack - $paidOut - $onItsWay, $currency), new Money($held, $currency));
    }

    /**
     * The credits of a payer that still have something to spend, the oldest first, each with what is left
     * of it: what it was, less what was spent of it and what refunds took back of it. A payout is taken
     * from the oldest first, as a spend is. A credit awaiting a decision is left out until it is released
     * (PAY-41). A credit an import brought is left out: it is spent on nothing and paid out to nobody until
     * the design says it may be (MIG-2, PAY-41). What a refund on its way holds of a credit it names, as the
     * refund of a move down made now holds the credit the change left, is left out of that credit, and a
     * payout is never taken from it (PAY-41); the writer that records that refund asks to keep it.
     *
     * @param  Person  $payer  The payer.
     * @param  bool  $keepHeld  Whether what refunds on their way hold is counted as left, as only the
     *                          recording of such a refund asks.
     * @return list<array{credit: Credit, left: int}>
     */
    public function creditsToSpend(Person $payer, bool $keepHeld = false): array
    {
        $credits = array_values($this->spendable(Credit::query()->where('payer_person_id', $payer->id))->where('brought_by_import', false)->orderBy('id')->get()->all());
        $keys = array_map(static fn (Credit $credit): int => $credit->id, $credits);
        $used = PaymentAllocation::query()->whereIn('credit_id', $keys)
            ->selectRaw('credit_id, sum(amount) as used')->groupBy('credit_id')->pluck('used', 'credit_id')->all();
        $taken = $this->takenBack($keys);
        $held = $this->underWay->creditsHeld($keys);
        $paidOut = (int) CreditPayoutOrder::query()->where('payer_person_id', $payer->id)
            ->whereIn('id', CreditPayout::query()->select('credit_payout_order_id'))->sum('amount');
        $left = [];
        foreach ($credits as $credit) {
            $remaining = $credit->amount - (int) ($used[$credit->id] ?? 0) - ($taken[$credit->id] ?? 0);
            $holding = min(max(0, $remaining), $held[$credit->id] ?? 0);
            $remaining -= $holding;
            $fromPayouts = min($remaining, $paidOut);
            $paidOut -= $fromPayouts;
            $remaining -= $fromPayouts;
            $remaining += $keepHeld ? $holding : 0;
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
     * The next lines of some types that still owe something, in the order of their keys, of invoices raised
     * here and not brought by an import: what the void of ended terms walks through in batches (D269).
     *
     * @param  list<InvoiceLineType>  $types  The types of line.
     * @param  int  $afterKey  The row key to start after; 0 for the first.
     * @param  int  $limit  How many at most.
     * @return list<InvoiceLine>
     */
    public function owingLinesAfter(array $types, int $afterKey, int $limit): array
    {
        $keys = $this->database->table('invoice_lines')->select('invoice_lines.id')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->where('invoices.brought_by_import', false)
            ->whereIn('invoice_lines.type', array_map(static fn (InvoiceLineType $type): string => $type->value, $types))
            ->where('invoice_lines.amount', '>', 0)->where('invoice_lines.id', '>', $afterKey);
        $owing = $this->database->table($this->lineFigures($keys), 'f')->where('f.owed', '>', 0)->orderBy('f.id')->limit($limit)->pluck('f.id')->all();

        return array_values(InvoiceLine::query()->whereIn('id', $owing)->orderBy('id')->get()->all());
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
     * and what its refunds gave back, in six statements however many there are.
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
        $refunds = array_values(Refund::query()->whereIn('payment_id', $keys)->get(['id', 'payment_id'])->all());
        $totals = $this->refundTotals(array_map(static fn (Refund $refund): int => $refund->id, $refunds));
        $refunded = [];
        foreach ($refunds as $refund) {
            $refunded[$refund->payment_id] = ($refunded[$refund->payment_id] ?? 0) + ($totals[$refund->id] ?? 0);
        }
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
     * A line stands at its total with tax less what voids took off it. What a later line that names it gave
     * back of it, as the credit line of a change of plan gives back the unused days of a term, is `credited`:
     * each such line's total with tax, less its own voids, added up; it changes neither what is owed nor
     * whether the line is paid in full, and the line stands at that much less ({@see LineFigures::standing()}).
     * What was paid of it is what was
     * allocated to it, by payments, credits and the invoice's lines that give back, less what voids gave
     * back of that as credit. What is owed is what it stands at, less what was waived, less what was
     * paid, and never below nothing. A line is void when voids took the whole of it: a void of part, with
     * the rest waived or not, leaves it standing. A line that gives back is void too once voids took the
     * whole of what it gives, which only a void of its whole invoice writes ({@see Ledger::voidWhole()}).
     * It is paid in full when nothing is owed of it and it is not void: paid, waived, or priced at nothing.
     * A line that gives back is never paid in full, and owes nothing.
     *
     * Each row has `id`, `invoice_id`, `total`, `tax`, `voided`, `waived`, `paid`, `refunded`, `credited`,
     * `charged`, `owed`, and `paid_in_full` and `void` as 1 or 0.
     *
     * At a moment, each row is read only where it was made by then: the line itself, its taxes, its voids
     * and amounts waived, what paid it, what refunds gave back of it and what voids gave back as credit.
     *
     * @param  list<int>|QueryBuilder|null  $lineKeys  The lines to work out, by row key or as a query of
     *                                                 their keys; every line when null.
     * @param  ?\DateTimeImmutable  $at  The moment the rows are read at; null for every row on file.
     */
    private function lineFigures(array|QueryBuilder|null $lineKeys = null, ?\DateTimeImmutable $at = null): QueryBuilder
    {
        $madeBy = $at?->format('Y-m-d H:i:s.uP');
        $kept = static function (QueryBuilder $query, string $key) use ($lineKeys, $madeBy): QueryBuilder {
            $query = $lineKeys === null ? $query : $query->whereIn($key, $lineKeys);
            $made = str_contains($key, '.') ? substr($key, 0, (int) strpos($key, '.')).'.created_at' : 'created_at';

            return $madeBy === null ? $query : $query->where($made, '<=', $madeBy);
        };
        $summed = fn (string $table): QueryBuilder => $kept($this->database->table($table), 'invoice_line_id')
            ->selectRaw('invoice_line_id as line_id, sum(amount) as amount')->groupBy('invoice_line_id');
        $givenBack = $kept($this->database->table('credits'), 'given_back_of_line_id')->whereNotNull('given_back_of_line_id')
            ->selectRaw('given_back_of_line_id as line_id, sum(amount) as amount')->groupBy('given_back_of_line_id');
        $adjusted = $kept($this->database->table('invoice_adjustments'), 'invoice_line_id')
            ->selectRaw("invoice_line_id as line_id, sum(case when type = 'void' then amount else 0 end) as voided, sum(case when type = 'waive' then amount else 0 end) as waived")
            ->groupBy('invoice_line_id');
        $madeThen = static fn (QueryBuilder $query): QueryBuilder => $madeBy === null ? $query : $query->where('created_at', '<=', $madeBy);
        // What the later lines that name a line gave back of it, with their taxes, each less its own voids,
        // all as they stood at the moment.
        $credited = $kept($this->database->table('invoice_lines as c'), 'c.gives_back_of_line_id')->whereNotNull('c.gives_back_of_line_id')
            ->leftJoinSub($madeThen($this->database->table('invoice_line_taxes'))->selectRaw('invoice_line_id as line_id, sum(amount) as amount')->groupBy('invoice_line_id'), 'ct', 'ct.line_id', '=', 'c.id')
            ->leftJoinSub($madeThen($this->database->table('invoice_adjustments')->where('type', LedgerAdjustmentType::Void->value))->selectRaw('invoice_line_id as line_id, sum(amount) as amount')->groupBy('invoice_line_id'), 'cv', 'cv.line_id', '=', 'c.id')
            ->selectRaw('c.gives_back_of_line_id as line_id, sum(greatest(0, -(c.amount + coalesce(ct.amount, 0)) - coalesce(cv.amount, 0))) as amount')->groupBy('c.gives_back_of_line_id');
        $sums = $kept($this->database->table('invoice_lines as l'), 'l.id')
            ->leftJoinSub($summed('invoice_line_taxes'), 't', 't.line_id', '=', 'l.id')
            ->leftJoinSub($adjusted, 'a', 'a.line_id', '=', 'l.id')
            ->leftJoinSub($summed('payment_allocations'), 'p', 'p.line_id', '=', 'l.id')
            ->leftJoinSub($summed('refund_lines'), 'r', 'r.line_id', '=', 'l.id')
            ->leftJoinSub($givenBack, 'g', 'g.line_id', '=', 'l.id')
            ->leftJoinSub($credited, 'cr', 'cr.line_id', '=', 'l.id')
            ->selectRaw('l.id, l.invoice_id, l.amount + coalesce(t.amount, 0) as total, coalesce(t.amount, 0) as tax, coalesce(a.voided, 0) as voided, coalesce(a.waived, 0) as waived, coalesce(p.amount, 0) - coalesce(g.amount, 0) as paid, coalesce(r.amount, 0) as refunded, coalesce(cr.amount, 0) as credited');
        $judged = $this->database->table($sums, 's')->selectRaw(
            's.*, case when s.total < 0 then 0 else greatest(0, s.total - s.voided - s.waived) end as charged, '
            .'case when s.total < 0 then 0 else greatest(0, greatest(0, s.total - s.voided) - s.waived - s.paid) end as owed, '
            .'case when s.voided > 0 and s.voided >= abs(s.total) then 1 else 0 end as void'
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
     * Keep a query of credits to those the payer may spend: not marked as awaiting a decision, or released.
     *
     * @param  Builder<Credit>  $credits  A query of credits.
     * @return Builder<Credit>
     */
    private function spendable(Builder $credits): Builder
    {
        return $credits->where(static fn (Builder $query): Builder => $query->where('awaiting_decision', false)->orWhereIn('id', CreditRelease::query()->select('credit_id')));
    }

    /**
     * The currency the organization charges in.
     */
    public function currency(): string
    {
        return $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
    }
}
