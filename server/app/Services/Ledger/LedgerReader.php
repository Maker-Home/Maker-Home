<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Ledger\CreditHolds;
use App\Contracts\Ledger\RefundsUnderWay;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Http\Resources\Reference;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\CreditVoid;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\PaymentVoid;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\PaymentReports\Dispute;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Imports\MoneyImport;
use App\Services\Memberships\MembershipDays;
use App\Services\PaymentReports\RefundHolds;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Ledger\FiguresQuery;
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
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Reads the ledger (PAY-5, PAY-13, PAY-32, P6): what a line and an invoice come to, what a
 * payer owes and has in credit, the open lines for a thing, a payment with what it paid, and the lists.
 * Nothing it answers is stored: each figure is added up from the rows when it is asked, and a list kept to
 * one state is filtered by the same sums worked out in the query.
 *
 * What a line comes to, whether it is paid in full or void, and where an invoice stands are decided in one
 * place, {@see FiguresQuery::lineFigures()}, which every figure and every list reads through. A refund gives money back
 * and leaves what is owed unchanged. A payer owes the sum of what is owed on their lines; their credit
 * is their credits, but those awaiting a decision, less each use of them and what refunds took back of
 * them. A credit awaits a decision while it is marked so and has no release, less what refunds took of it.
 * A voided payment pays nothing: what it allocated stays on file and counts for nothing, and the credit it
 * left reads void with it.
 */
final readonly class LedgerReader
{
    /** The import's key for an invoice it brought, as {@see MoneyImport::invoiceKey()} makes it: the public id of the source's plugin record first. */
    private const string IMPORTED_INVOICE_KEY = '/^import:([^:]+):invoice:/';

    /**
     * @param  ConnectionResolverInterface  $connections  The database the rows are in. Its default connection is asked at each call.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @param  CursorPager  $pager  Pages the lists and seals their cursors.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  RefundsUnderWay  $underWay  What refunds on their way hold of a credit they name.
     * @param  PayerLegalNames  $legalNames  The payer's legal name an invoice or a payment keeps.
     * @param  CreditHolds  $holds  What the purchases open now hold of a payer's credit.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MembershipDays $days,
        private CursorPager $pager,
        private SettingsReader $settings,
        private RefundsUnderWay $underWay,
        private PayerLegalNames $legalNames,
        private CreditHolds $holds,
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
     * Who pays an invoice now ({@see Invoice::presentPayerKey()}), read under a shared lock of the row of
     * the household whose payer pays it, so a change of the household's payer and a write that relies on
     * who pays it never overlap: one waits for the other to end. Called inside the write's transaction.
     *
     * @param  Invoice  $invoice  The invoice.
     */
    public function lockedPayerKey(Invoice $invoice): int
    {
        $household = Invoice::query()->whereKey($invoice->id)->selectRaw(PresentPayer::householdOfInvoice().' as household_id')->value('household_id');
        if (is_numeric($household)) {
            Household::query()->whereKey((int) $household)->sharedLock()->first();
        }

        return $invoice->presentPayerKey();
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
        return $this->paymentsByReference([$reference])[$reference] ?? null;
    }

    /**
     * The payments of some references, as {@see paymentByReference()} reads one, in one statement: a
     * reference names one payment at most.
     *
     * @param  list<string>  $references  The references.
     * @return array<string, Payment> By reference; one with no payment is left out.
     */
    public function paymentsByReference(array $references): array
    {
        if ($references === []) {
            return [];
        }
        $payments = [];
        foreach (Payment::query()->whereIn('reference', array_values(array_unique($references)))->get() as $payment) {
            $payments[$payment->reference] = $payment;
        }

        return $payments;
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
        return $this->payoutsOf([$order])[$order->id] ?? null;
    }

    /**
     * The confirmation of each of some orders to pay credit out, read in one statement.
     *
     * @param  list<CreditPayoutOrder>  $orders  The orders.
     * @return array<int, CreditPayout> By the order's row key; one not confirmed is left out.
     */
    public function payoutsOf(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $payouts = [];
        foreach (CreditPayout::query()->whereIn('credit_payout_order_id', array_map(static fn (CreditPayoutOrder $order): int => $order->id, $orders))->orderBy('id')->get() as $payout) {
            $payouts[$payout->credit_payout_order_id] ??= $payout;
        }

        return $payouts;
    }

    /**
     * The person an order pays credit out to; null where they are not on file.
     *
     * @param  CreditPayoutOrder  $order  The order.
     */
    public function payerOf(CreditPayoutOrder $order): ?Person
    {
        return $this->payersOf([$order])[$order->id] ?? null;
    }

    /**
     * The person each of some orders pays credit out to, read in one statement.
     *
     * @param  list<CreditPayoutOrder>  $orders  The orders.
     * @return array<int, Person> By the order's row key; one whose person is not on file is left out.
     */
    public function payersOf(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (CreditPayoutOrder $order): int => $order->payer_person_id, $orders))))->get()->keyBy('id');
        $payers = [];
        foreach ($orders as $order) {
            $payer = $people->get($order->payer_person_id);
            if ($payer instanceof Person) {
                $payers[$order->id] = $payer;
            }
        }

        return $payers;
    }

    /**
     * The public id of a person, by row key; null for none.
     *
     * @param  ?int  $personKey  The person's row key.
     */
    public function personId(?int $personKey): ?PublicId
    {
        return $personKey === null ? null : ($this->personIds([$personKey])[$personKey] ?? null);
    }

    /**
     * The public ids of some people, by row key, read in one statement.
     *
     * @param  list<?int>  $personKeys  The people's row keys; a null among them is passed over.
     * @return array<int, PublicId> By the person's row key; one not on file is left out.
     */
    public function personIds(array $personKeys): array
    {
        $keys = array_values(array_unique(array_filter($personKeys, static fn (?int $key): bool => $key !== null)));
        if ($keys === []) {
            return [];
        }
        $ids = [];
        foreach (Person::query()->whereKey($keys)->get() as $person) {
            $ids[$person->id] = $person->publicId();
        }

        return $ids;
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
     * What each line comes to now, or at a moment, as {@see FiguresQuery::lineFigures()} decides it: at a moment, from
     * the rows on file by then alone (REP-2), so a report for a past day reads what was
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
        foreach (FiguresQuery::lineFigures($this->connections->connection(), $lineKeys, $at)->get() as $row) {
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
                (int) $row->received,
            );
        }

        return $figures;
    }

    /**
     * When each line came to owe nothing (PAY-31, REP-2): the moment of the ledger write
     * that left it owing nothing for good, after the last moment it owed something, as
     * {@see FiguresQuery::owedSteps()} reads what it owed after each write. Null for a line that owes now.
     * Read for every line in one statement.
     *
     * @param  list<int>  $lineKeys  The lines' row keys.
     * @return array<int, ?CarbonImmutable> By row key, for each line asked.
     */
    public function settledAt(array $lineKeys): array
    {
        if ($lineKeys === []) {
            return [];
        }
        $lastOwing = $this->connections->connection()->table(FiguresQuery::owedSteps($this->connections->connection(), $lineKeys), 'o')
            ->selectRaw('o.line_id, max(o.at) filter (where o.owed > 0) as last_owing')->groupBy('o.line_id');
        $rows = $this->connections->connection()->table(FiguresQuery::owedSteps($this->connections->connection(), $lineKeys), 'j')
            ->joinSub($lastOwing, 'lo', 'lo.line_id', '=', 'j.line_id')
            ->where('j.owed', '=', 0)
            ->whereRaw('(lo.last_owing is null or j.at > lo.last_owing)')
            ->groupBy('j.line_id')
            ->selectRaw('j.line_id, min(j.at) as settled_at')
            ->get();
        $settled = array_fill_keys($lineKeys, null);
        foreach ($rows as $row) {
            $settled[(int) $row->line_id] = CarbonImmutable::parse((string) $row->settled_at)->utc();
        }

        return $settled;
    }

    /**
     * What each of some lines owed, each at a moment of its own (REP-2), as
     * {@see FiguresQuery::owedSteps()} reads it: what it owed after the last write made by that moment;
     * nothing for a line not made by then. Read for every pair asked in one statement.
     *
     * @param  list<array{0: int, 1: \DateTimeImmutable}>  $asked  Each line's row key with its moment.
     * @return list<int> What each owed, in minor units, in the order asked.
     */
    public function owedAtEach(array $asked): array
    {
        if ($asked === []) {
            return [];
        }
        $lineKeys = array_values(array_unique(array_map(static fn (array $pair): int => $pair[0], $asked)));
        $values = [];
        $bindings = [];
        foreach ($asked as $position => [$lineKey, $at]) {
            $values[] = '(?::integer, ?::bigint, ?::timestamptz)';
            array_push($bindings, $position, $lineKey, $at->format('Y-m-d H:i:s.uP'));
        }
        $latest = $this->connections->connection()->table(FiguresQuery::owedSteps($this->connections->connection(), $lineKeys), 's')
            ->whereColumn('s.line_id', '=', 'a.line_id')->whereColumn('s.at', '<=', 'a.at')
            ->orderByDesc('s.at')->limit(1)->select('s.owed');
        $owed = array_fill(0, count($asked), 0);
        $pairs = static fn (QueryBuilder $query): QueryBuilder => $query->fromRaw('(values '.implode(', ', $values).') as v(position, line_id, at)', $bindings);
        foreach ($this->connections->connection()->table($pairs, 'a')->leftJoinLateral($latest, 'latest')->selectRaw('a.position, coalesce(latest.owed, 0) as owed')->get() as $row) {
            $owed[(int) $row->position] = (int) $row->owed;
        }

        return array_values($owed);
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
     * back (PAY-7, PAY-10, PAY-42, P6): voids alone, or voids and refunds together, returned
     * everything that paid them, so nothing paid stays on them. A line given back by refunds alone is left
     * out, since whether that moves the paid-through day back is the refund's own answer (PAY-10). A line
     * voided before it was ever paid in full is left out, since it never paid for anything. Each comes with
     * the moment the last void or refund of it was written. Worked out from the rows each time it is asked.
     *
     * A line that is not void now was paid in full at some time exactly when it is paid in full now, since
     * nothing raises what a line owes once it is lower. A line void now was paid in full before the void that
     * made it void when what was allocated to it, what was waived of it and its earlier voids cover its total.
     * What a voided payment allocated counts for nothing; what credit or a line that gives back allocated has
     * no payment and counts as paid.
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
        $allocated = PaymentAllocation::query()->whereIn('invoice_line_id', $keys)
            ->whereNotExists(static fn (QueryBuilder $voids): QueryBuilder => $voids->selectRaw('1')->from('payment_voids')->whereColumn('payment_voids.payment_id', 'payment_allocations.payment_id'))
            ->selectRaw('invoice_line_id, sum(amount) as amount')->groupBy('invoice_line_id')->pluck('amount', 'invoice_line_id')->all();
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
     * An invoice with its lines, what each comes to and what each payment paid of it, as
     * {@see views()} reads it.
     *
     * @param  Invoice  $invoice  The invoice.
     *
     * @throws \LogicException When its payer or the person it was raised for is not on file, which neither ever leaves.
     */
    public function view(Invoice $invoice): InvoiceView
    {
        return $this->views([$invoice])[$invoice->id];
    }

    /**
     * Each of some invoices with its lines, what each comes to and what each payment paid of it: what it
     * allocated to the invoice's lines, less what voids of them gave back of it as credit, so the shares add
     * up to what the invoice answers as paid by payments. Its payer is the person it belongs to now
     * ({@see PresentPayer::whoseInvoice()}); the person it was raised for, and the legal name it keeps of
     * them, are read beside. Each fact is read once for them all, so a page of invoices costs what one does.
     *
     * @param  list<Invoice>  $invoices  The invoices.
     * @return array<int, InvoiceView> By the invoice's row key.
     *
     * @throws \LogicException When a payer or a person an invoice was raised for is not on file, which neither ever leaves.
     */
    public function views(array $invoices): array
    {
        if ($invoices === []) {
            return [];
        }
        $invoiceKeys = array_map(static fn (Invoice $invoice): int => $invoice->id, $invoices);
        $linesOf = [];
        foreach (InvoiceLine::query()->whereIn('invoice_id', $invoiceKeys)->orderBy('position')->get() as $line) {
            $linesOf[$line->invoice_id][] = $line;
        }
        $keys = array_merge(...array_map(static fn (array $lines): array => array_map(static fn (InvoiceLine $line): int => $line->id, $lines), array_values($linesOf)));
        $figured = FiguresQuery::invoiceFigures($this->connections->connection(), $keys)->whereIn('invoices.id', $invoiceKeys)
            ->addSelect('invoices.id')->selectRaw(PresentPayer::whoseInvoice('figures.owed').' as whose')->get()->keyBy('id');
        $personKeys = [
            ...array_map(static fn (object $row): int => (int) $row->whose, $figured->all()),
            ...array_map(static fn (Invoice $invoice): int => $invoice->payer_person_id, $invoices),
            ...array_filter(array_map(static fn (Invoice $invoice): ?int => $invoice->raised_by_person_id, $invoices)),
        ];
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id');
        $figures = $this->figures($keys);
        $changes = $this->byLine(InvoiceLinePriceChange::query()->whereIn('invoice_line_id', $keys)->orderBy('position')->get()->all());
        $taxes = $this->byLine(InvoiceLineTax::query()->whereIn('invoice_line_id', $keys)->orderBy('position')->get()->all());
        $adjustments = $this->byLine(InvoiceAdjustment::query()->whereIn('invoice_line_id', $keys)->orderBy('id')->get()->all());
        $lineInvoice = [];
        foreach ($linesOf as $invoiceKey => $lines) {
            foreach ($lines as $line) {
                $lineInvoice[$line->id] = $invoiceKey;
            }
        }
        $allocated = [];
        foreach (PaymentAllocation::query()->whereIn('invoice_line_id', $keys)->whereNotNull('payment_id')->whereNotIn('payment_id', PaymentVoid::query()->select('payment_id'))
            ->selectRaw('invoice_line_id, payment_id, sum(amount) as paid')->groupBy('invoice_line_id', 'payment_id')->get() as $row) {
            $invoiceKey = $lineInvoice[(int) $row->getAttribute('invoice_line_id')];
            $paymentKey = (int) $row->getAttribute('payment_id');
            $allocated[$invoiceKey][$paymentKey] = ($allocated[$invoiceKey][$paymentKey] ?? 0) + (int) $row->getAttribute('paid');
        }
        $givenBack = [];
        foreach (Credit::query()->whereIn('given_back_of_line_id', $keys)->whereNotNull('from_payment_id')
            ->selectRaw('given_back_of_line_id, from_payment_id, sum(amount) as amount')->groupBy('given_back_of_line_id', 'from_payment_id')->get() as $row) {
            $invoiceKey = $lineInvoice[(int) $row->getAttribute('given_back_of_line_id')];
            $paymentKey = (int) $row->getAttribute('from_payment_id');
            $givenBack[$invoiceKey][$paymentKey] = ($givenBack[$invoiceKey][$paymentKey] ?? 0) + (int) $row->getAttribute('amount');
        }
        $payments = Payment::query()->whereIn('id', array_values(array_unique(array_merge([], ...array_map(array_keys(...), array_values($allocated))))))->get()->keyBy('id');
        $keyIds = [];
        foreach (IntegrationKey::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (Invoice $invoice): ?int => $invoice->raised_by_integration_key_id, $invoices)))))->get() as $key) {
            $keyIds[$key->id] = Reference::of($key);
        }
        $today = $this->days->today();

        $views = [];
        foreach ($invoices as $invoice) {
            $row = $figured->get($invoice->id);
            $payer = $row === null ? null : $people->get((int) $row->whose);
            if ($row === null || ! $payer instanceof Person) {
                throw new \LogicException('An invoice\'s payer is always on file.');
            }
            $lineViews = [];
            foreach ($linesOf[$invoice->id] ?? [] as $line) {
                $lineViews[] = new LineView($line, $changes[$line->id] ?? [], $taxes[$line->id] ?? [], $adjustments[$line->id] ?? [], $figures[$line->id]);
            }
            $paidBy = $allocated[$invoice->id] ?? [];
            ksort($paidBy);
            $shares = [];
            foreach ($paidBy as $paymentKey => $paid) {
                $payment = $payments->get($paymentKey);
                if ($payment instanceof Payment) {
                    $shares[] = new PaidShare($payment, $paid - ($givenBack[$invoice->id][$paymentKey] ?? 0));
                }
            }
            $raisedBy = $invoice->raised_by_person_id === null ? null : $people->get($invoice->raised_by_person_id);
            $raisedFor = $people->get($invoice->payer_person_id);
            if (! $raisedFor instanceof Person) {
                throw new \LogicException('The person an invoice was raised for is always on file.');
            }
            $views[$invoice->id] = new InvoiceView(
                $invoice,
                $payer,
                $raisedFor,
                $this->legalNames->of($invoice, $raisedFor),
                $lineViews,
                $shares,
                LedgerInvoiceState::from((string) $row->state),
                $today,
                $raisedBy instanceof Person ? $raisedBy : null,
                $invoice->raised_by_integration_key_id === null ? null : ($keyIds[$invoice->raised_by_integration_key_id] ?? null),
            );
        }

        return $views;
    }

    /**
     * A payment with each line it paid, each refund of it and what it left as credit, as
     * {@see paymentViews()} reads it.
     *
     * @param  Payment  $payment  The payment.
     *
     * @throws \LogicException When its payer is not on file, which a payer never leaves.
     */
    public function paymentView(Payment $payment): PaymentView
    {
        return $this->paymentViews([$payment])[$payment->id];
    }

    /**
     * Each of some payments with each line it paid, each refund of it and what it left as credit: each
     * line's share is what it allocated to the line in all, in the order it first paid it, less once what a
     * void of the line gave back of it as credit, as a refund reads it ({@see PaidOfLines}), and what it
     * left as credit is what it paid beyond what was owed and what voids gave back of it. Each fact is read
     * once for them all, so a page of payments costs what one does.
     *
     * @param  list<Payment>  $payments  The payments.
     * @return array<int, PaymentView> By the payment's row key.
     *
     * @throws \LogicException When a payer is not on file, which a payer never leaves.
     */
    public function paymentViews(array $payments): array
    {
        if ($payments === []) {
            return [];
        }
        $paymentKeys = array_map(static fn (Payment $payment): int => $payment->id, $payments);
        $payers = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Payment $payment): int => $payment->payer_person_id, $payments))))->get()->keyBy('id');
        $voids = PaymentVoid::query()->whereIn('payment_id', $paymentKeys)->get()->keyBy('payment_id');
        $allocations = [];
        // A voided payment pays nothing, so it paid no line.
        foreach (PaymentAllocation::query()->whereIn('payment_id', $paymentKeys)->whereNotIn('payment_id', $voids->keys()->all())->orderBy('id')->get() as $allocation) {
            $allocations[(int) $allocation->payment_id][] = $allocation;
        }
        $lineKeys = array_values(array_unique(array_merge([], ...array_map(static fn (array $of): array => array_map(static fn (PaymentAllocation $allocation): int => $allocation->invoice_line_id, $of), array_values($allocations)))));
        $lines = InvoiceLine::query()->whereIn('id', $lineKeys)->get()->keyBy('id');
        $invoices = Invoice::query()->whereIn('id', $lines->pluck('invoice_id')->unique()->values()->all())->get()->keyBy('id');
        $taxes = $this->byLine(InvoiceLineTax::query()->whereIn('invoice_line_id', $lineKeys)->orderBy('position')->get()->all());
        $givenBack = [];
        foreach (Credit::query()->whereIn('from_payment_id', $paymentKeys)->whereNotNull('given_back_of_line_id')
            ->selectRaw('from_payment_id, given_back_of_line_id, sum(amount) as amount')->groupBy('from_payment_id', 'given_back_of_line_id')->get() as $row) {
            $givenBack[(int) $row->getAttribute('from_payment_id')][(int) $row->getAttribute('given_back_of_line_id')] = (int) $row->getAttribute('amount');
        }
        $ofLines = PaidOfLines::of(
            array_merge([], ...array_map(static fn (array $of): array => array_map(static fn (PaymentAllocation $allocation): array => ['payment' => (int) $allocation->payment_id, 'line' => $allocation->invoice_line_id, 'amount' => $allocation->amount], $of), array_values($allocations))),
            $givenBack,
        );
        $refundsOf = [];
        foreach (Refund::query()->whereIn('payment_id', $paymentKeys)->orderBy('id')->get() as $refund) {
            $refundsOf[$refund->payment_id][] = $refund;
        }
        $refundRows = array_merge([], ...array_values($refundsOf));
        $totals = $this->refundTotals(array_map(static fn (Refund $refund): int => $refund->id, $refundRows));
        $disputes = Dispute::query()->whereIn('id', array_values(array_unique(array_filter(array_map(static fn (Refund $refund): ?int => $refund->dispute_id, $refundRows)))))->get()->keyBy('id');
        $creditsOf = $this->creditsOfEach($payments);
        $takenBack = $this->takenBack(array_merge([], ...array_map(static fn (array $credits): array => array_map(static fn (array $credit): int => $credit['credit']->id, $credits), array_values($creditsOf))));

        $views = [];
        foreach ($payments as $payment) {
            $payer = $payers->get($payment->payer_person_id);
            if (! $payer instanceof Person) {
                throw new \LogicException('A payment\'s payer is always on file.');
            }
            $paid = [];
            foreach ($ofLines[$payment->id] ?? [] as $lineKey => $amount) {
                $line = $lines->get($lineKey);
                $invoice = $line instanceof InvoiceLine ? $invoices->get($line->invoice_id) : null;
                if ($line instanceof InvoiceLine && $invoice instanceof Invoice) {
                    $paid[] = new PaidLineShare($line, $invoice, $taxes[$line->id] ?? [], $amount);
                }
            }
            $refunds = array_map(static fn (Refund $refund): array => ['refund' => $refund, 'amount' => $totals[$refund->id] ?? 0, 'disputeId' => $refund->dispute_id === null ? null : $disputes->get($refund->dispute_id)?->publicId()], $refundsOf[$payment->id] ?? []);
            $credits = $creditsOf[$payment->id] ?? [];
            $taken = array_sum(array_map(static fn (array $credit): int => $takenBack[$credit['credit']->id] ?? 0, $credits));
            $awaiting = array_sum(array_map(static fn (array $credit): int => $credit['awaiting'] ? $credit['left'] : 0, $credits));
            $leftOver = null;
            foreach ($credits as ['credit' => $credit]) {
                if ($credit->given_back_of_line_id === null) {
                    $leftOver = $credit;

                    break;
                }
            }
            $void = $voids->get($payment->id);
            $views[$payment->id] = new PaymentView($payment, $payer, $this->legalNames->of($payment, $payer), $paid, $refunds, $leftOver, array_sum($givenBack[$payment->id] ?? []), $taken, $awaiting, $void instanceof PaymentVoid ? $void : null);
        }

        return $views;
    }

    /**
     * The credits a payment left, the oldest first, as {@see creditsOfEach()} reads them.
     *
     * @param  Payment  $payment  The payment.
     * @return list<array{credit: Credit, left: int, awaiting: bool}>
     */
    public function creditsOf(Payment $payment): array
    {
        return $this->creditsOfEach([$payment])[$payment->id] ?? [];
    }

    /**
     * The credits each of some payments left, the oldest first: what it paid beyond what was owed, what
     * voids of the lines it paid gave back of it, or the whole of it where it could not be applied. Each
     * comes with what is left of it and whether it awaits a decision. One that awaits is left all it was,
     * less what refunds took of it; any other is left what is left of it to spend ({@see creditsToSpend()}),
     * what purchases open now hold of it counted as left. Read once for them all.
     *
     * @param  list<Payment>  $payments  The payments.
     * @return array<int, list<array{credit: Credit, left: int, awaiting: bool}>> By the payment's row key; a payment that left none is left out.
     */
    public function creditsOfEach(array $payments): array
    {
        if ($payments === []) {
            return [];
        }
        $credits = array_values(Credit::query()->whereIn('from_payment_id', array_map(static fn (Payment $payment): int => $payment->id, $payments))->orderBy('id')->get()->all());
        if ($credits === []) {
            return [];
        }
        $keys = array_map(static fn (Credit $credit): int => $credit->id, $credits);
        $released = array_flip(array_map(static fn (mixed $key): int => (int) $key, CreditRelease::query()->whereIn('credit_id', $keys)->pluck('credit_id')->all()));
        $taken = $this->takenBack($keys);
        $payers = array_values(array_map(static fn (mixed $key): int => (int) $key, Person::query()->whereKey(array_values(array_unique(array_map(static fn (Credit $credit): int => $credit->payer_person_id, $credits))))->pluck('id')->all()));
        $spendable = [];
        // What purchases hold is still the payment's credit: a refund of it takes it back as it is.
        foreach ($this->leftToSpendOfEach(array_fill_keys($payers, 0), false) as $left) {
            foreach ($left as ['credit' => $credit, 'left' => $amount]) {
                $spendable[$credit->id] = $amount;
            }
        }
        $answer = [];
        foreach ($credits as $credit) {
            $awaiting = $credit->awaiting_decision && ! isset($released[$credit->id]);
            $left = $awaiting ? max(0, $credit->amount - ($taken[$credit->id] ?? 0)) : ($spendable[$credit->id] ?? 0);
            $answer[(int) $credit->from_payment_id][] = ['credit' => $credit, 'left' => $left, 'awaiting' => $awaiting && $left > 0];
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
     * The payments whose credit awaits a decision now, the oldest first (PAY-24, PAY-41,
     * QUE-3): a credit marked so, with no release, of which refunds have not taken the whole, and of which
     * refunds under way do not hold all that is left. A payment whose refund is on its way waits for that
     * refund, and is the treasurer's again only where it fails. Nothing is stored to say a payment awaits: it
     * is worked out from the rows when asked, in one statement.
     *
     * @return Builder<Payment>
     */
    public function paymentsAwaitingDecision(): Builder
    {
        $underWay = RefundHolds::underWay();
        $awaiting = Credit::query()->select('from_payment_id')->whereNotNull('from_payment_id')->where('awaiting_decision', true)
            ->whereNotIn('id', CreditRelease::query()->select('credit_id'))
            ->whereRaw('credits.amount > coalesce((select sum(rc.amount) from refund_credits rc where rc.credit_id = credits.id), 0)'
                .' + coalesce((select sum(ro.credit_amount) from refund_orders ro where ro.payment_id = credits.from_payment_id and ro.credit_id is null and ro.state in ('.implode(', ', array_fill(0, count($underWay), '?')).')), 0)', $underWay);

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
     * What refunds took back of each of some credits, by the credit's row key, and the whole of each credit a void
     * took back (PAY-77) or that a voided payment left (PAY-5).
     *
     * @param  list<int>  $creditKeys  The credits' row keys.
     * @return array<int, int> In minor units; a credit nothing took anything of is left out.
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
        foreach (Credit::query()->whereIn('id', $creditKeys)->where(static fn (Builder $voided): Builder => $voided->whereIn('id', CreditVoid::query()->select('credit_id'))
            ->orWhereIn('from_payment_id', PaymentVoid::query()->select('payment_id')))->get(['id', 'amount']) as $voided) {
            $taken[$voided->id] = ($taken[$voided->id] ?? 0) + $voided->amount;
        }

        return $taken;
    }

    /**
     * What each of some refunds gave back in all, by the refund's row key: what it gave back of lines, what
     * it took back of credit, and what neither could take: what a payment's answer adds up as `refunded`.
     * In three statements however many there are.
     *
     * @param  list<int>  $refundKeys  The refunds' row keys.
     * @return array<int, int> In minor units.
     */
    public function refundTotals(array $refundKeys): array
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
        $owed = new Money(0, $currency);
        $overdue = new Money(0, $currency);
        $candidates = $this->owedCandidates($payer);
        $lines = $this->connections->connection()->table('invoice_lines')->select('invoice_lines.id')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')
            ->whereIn('invoice_lines.invoice_id', $candidates)->whereRaw(PresentPayer::ofInvoice().' = ?', [$payer->id]);
        foreach (FiguresQuery::invoiceFigures($this->connections->connection(), $lines)
            ->whereIn('invoices.id', $candidates)->whereRaw(PresentPayer::ofInvoice().' = ?', [$payer->id])->get() as $row) {
            $owing = new Money((int) $row->owed, $currency);
            $owed = $owed->plus($owing);
            if ((string) $row->due_on < $today) {
                $overdue = $overdue->plus($owing);
            }
        }
        $credits = Credit::query()->where('payer_person_id', $payer->id);
        $spendable = $this->spendable(clone $credits);
        $awaiting = (clone $credits)->where('awaiting_decision', true)->whereNotIn('id', CreditRelease::query()->select('credit_id'));
        $sum = static fn (int $sum): Money => new Money($sum, $currency);
        $given = $sum((int) (clone $spendable)->sum('amount'));
        $held = $sum((int) (clone $awaiting)->sum('amount'))->minus($sum((int) RefundCredit::query()->whereIn('credit_id', (clone $awaiting)->select('id'))->sum('amount')));
        $used = $sum((int) PaymentAllocation::query()->whereIn('credit_id', (clone $credits)->select('id'))->sum('amount'));
        $takenBack = $sum((int) RefundCredit::query()->whereIn('credit_id', (clone $spendable)->select('id'))->sum('amount'))
            ->plus($sum((int) (clone $spendable)->where(static fn (Builder $voided): Builder => $voided->whereIn('id', CreditVoid::query()->select('credit_id'))
                ->orWhereIn('from_payment_id', PaymentVoid::query()->select('payment_id')))->sum('amount')));
        $paidOut = $sum((int) CreditPayoutOrder::query()->where('payer_person_id', $payer->id)
            ->whereIn('id', CreditPayout::query()->select('credit_payout_order_id'))->sum('amount'));
        $onItsWay = $sum(array_sum($this->underWay->getCreditHeldByCredit(array_values(array_map(static fn (mixed $key): int => (int) $key, (clone $spendable)->pluck('id')->all())))));

        return new PayerBalance($owed, $overdue, $given->minus($used)->minus($takenBack)->minus($paidOut)->minus($onItsWay), $held);
    }

    /**
     * The credits of a payer that still have something to spend, the oldest first, each with what is left
     * of it: what it was, less what was spent of it and what refunds took back of it. A payout is taken
     * from the oldest first, as a spend is. A credit awaiting a decision is left out until it is released
     * (PAY-41); once released it is spent as any credit is. A credit an import brought is left out: it is
     * spent on nothing and paid out to nobody (MIG-2, PAY-41). What a refund
     * on its way holds of a credit it names, as the refund of a move down made now holds the credit the
     * change left, is left out of that credit, and a payout is never taken from it (PAY-41); the writer that
     * records that refund asks to keep it. What the purchases open now hold of the payer's credit
     * ({@see CreditHolds}) is left out after that, from the oldest credit first, so nothing else spends it or
     * pays it out while they are open; the purchase being placed asks that its own hold is not, and the
     * recording of a refund keeps every hold, since the money it records went back.
     *
     * @param  Person  $payer  The payer.
     * @param  bool  $keepHeld  Whether what refunds on their way hold, and what purchases hold, is counted as
     *                          left, as only the recording of such a refund asks.
     * @param  ?int  $exceptPurchaseKey  The row key of the purchase whose own hold is counted as left, as its
     *                                   placing spends it; null for none.
     * @return list<array{credit: Credit, left: int}>
     */
    public function creditsToSpend(Person $payer, bool $keepHeld = false, ?int $exceptPurchaseKey = null): array
    {
        return $this->leftToSpend($payer, $keepHeld, $keepHeld ? 0 : $this->holds->getHeld($payer->id, $exceptPurchaseKey));
    }

    /**
     * What is left to spend of each credit of some payers, by the credit's row key, as {@see creditsToSpend()}
     * works it out before what purchases open now hold: for a page that says whether a credit is still whole,
     * which the act that needs it asks again under the payer's lock. Each fact is read once for every payer.
     *
     * @param  list<int>  $payerKeys  The payers' row keys.
     * @return array<int, int> In minor units; a credit with nothing left is left out.
     */
    public function creditLeftOfEach(array $payerKeys): array
    {
        $left = [];
        foreach ($this->leftToSpendOfEach(array_fill_keys($payerKeys, 0), false) as $credits) {
            foreach ($credits as ['credit' => $credit, 'left' => $room]) {
                $left[$credit->id] = $room;
            }
        }

        return $left;
    }

    /**
     * What a payer may spend now in all, in minor units: what {@see creditsToSpend()} leaves, added up. The
     * one figure every preview and every charge takes its credit from, so what a page shows comes off is
     * what is spent.
     *
     * @param  Person  $payer  The payer.
     */
    public function spendableTotal(Person $payer): int
    {
        return $this->spendableTotalOfEach([$payer->id])[$payer->id];
    }

    /**
     * What each of some payers may spend now in all, in minor units, as {@see spendableTotal()} adds it up for one:
     * what the purchases open now hold of each read in one statement, and each fact of their credits once for them all.
     *
     * @param  list<int>  $payerKeys  The payers' row keys.
     * @return array<int, int> By the payer's row key, for each asked.
     */
    private function spendableTotalOfEach(array $payerKeys): array
    {
        return array_map(static fn (array $credits): int => array_sum(array_map(static fn (array $credit): int => $credit['left'], $credits)), $this->leftToSpendOfEach($this->holds->getHeldOfEach($payerKeys), false));
    }

    /**
     * What of a payer's credit comes off an amount to charge, in minor units: the least of what they may
     * spend now ({@see spendableTotal()}) and the amount; nothing for an amount of nothing or less.
     *
     * @param  Person  $payer  The payer.
     * @param  int  $charge  What would be charged before credit, in minor units.
     */
    public function creditApplied(Person $payer, int $charge): int
    {
        return $this->creditAppliedToEach([[$payer, $charge]])[0];
    }

    /**
     * What of each payer's credit comes off each of some amounts to charge, as {@see creditApplied()} works it out
     * for one: what each payer may spend now is read once for every payer asked, in a fixed number of
     * statements however many they are, so a page that shows what comes off costs what a page of one does (API-5).
     *
     * @param  array<array-key, array{0: Person, 1: int}>  $charges  Each payer and what would be charged before credit, in minor units.
     * @return array<array-key, int> By the keys of the charges, in minor units.
     */
    public function creditAppliedToEach(array $charges): array
    {
        $payers = [];
        foreach ($charges as [$payer, $charge]) {
            if ($charge > 0) {
                $payers[$payer->id] = true;
            }
        }
        $spendable = $payers === [] ? [] : $this->spendableTotalOfEach(array_keys($payers));

        return array_map(static fn (array $asked): int => $asked[1] <= 0 ? 0 : min($asked[1], $spendable[$asked[0]->id]), $charges);
    }

    /**
     * The credits of a payer that still have something to spend, as {@see creditsToSpend()} works them out,
     * with an amount that purchases hold left out from the oldest first, as {@see leftToSpendOfEach()} reads them.
     *
     * @param  Person  $payer  The payer.
     * @param  bool  $keepHeld  Whether what refunds on their way hold is counted as left.
     * @param  int  $purchasesHold  What purchases hold of the credit, left out; nothing for none.
     * @return list<array{credit: Credit, left: int}>
     */
    private function leftToSpend(Person $payer, bool $keepHeld, int $purchasesHold): array
    {
        return $this->leftToSpendOfEach([$payer->id => $purchasesHold], $keepHeld)[$payer->id];
    }

    /**
     * The credits of each of some payers that still have something to spend, as {@see creditsToSpend()}
     * works them out, with an amount that purchases hold of each payer's credit left out from the oldest
     * first: what each credit was, less what was spent of it and what refunds took back of it, less what
     * refunds on their way hold of it, then the payer's payouts taken from the oldest first, then what
     * purchases hold. Each fact is read once for every payer.
     *
     * @param  array<int, int>  $purchasesHold  What purchases hold of each payer's credit, by the payer's row key: the payers asked.
     * @param  bool  $keepHeld  Whether what refunds on their way hold is counted as left.
     * @return array<int, list<array{credit: Credit, left: int}>> By the payer's row key, for each payer asked.
     */
    private function leftToSpendOfEach(array $purchasesHold, bool $keepHeld): array
    {
        $payerKeys = array_keys($purchasesHold);
        $answer = array_fill_keys($payerKeys, []);
        if ($payerKeys === []) {
            return $answer;
        }
        $credits = array_values($this->spendable(Credit::query()->whereIn('payer_person_id', $payerKeys))->where('brought_by_import', false)->orderBy('id')->get()->all());
        $keys = array_map(static fn (Credit $credit): int => $credit->id, $credits);
        $used = PaymentAllocation::query()->whereIn('credit_id', $keys)
            ->selectRaw('credit_id, sum(amount) as used')->groupBy('credit_id')->pluck('used', 'credit_id')->all();
        $taken = $this->takenBack($keys);
        $held = $this->underWay->getCreditHeldByCredit($keys);
        $paidOut = array_map(static fn (mixed $amount): int => (int) $amount, CreditPayoutOrder::query()->whereIn('payer_person_id', $payerKeys)
            ->whereIn('id', CreditPayout::query()->select('credit_payout_order_id'))->selectRaw('payer_person_id, sum(amount) as amount')->groupBy('payer_person_id')->pluck('amount', 'payer_person_id')->all());
        foreach ($credits as $credit) {
            $payerKey = $credit->payer_person_id;
            $remaining = $credit->amount - (int) ($used[$credit->id] ?? 0) - ($taken[$credit->id] ?? 0);
            $holding = min(max(0, $remaining), $held[$credit->id] ?? 0);
            $remaining -= $holding;
            $fromPayouts = min($remaining, $paidOut[$payerKey] ?? 0);
            $paidOut[$payerKey] = ($paidOut[$payerKey] ?? 0) - $fromPayouts;
            $remaining -= $fromPayouts;
            $forPurchases = min(max(0, $remaining), $purchasesHold[$payerKey]);
            $purchasesHold[$payerKey] -= $forPurchases;
            $remaining -= $forPurchases;
            $remaining += $keepHeld ? $holding : 0;
            if ($remaining > 0) {
                $answer[$payerKey][] = ['credit' => $credit, 'left' => $remaining];
            }
        }

        return $answer;
    }

    /**
     * Whether an invoice was brought by an import and is still billed at its source (MIG-14,
     * MIG-23): the one answer to it, which every write that takes money for an invoice asks, the ledger's
     * own and the charger's. It is so while the source that brought it, named by the import's key for it
     * ({@see MoneyImport::invoiceKey()}), is on; a source that is off bills nothing, and an invoice whose
     * key names no source on record is billed at none. Nothing is stored: the source's state is read when
     * asked.
     *
     * @param  Invoice  $invoice  The invoice.
     */
    public function billedAtSource(Invoice $invoice): bool
    {
        if (! $invoice->brought_by_import || $invoice->origin_key === null || preg_match(self::IMPORTED_INVOICE_KEY, $invoice->origin_key, $match) !== 1) {
            return false;
        }

        return PluginRecord::query()->where('public_id', $match[1])->where('state', PluginState::InUse->value)->exists();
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
     * The lines for each of some things of one type that still owe something, the oldest first, as
     * {@see openLinesFor()} reads them for one, in a fixed number of statements for them all.
     *
     * @param  InvoiceLineType  $type  The type of line.
     * @param  list<string>  $forIds  The public ids of the things.
     * @return array<string, non-empty-list<InvoiceLine>> By the thing's public id; a thing with no line still owing is left out.
     */
    public function openLinesAmong(InvoiceLineType $type, array $forIds): array
    {
        if ($forIds === []) {
            return [];
        }
        $lines = array_values(InvoiceLine::query()->where('type', $type->value)->whereIn('for_record', $forIds)->where('amount', '>', 0)->orderBy('id')->get()->all());
        $figures = $this->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $open = [];
        foreach ($lines as $line) {
            if ($figures[$line->id]->owed() > 0) {
                $open[$line->for_record][] = $line;
            }
        }

        return $open;
    }

    /**
     * The next lines of some types that still owe something, in the order of their keys, of invoices raised
     * here and not brought by an import: what the void of ended terms walks through in batches (PAY-29).
     *
     * @param  list<InvoiceLineType>  $types  The types of line.
     * @param  int  $afterKey  The row key to start after; 0 for the first.
     * @param  int  $limit  How many at most.
     * @return list<InvoiceLine>
     */
    public function owingLinesAfter(array $types, int $afterKey, int $limit): array
    {
        $keys = $this->connections->connection()->table('invoice_lines')->select('invoice_lines.id')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->where('invoices.brought_by_import', false)
            ->whereIn('invoice_lines.type', array_map(static fn (InvoiceLineType $type): string => $type->value, $types))
            ->where('invoice_lines.amount', '>', 0)->where('invoice_lines.id', '>', $afterKey);
        $owing = $this->connections->connection()->table(FiguresQuery::lineFigures($this->connections->connection(), $keys), 'f')->where('f.owed', '>', 0)->orderBy('f.id')->limit($limit)->pluck('f.id')->all();

        return array_values(InvoiceLine::query()->whereIn('id', $owing)->orderBy('id')->get()->all());
    }

    /**
     * One page of invoices, the newest first, kept to the filter. Where the filter names a payer, only that
     * payer's lines are added up, so a page costs what the payer's own ledger does.
     *
     * @param  InvoiceFilter  $filter  What to keep the list to.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Invoice>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function invoices(InvoiceFilter $filter, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->invoiceList($filter);

        /** @var Page<Invoice>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where an invoice stands in the list a filter keeps (ADM-1): the invoices on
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
     * the ledger's rows. Where the filter names a payer, the list holds the invoices that belong to that
     * payer now ({@see PresentPayer::whoseInvoice()}), a household's among them: of those the payer could
     * be given at all ({@see payerCandidates()}), only their lines are added up.
     *
     * @param  InvoiceFilter  $filter  What to keep the list to.
     * @return Builder<Invoice>
     */
    private function invoiceList(InvoiceFilter $filter): Builder
    {
        $inner = $this->figuredInvoices($filter->payer)->select('invoices.*');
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
            $inner->whereRaw(FiguresQuery::INVOICE_STATE.' = ?', [$filter->state->value]);
        }
        if ($filter->overdue !== null) {
            $filter->overdue
                ? $inner->whereRaw("{$owed} > 0")->where('invoices.due_on', '<', $this->days->today())
                : $inner->where(fn (QueryBuilder $query): QueryBuilder => $query->whereRaw("{$owed} = 0")->orWhere('invoices.due_on', '>=', $this->days->today()));
        }

        return Invoice::query()->fromSub($inner, 'invoices')->orderByDesc('id');
    }

    /**
     * The invoices that belong to a payer now and still owe something, the same as their list holds
     * ({@see invoiceList()}), the one due first first, then in the order they were raised: what credit
     * released for the payer to spend pays at once (PAY-41).
     *
     * @param  Person  $payer  The payer.
     * @return list<Invoice>
     */
    public function owingInvoicesOf(Person $payer): array
    {
        $inner = $this->figuredInvoices($payer)->select('invoices.*')->whereRaw('coalesce(figures.owed, 0) > 0');

        return array_values(Invoice::query()->fromSub($inner, 'invoices')->orderBy('due_on')->orderBy('id')->get()->all());
    }

    /**
     * The invoices that belong to a payer now, the same as their list holds ({@see invoiceList()}), each
     * with `total`:what its lines come to with tax, as the invoice's answer works it out, read with the
     * row. Unordered; one statement however many are read.
     *
     * @param  Person  $payer  The payer.
     * @return Builder<Invoice>
     */
    public function invoicesOfPayerWithTotals(Person $payer): Builder
    {
        $inner = $this->figuredInvoices($payer)->select('invoices.*')->selectRaw('coalesce(figures.total, 0) as total');

        return Invoice::query()->fromSub($inner, 'invoices');
    }

    /**
     * Invoices joined to what their lines come to ({@see FiguresQuery::invoiceFigures()}); where a payer is
     * named, only those that belong to that payer now ({@see PresentPayer::whoseInvoice()}), of those the
     * payer could be given at all ({@see payerCandidates()}), whose lines alone are added up.
     *
     * @param  ?Person  $payer  The payer; null for every invoice.
     */
    private function figuredInvoices(?Person $payer): QueryBuilder
    {
        if ($payer === null) {
            return FiguresQuery::invoiceFigures($this->connections->connection());
        }
        $candidates = $this->payerCandidates($payer);
        $payerLines = $this->connections->connection()->table('invoice_lines')->select('invoice_lines.id')->whereIn('invoice_lines.invoice_id', $candidates);

        return FiguresQuery::invoiceFigures($this->connections->connection(), $payerLines)
            ->whereIn('invoices.id', $candidates)->whereRaw(PresentPayer::whoseInvoice('figures.owed').' = ?', [$payer->id]);
    }

    /**
     * The row keys of every invoice that could belong to a payer now: those raised for them, those they
     * could owe now through a household they pay for, and those a payment or a credit of theirs paid, each
     * read by index from the payer's own rows ({@see owedCandidates()}). Whose each is, of these, is for
     * {@see PresentPayer::whoseInvoice()} to say.
     *
     * @param  Person  $payer  The payer.
     */
    private function payerCandidates(Person $payer): QueryBuilder
    {
        $paidBy = $this->connections->connection()->table('payment_allocations')->join('invoice_lines', 'invoice_lines.id', '=', 'payment_allocations.invoice_line_id')
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')->where('payments.payer_person_id', $payer->id)->select('invoice_lines.invoice_id');
        $spentBy = $this->connections->connection()->table('payment_allocations')->join('invoice_lines', 'invoice_lines.id', '=', 'payment_allocations.invoice_line_id')
            ->join('credits', 'credits.id', '=', 'payment_allocations.credit_id')->where('credits.payer_person_id', $payer->id)->select('invoice_lines.invoice_id');

        return $this->owedCandidates($payer)->union($paidBy)->union($spentBy);
    }

    /**
     * The row keys of every invoice a payer could owe now ({@see PresentPayer::ofInvoice()}): those raised
     * for them, and those of a membership of a household they pay for now
     * ({@see PresentPayer::householdInvoicesOf()}). Read from the payer's side by index, so that who pays
     * an invoice now is asked only of these, never of every invoice; which of them the payer owes is for
     * {@see PresentPayer::ofInvoice()} to say.
     *
     * @param  Person  $payer  The payer.
     */
    private function owedCandidates(Person $payer): QueryBuilder
    {
        $database = $this->connections->connection();
        $ofHouseholds = $database->table('invoices')->select('invoices.id')->whereRaw('invoices.id in ('.PresentPayer::householdInvoicesOf().')', [$payer->id]);

        return $database->table('invoices')->where('invoices.payer_person_id', $payer->id)->select('invoices.id')->union($ofHouseholds);
    }

    /**
     * One page of payments, the newest first; of one payer where one is named.
     *
     * @param  ?Person  $payer  The payer; null for every payment.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Payment>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function payments(?Person $payer, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->paymentList($payer);

        /** @var Page<Payment>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where a payment stands in the list of payments (ADM-1, PAY-5): the payments on either
     * side, its place and the total, placed by its own row whether or not the list holds it.
     *
     * @param  ?Person  $payer  The payer the list is kept to; null for every payment.
     * @param  Payment  $payment  The payment.
     * @return Neighbors<Payment>
     */
    public function paymentNeighbors(?Person $payer, Payment $payment): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->paymentList($payer);

        /** @var Neighbors<Payment> */
        return $this->pager->neighbors($query, $payment);
    }

    /**
     * The list of payments, as a page of it and a payment's neighbors both read it: every payment, or one
     * payer's, the newest first by row key, which holds no null and makes the order total.
     *
     * @param  ?Person  $payer  The payer; null for every payment.
     * @return Builder<Payment>
     */
    private function paymentList(?Person $payer): Builder
    {
        return ($payer === null ? Payment::query() : $this->paymentsOfPayer($payer))->orderByDesc('id');
    }

    /**
     * The payments a payer made, the same as their list holds ({@see payments()}). Unordered.
     *
     * @param  Person  $payer  The payer.
     * @return Builder<Payment>
     */
    public function paymentsOfPayer(Person $payer): Builder
    {
        return Payment::query()->where('payments.payer_person_id', $payer->id);
    }

    /**
     * What a short line shows of each of some invoices (ADM-13): whose it is now
     * ({@see PresentPayer::whoseInvoice()}), what it
     * comes to and what is owed, worked out from the rows as {@see FiguresQuery::invoiceFigures()} does for a list, so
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
        $lineKeys = $this->connections->connection()->table('invoice_lines')->select('invoice_lines.id')
            ->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->whereIn('invoices.public_id', $publicIds);
        $rows = FiguresQuery::invoiceFigures($this->connections->connection(), $lineKeys)->whereIn('invoices.public_id', $publicIds)
            ->addSelect(['invoices.public_id', 'invoices.currency', 'invoices.raised_at', 'figures.total'])
            ->selectRaw(PresentPayer::whoseInvoice('figures.owed').' as present_payer')->get()->all();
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
     * What a short line shows of each of some payments (ADM-13): the payment, who paid it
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
     * @return Page<CreditPayoutOrder>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function payoutOrders(Person $payer, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->payoutOrderList($payer);

        /** @var Page<CreditPayoutOrder>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where an order to pay credit out stands in the list of its payer's orders (ADM-1,
     * PAY-41): the orders on either side, its place and the total, placed by its own row.
     *
     * @param  Person  $payer  Whose orders the list holds.
     * @param  CreditPayoutOrder  $order  The order, one of the payer's.
     * @return Neighbors<CreditPayoutOrder>
     */
    public function payoutOrderNeighbors(Person $payer, CreditPayoutOrder $order): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->payoutOrderList($payer);

        /** @var Neighbors<CreditPayoutOrder> */
        return $this->pager->neighbors($query, $order);
    }

    /**
     * The list of a payer's orders to pay credit out, as a page of it and an order's neighbors both read it,
     * confirmed or not, the newest first by row key, which holds no null and makes the order total.
     *
     * @param  Person  $payer  Whose orders.
     * @return Builder<CreditPayoutOrder>
     */
    private function payoutOrderList(Person $payer): Builder
    {
        return CreditPayoutOrder::query()->where('payer_person_id', $payer->id)->orderByDesc('id');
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

    /**
     * Whether the ledger holds any amount of money: an invoice's line, a payment or a credit, in up to three
     * statements. A line keeps the currency it was made in, so the organization's currency is fixed from then on.
     */
    public function holdsAnyLine(): bool
    {
        return InvoiceLine::query()->exists() || Payment::query()->exists() || Credit::query()->exists();
    }
}
