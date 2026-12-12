<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Models\Memberships\Membership;
use App\Services\Billing\RefundedMembershipTermReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;

/**
 * The terms of memberships given back by a refund whose admin answered that the paid-through day moves
 * back (docs/design.md PAY-10, D223, R567): the term of each membership line of an order that succeeded
 * with that answer, read from the orders, their lines and the invoice lines each time it is asked. An
 * order that is waiting, under way or failed gives back no term, so nothing moves until the money went
 * back, and nothing is stored of it. Standing reads them through {@see RefundedMembershipTermReader}, with the terms given
 * back whole by a void. The code survives a pending migration (codingStandards, Database
 * changes): while the column that keeps the answer is not there, no term was given back so, and a read
 * inside a transaction runs under a savepoint of its own, so the missing column leaves the transaction
 * around it usable.
 */
final readonly class RefundedTerms
{
    /** PostgreSQL's code for a column that does not exist. */
    private const string UNDEFINED_COLUMN = '42703';

    /**
     * @param  ConnectionResolverInterface  $connections  The read. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * The lines of the terms given back so of each of some memberships, in one read, each with its term's
     * first and last day.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, array<int, array{startsOn: string, paidThrough: ?string}>> By the membership's row
     *                                                                               key, then by the line's;
     *                                                                               no last day for a first
     *                                                                               term that waited (MEM-24).
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function linesOf(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $keys = [];
        foreach ($memberships as $membership) {
            $keys[$membership->public_id] = $membership->id;
        }
        $read = fn (): array => $this->connections->connection()->table('refund_orders')
            ->join('refund_order_lines', 'refund_order_lines.refund_order_id', '=', 'refund_orders.id')
            ->join('invoice_lines', 'invoice_lines.id', '=', 'refund_order_lines.invoice_line_id')
            ->where('refund_orders.state', PaymentReportsRefundState::Succeeded->value)
            ->where('refund_orders.moves_paid_through_back', true)
            ->where('invoice_lines.type', InvoiceLineType::MembershipTerm->value)
            ->whereIn('invoice_lines.for_record', array_keys($keys))
            ->whereNotNull('invoice_lines.term_starts_on')
            ->orderBy('refund_order_lines.id')
            ->get(['invoice_lines.id', 'invoice_lines.for_record', 'invoice_lines.term_starts_on', 'invoice_lines.term_ends_on'])->all();
        try {
            $rows = $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($read) : $read();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_COLUMN) {
                return [];
            }

            throw $exception;
        }
        $lines = [];
        foreach ($rows as $row) {
            $key = $keys[(string) $row->for_record] ?? null;
            if ($key !== null) {
                $lines[$key][(int) $row->id] = ['startsOn' => (string) $row->term_starts_on, 'paidThrough' => $row->term_ends_on === null ? null : (string) $row->term_ends_on];
            }
        }

        return $lines;
    }

    /**
     * When each of some lines of a membership's term was last given back so: the moment the latest order
     * that succeeded with that answer and gave back of the line came to stand, read as {@see of()} reads,
     * so a hold on a renewal can count only what was given back after a moment (PAY-6, R567).
     *
     * @param  list<int>  $lineKeys  The lines' row keys.
     * @return array<int, CarbonImmutable> By the lines' row keys; a line never given back so is left out.
     *
     * @throws QueryException When the read fails for any reason but a pending migration.
     */
    public function givenBackAt(array $lineKeys): array
    {
        if ($lineKeys === []) {
            return [];
        }
        $read = fn (): array => $this->connections->connection()->table('refund_orders')
            ->join('refund_order_lines', 'refund_order_lines.refund_order_id', '=', 'refund_orders.id')
            ->where('refund_orders.state', PaymentReportsRefundState::Succeeded->value)
            ->where('refund_orders.moves_paid_through_back', true)
            ->whereIn('refund_order_lines.invoice_line_id', $lineKeys)
            ->whereNotNull('refund_orders.settled_at')
            ->get(['refund_order_lines.invoice_line_id', 'refund_orders.settled_at'])->all();
        try {
            $rows = $this->connections->connection()->transactionLevel() > 0 ? $this->connections->connection()->transaction($read) : $read();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_COLUMN) {
                return [];
            }

            throw $exception;
        }
        $at = [];
        foreach ($rows as $row) {
            $settled = CarbonImmutable::parse((string) $row->settled_at);
            $line = (int) $row->invoice_line_id;
            if (! isset($at[$line]) || $settled > $at[$line]) {
                $at[$line] = $settled;
            }
        }

        return $at;
    }
}
