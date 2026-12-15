<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Registrations\RefundNotMadeCause;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\Disputes;
use App\Services\PaymentReports\RefundOrders;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Tasks\RefundNotMadeDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * The money paid for registrations of a canceled session that was not given back (docs/design.md EVT-8,
 * PAY-10, QUE-2, P6): a session's cancel cancels every registration whatever becomes of its refund, and
 * where the refund was refused, failed at the payment company, or could not be asked for, as for a payment
 * made outside this site, the money stays on the registration's paid lines until the treasurer gives it
 * back. Nothing is stored: what is owed is what the refunds part leaves to give back of those lines
 * ({@see RefundOrders::leftOf()}), so a refund under way, a refund on the ledger, a dispute lost and a void
 * of the line each take it away by themselves.
 *
 * The treasurer's task list lists each payment, not brought by the import, that paid such a line and of which
 * something is left. A payment whose charge has a dispute open is left out while it is open, since the
 * dispute's own item covers it, and so is one kept as credit awaiting a decision, which that task list lists
 * already. The candidates are picked in the database, and only theirs are worked out.
 */
final readonly class RefundsNotMade
{
    /**
     * @param  ConnectionResolverInterface  $connections  The candidates' query. Its default connection is asked at each call.
     * @param  RefundOrders  $refunds  What is left to give back of each line a payment paid.
     * @param  LedgerReader  $ledger  The payments kept as credit awaiting a decision.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RefundOrders $refunds,
        private LedgerReader $ledger,
    ) {}

    /**
     * What is still owed back of a registration canceled with its session, or after it: what the refunds
     * part leaves of its lines, of every payment of them not brought by the import. Null for a
     * registration not canceled, of a session not canceled, that cost nothing, or with nothing left.
     *
     * @param  Registration  $registration  The registration.
     */
    public function owedOf(Registration $registration): ?Money
    {
        return $this->owedOfEach([$registration])[$registration->id] ?? null;
    }

    /**
     * What is still owed back of each of some registrations, as {@see owedOf()} gives it for one, read in a
     * fixed number of statements however many there are.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, ?Money> By the registration's row key; null where nothing is owed.
     */
    public function owedOfEach(array $registrations): array
    {
        return array_map(static fn (?array $owing): ?Money => $owing['owed'] ?? null, $this->owingEach($registrations));
    }

    /**
     * What is still owed back of each of some registrations, as {@see owedOfEach()} gives it, with the
     * payment it is owed on, where the treasurer refunds it: the oldest of its payments with something left
     * of its lines. Read in the same fixed number of statements however many there are.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, ?array{owed: Money, paymentId: PublicId}> By the registration's row key; null where nothing is owed.
     */
    public function owedWithPaymentOfEach(array $registrations): array
    {
        return array_map(static fn (?array $owing): ?array => $owing === null ? null : ['owed' => $owing['owed'], 'paymentId' => $owing['paymentId']], $this->owingEach($registrations));
    }

    /**
     * What is still owed back of a registration canceled with its session, as {@see owedOf()} gives it,
     * with whether a payment of it has a dispute open and whether every payment of it was made outside
     * this site; null where nothing is owed.
     *
     * @param  Registration  $registration  The registration.
     * @return ?array{owed: Money, disputed: bool, paidExternally: bool, paymentId: PublicId}
     */
    public function owing(Registration $registration): ?array
    {
        return $this->owingEach([$registration])[$registration->id] ?? null;
    }

    /**
     * What is owed back of each of some registrations, as {@see owing()} gives it for one: their sessions,
     * their lines, the payments of those lines, what is left of each payment and its disputes are each read
     * once for all of them.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, ?array{owed: Money, disputed: bool, paidExternally: bool, paymentId: PublicId}> By the registration's row key.
     */
    private function owingEach(array $registrations): array
    {
        $owing = [];
        foreach ($registrations as $registration) {
            $owing[$registration->id] = null;
        }
        $canceled = array_values(array_filter($registrations, static fn (Registration $registration): bool => $registration->canceled_at !== null && $registration->invoice_id !== null));
        $sessionKeys = array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->session_id, $canceled)));
        $sessionsCanceled = $sessionKeys === [] ? [] : array_map('intval', Session::query()->whereKey($sessionKeys)->whereNotNull('canceled_at')->pluck('id')->all());
        $canceled = array_values(array_filter($canceled, static fn (Registration $registration): bool => in_array($registration->session_id, $sessionsCanceled, true)));
        if ($canceled === []) {
            return $owing;
        }
        $types = array_map(static fn (InvoiceLineType $type): string => $type->value, RegistrationReader::LINE_TYPES);
        $linesOf = [];
        foreach (InvoiceLine::query()->whereIn('invoice_id', array_map(static fn (Registration $registration): ?int => $registration->invoice_id, $canceled))
            ->whereIn('for_record', array_map(static fn (Registration $registration): string => $registration->public_id, $canceled))->whereIn('type', $types)->get() as $line) {
            $linesOf[$line->invoice_id.':'.$line->for_record][] = $line->id;
        }
        $allLines = array_merge([], ...array_values($linesOf));
        if ($allLines === []) {
            return $owing;
        }
        $payments = array_values(Payment::query()->where('brought_by_import', false)
            ->whereIn('id', PaymentAllocation::query()->select('payment_id')->whereIn('invoice_line_id', $allLines)->whereNotNull('payment_id'))
            ->orderBy('id')->get()->all());
        $left = $this->refunds->leftOfEach($payments);
        $disputed = $this->disputesOpen($payments);
        foreach ($canceled as $registration) {
            $lines = $linesOf[$registration->invoice_id.':'.$registration->public_id] ?? [];
            $owed = 0;
            $currency = $registration->price_currency;
            $open = false;
            $outside = true;
            $first = null;
            foreach ($payments as $payment) {
                $of = array_sum(array_map(static fn (int $line): int => $left[$payment->id][$line] ?? 0, $lines));
                if ($of > 0) {
                    $first ??= $payment->publicId();
                    $owed += $of;
                    $currency = $payment->currency;
                    $open = $open || isset($disputed[$payment->id]);
                    $outside = $outside && $payment->plugin === null;
                }
            }
            $owing[$registration->id] = $owed > 0 && $first !== null ? ['owed' => new Money($owed, $currency), 'disputed' => $open, 'paidExternally' => $outside, 'paymentId' => $first] : null;
        }

        return $owing;
    }

    /**
     * The payments whose refund for a canceled session was not made, the oldest first: each with what is
     * owed back of the registrations it paid for, the lines it is owed on, why, and since when, the later
     * of the moment the last of their sessions was canceled and the moment the newest refund of those lines
     * was settled. What is left of every candidate and their newest refunds are read together, so a read
     * costs the same however many there are.
     *
     * @param  ?PublicId  $paymentId  Only this payment; null for every one.
     * @return list<array{payment: Payment, details: RefundNotMadeDetails, since: \DateTimeImmutable}>
     */
    public function payments(?PublicId $paymentId = null): array
    {
        $candidates = $this->candidates();
        if ($paymentId !== null) {
            $candidates->where('p.public_id', $paymentId->value);
        }
        $found = [];
        foreach ($candidates->get() as $row) {
            $key = (int) $row->payment_id;
            $found[$key]['lines'][(int) $row->line_id] = ['lineId' => (string) $row->line_public_id, 'registrationId' => (string) $row->registration_id];
            $canceledAt = CarbonImmutable::parse((string) $row->canceled_at);
            $found[$key]['canceledAt'] = max($found[$key]['canceledAt'] ?? $canceledAt, $canceledAt);
        }
        if ($found === []) {
            return [];
        }
        $payments = array_values(Payment::query()->whereKey(array_keys($found))->orderBy('id')->get()->all());
        $left = $this->refunds->leftOfEach($payments);
        $newest = $this->newestOrders($found);
        $listed = [];
        foreach ($payments as $payment) {
            $owedLines = array_filter($found[$payment->id]['lines'], static fn (int $line): bool => ($left[$payment->id][$line] ?? 0) > 0, ARRAY_FILTER_USE_KEY);
            $owed = array_sum(array_map(static fn (int $line): int => $left[$payment->id][$line] ?? 0, array_keys($owedLines)));
            if ($owed <= 0) {
                continue;
            }
            $order = $newest[$payment->id] ?? null;
            $cause = match (true) {
                $order?->state === PaymentReportsRefundState::Failed => RefundNotMadeCause::RefundFailed,
                $payment->plugin === null => RefundNotMadeCause::PaidExternally,
                default => RefundNotMadeCause::RefundRefused,
            };
            $since = $found[$payment->id]['canceledAt'];
            if ($order?->settled_at !== null && $order->settled_at > $since) {
                $since = $order->settled_at;
            }
            $listed[] = [
                'payment' => $payment,
                'details' => new RefundNotMadeDetails(
                    self::ids(array_column($owedLines, 'registrationId')),
                    new Money($owed, $payment->currency),
                    $cause,
                    self::lines($owedLines, $left[$payment->id] ?? [], $payment->currency),
                ),
                'since' => $since->toDateTimeImmutable(),
            ];
        }

        return $listed;
    }

    /**
     * The newest refund order of each candidate payment that gives back of its candidate lines, read in
     * one statement for all of them.
     *
     * @param  array<int, array{lines: array<int, array{lineId: string, registrationId: string}>, canceledAt: CarbonImmutable}>  $found  The candidates, by the payment's row key.
     * @return array<int, RefundOrder> By the payment's row key; a payment with no such order is left out.
     */
    private function newestOrders(array $found): array
    {
        $lines = array_merge([], ...array_map(static fn (array $each): array => array_keys($each['lines']), array_values($found)));
        $newest = [];
        $orders = RefundOrder::query()->whereIn('payment_id', array_keys($found))
            ->whereIn('id', RefundOrderLine::query()->select('refund_order_id')->whereIn('invoice_line_id', $lines))->orderByDesc('id')->get();
        $linesOfOrder = [];
        foreach (RefundOrderLine::query()->whereIn('refund_order_id', $orders->pluck('id')->all())->whereIn('invoice_line_id', $lines)->get(['refund_order_id', 'invoice_line_id']) as $orderLine) {
            $linesOfOrder[$orderLine->refund_order_id][] = $orderLine->invoice_line_id;
        }
        foreach ($orders as $order) {
            if (isset($newest[$order->payment_id])) {
                continue;
            }
            foreach ($linesOfOrder[$order->id] ?? [] as $line) {
                if (isset($found[$order->payment_id]['lines'][$line])) {
                    $newest[$order->payment_id] = $order;

                    break;
                }
            }
        }

        return $newest;
    }

    /**
     * Each line money is owed on, with what is owed on it, in the order the payment paid them.
     *
     * @param  array<int, array{lineId: string, registrationId: string}>  $owedLines  The lines owed on, by the line's row key.
     * @param  array<int, int>  $left  What is left of each line the payment paid, by the line's row key, in the order it paid them.
     * @param  string  $currency  The payment's currency.
     * @return list<array{lineId: PublicId, owed: Money}>
     */
    private static function lines(array $owedLines, array $left, string $currency): array
    {
        $lines = [];
        foreach ($left as $line => $amount) {
            $id = isset($owedLines[$line]) ? PublicId::fromText($owedLines[$line]['lineId']) : null;
            if ($id instanceof PublicId && $amount > 0) {
                $lines[] = ['lineId' => $id, 'owed' => new Money($amount, $currency)];
            }
        }

        return $lines;
    }

    /**
     * Public ids from their text, each once and in order.
     *
     * @param  list<string>  $texts  The ids' text.
     * @return list<PublicId>
     */
    private static function ids(array $texts): array
    {
        $texts = array_values(array_unique($texts));
        sort($texts);

        return array_values(array_filter(array_map(PublicId::fromText(...), $texts), static fn (PublicId|Refusal $id): bool => $id instanceof PublicId));
    }

    /**
     * Each line a payment paid of a registration canceled, of a session canceled, with the registration and
     * the moment its session was canceled: where what the payment allocated to the line is more than what
     * the ledger's refunds of it gave back of the line and what voids of the line gave back of it as
     * credit; of a payment not brought by the import, whose charge has no dispute open, and that is not
     * kept as credit awaiting a decision.
     */
    private function candidates(): Builder
    {
        $types = array_map(static fn (InvoiceLineType $type): string => $type->value, RegistrationReader::LINE_TYPES);
        $awaiting = $this->ledger->paymentsAwaitingDecision()->reorder()->select('id')->toBase();

        return $this->connections->connection()->table('payment_allocations as a')
            ->join('payments as p', 'p.id', '=', 'a.payment_id')
            ->join('invoice_lines as l', 'l.id', '=', 'a.invoice_line_id')
            ->join('registrations as r', static fn (JoinClause $join): JoinClause => $join->on('r.invoice_id', '=', 'l.invoice_id')->on('r.public_id', '=', 'l.for_record'))
            ->join('sessions as e', 'e.id', '=', 'r.session_id')
            ->where('p.brought_by_import', false)
            ->whereNotNull('r.canceled_at')
            ->whereNotNull('e.canceled_at')
            ->whereIn('l.type', $types)
            ->whereRaw('(select sum(a2.amount) from payment_allocations a2 where a2.payment_id = p.id and a2.invoice_line_id = l.id)'
                .' > coalesce((select sum(rl.amount) from refund_lines rl join refunds f on f.id = rl.refund_id where f.payment_id = p.id and rl.invoice_line_id = l.id), 0)'
                .' + coalesce((select sum(c.amount) from credits c where c.from_payment_id = p.id and c.given_back_of_line_id = l.id), 0)')
            ->whereNotExists(static fn (Builder $query): Builder => $query->selectRaw('1')->from('disputes')
                ->join('charges as ch', 'ch.id', '=', 'disputes.charge_id')
                ->whereColumn('ch.public_id', 'p.reference')
                ->whereRaw(Disputes::STATUS_SQL.' = ?', [PaymentDisputeState::Opened->value]))
            ->whereNotIn('p.id', $awaiting)
            ->distinct()
            ->select(['p.id as payment_id', 'l.id as line_id', 'l.public_id as line_public_id', 'r.public_id as registration_id', 'e.canceled_at']);
    }

    /**
     * Which of some payments have a dispute of their charge open, read in one statement.
     *
     * @param  list<Payment>  $payments  The payments.
     * @return array<int, true> By the payment's row key.
     */
    private function disputesOpen(array $payments): array
    {
        if ($payments === []) {
            return [];
        }
        $references = $this->connections->connection()->table('disputes')
            ->join('charges as ch', 'ch.id', '=', 'disputes.charge_id')
            ->whereIn('ch.public_id', array_map(static fn (Payment $payment): string => $payment->reference, $payments))
            ->whereRaw(Disputes::STATUS_SQL.' = ?', [PaymentDisputeState::Opened->value])
            ->pluck('ch.public_id')->all();
        $open = [];
        foreach ($payments as $payment) {
            if (in_array($payment->reference, $references, true)) {
                $open[$payment->id] = true;
            }
        }

        return $open;
    }
}
