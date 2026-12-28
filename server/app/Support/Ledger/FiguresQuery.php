<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\LedgerAdjustmentType;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one decider of what a line and an invoice come to (PAY-5, PAY-24, P6), as the SQL every figure of the ledger reads through: {@see LedgerReader} for its figures and
 * lists, and an invoice for whose it is ({@see PresentPayer::whoseInvoice()}). Nothing it answers is
 * stored: each figure is added up from the rows when it is asked.
 */
final readonly class FiguresQuery
{
    /**
     * What a line owes, over its sums as `s`: what it stands at, less what was waived, less what was
     * paid, and never below nothing; a line that gives back owes nothing ({@see lineFigures()}).
     */
    public const string OWED = 'case when s.total < 0 then 0 else greatest(0, greatest(0, s.total - s.voided) - s.waived - s.paid) end';

    /**
     * Where an invoice stands, over the figures {@see invoiceFigures()} joins as `figures`: open or part
     * paid while something is owed, by whether anything was received for it (its `paid`, which leaves out
     * what its own lines that give back paid of it); void once nothing is owed where a line
     * was voided whole and none is paid in full; paid otherwise, which takes in an invoice of only lines
     * that give back, which was never voided.
     */
    public const string INVOICE_STATE = "case when coalesce(figures.owed, 0) > 0 then (case when coalesce(figures.paid, 0) > 0 then 'partPaid' else 'open' end) when coalesce(figures.void, 0) = 1 and coalesce(figures.paid_in_full, 0) = 0 then 'void' else 'paid' end";

    /**
     * Invoices joined to what their lines come to, as {@see lineFigures()} decides it: for each, `total`
     * (what its lines come to with tax), `owed` (what is still owed on its lines), `charged` (what its lines charge after their voids and amounts waived),
     * `paid` (what was received for its lines: payments and credits, less what voids gave back, and not what a
     * line of the same invoice that gives back paid of them, which `total` already takes off) and `state`
     * (where it stands).
     *
     * @param  ConnectionInterface  $database  The database the rows are in.
     * @param  list<int>|QueryBuilder|null  $lineKeys  The lines to work out, by row key or as a query of
     *                                                 them; every line when null. An invoice whose lines are
     *                                                 left out reads as owing nothing.
     */
    public static function invoiceFigures(ConnectionInterface $database, array|QueryBuilder|null $lineKeys = null): QueryBuilder
    {
        $lines = $database->table(self::lineFigures($database, $lineKeys), 'f')
            ->selectRaw('f.invoice_id, sum(f.total) as total, sum(f.owed) as owed, sum(f.charged) as charged, sum(case when f.total > 0 then f.received else 0 end) as paid, max(f.paid_in_full) as paid_in_full, max(f.void) as void')
            ->groupBy('f.invoice_id');

        return $database->table('invoices')->leftJoinSub($lines, 'figures', 'figures.invoice_id', '=', 'invoices.id')
            ->addSelect(['invoices.due_on', 'figures.owed', 'figures.charged', 'figures.paid'])
            ->selectRaw(self::INVOICE_STATE.' as state');
    }

    /**
     * Whose each of some invoices is now, by {@see PresentPayer::whoseInvoice()} over every line of each.
     *
     * @param  ConnectionInterface  $database  The database the rows are in.
     * @param  list<int>  $invoiceKeys  The invoices' row keys.
     * @return array<int, int> The row key of the person each belongs to, by the invoice's row key; one not on file is left out.
     */
    public static function whose(ConnectionInterface $database, array $invoiceKeys): array
    {
        if ($invoiceKeys === []) {
            return [];
        }
        $lines = $database->table('invoice_lines')->select('invoice_lines.id')->whereIn('invoice_lines.invoice_id', $invoiceKeys);
        $whose = [];
        foreach (self::invoiceFigures($database, $lines)->whereIn('invoices.id', $invoiceKeys)->addSelect('invoices.id')->selectRaw(PresentPayer::whoseInvoice('figures.owed').' as whose')->get() as $row) {
            $whose[(int) $row->id] = (int) $row->whose;
        }

        return $whose;
    }

    /**
     * The one decider of what a line comes to, one row for each line, worked out from the rows alone, so
     * the order they were written in never changes the answer. Every figure the reader gives and every
     * list it filters reads through it.
     *
     * A line stands at its total with tax less what voids took off it. What a later line that names it gave
     * back of it, as the credit line of a change of plan gives back the unused days of a term, is `credited`:
     * each such line's total with tax, less its own voids, added up; it changes neither what is owed nor
     * whether the line is paid in full, and the line stands at that much less ({@see LineFigures::standing()}).
     * What was paid of it is what was
     * allocated to it, by payments, credits and the invoice's lines that give back, less what voids gave
     * back of that as credit; what a voided payment allocated counts for nothing once it is voided. What is owed is what it stands at, less what was waived, less what was
     * paid, and never below nothing. A line is void when voids took the whole of it: a void of part, with
     * the rest waived or not, leaves it standing. A line that gives back is void too once voids took the
     * whole of what it gives, which only a void of its whole invoice writes ({@see Ledger::voidWhole()}).
     * It is paid in full when nothing is owed of it and it is not void: paid, waived, or priced at nothing.
     * A line that gives back is never paid in full, and owes nothing.
     *
     * What was received for it is what was paid of it less what a line of its own invoice that gives back
     * paid of it, and never below nothing: payments and credits alone, since the invoice's total already
     * takes that line off.
     *
     * Each row has `id`, `invoice_id`, `total`, `tax`, `voided`, `waived`, `paid`, `received`, `refunded`,
     * `credited`, `charged`, `owed`, and `paid_in_full` and `void` as 1 or 0.
     *
     * At a moment, each row is read only if it was made by then: the line itself, its taxes, its voids
     * and amounts waived, what paid it, what refunds gave back of it and what voids gave back as credit.
     *
     * @param  ConnectionInterface  $database  The database the rows are in.
     * @param  list<int>|QueryBuilder|null  $lineKeys  The lines to work out, by row key or as a query of
     *                                                 their keys; every line when null.
     * @param  ?\DateTimeImmutable  $at  The moment the rows are read at; null for every row on file.
     */
    public static function lineFigures(ConnectionInterface $database, array|QueryBuilder|null $lineKeys = null, ?\DateTimeImmutable $at = null): QueryBuilder
    {
        $madeBy = $at?->format('Y-m-d H:i:s.uP');
        $kept = static function (QueryBuilder $query, string $key) use ($lineKeys, $madeBy): QueryBuilder {
            $query = $lineKeys === null ? $query : $query->whereIn($key, $lineKeys);
            $made = str_contains($key, '.') ? substr($key, 0, (int) strpos($key, '.')).'.created_at' : 'created_at';

            return $madeBy === null ? $query : $query->where($made, '<=', $madeBy);
        };
        $summed = static fn (string $table): QueryBuilder => $kept($database->table($table), 'invoice_line_id')
            ->selectRaw('invoice_line_id as line_id, sum(amount) as amount')->groupBy('invoice_line_id');
        // What a payment voided by then paid counts for nothing (PAY-5).
        $allocated = $kept($database->table('payment_allocations as pa'), 'pa.invoice_line_id')
            ->whereNotExists(static fn (QueryBuilder $voids): QueryBuilder => ($madeBy === null ? $voids : $voids->where('pv.created_at', '<=', $madeBy))
                ->selectRaw('1')->from('payment_voids as pv')->whereColumn('pv.payment_id', 'pa.payment_id'))
            ->selectRaw('pa.invoice_line_id as line_id, sum(pa.amount) as amount')->groupBy('pa.invoice_line_id');
        $givenBack = $kept($database->table('credits'), 'given_back_of_line_id')->whereNotNull('given_back_of_line_id')
            ->selectRaw('given_back_of_line_id as line_id, sum(amount) as amount')->groupBy('given_back_of_line_id');
        $adjusted = $kept($database->table('invoice_adjustments'), 'invoice_line_id')
            ->selectRaw("invoice_line_id as line_id, sum(case when type = 'void' then amount else 0 end) as voided, sum(case when type = 'waive' then amount else 0 end) as waived")
            ->groupBy('invoice_line_id');
        // What a line of the same invoice that gives back paid of a line.
        $within = $kept($database->table('payment_allocations as pw')->join('invoice_lines as wl', 'wl.id', '=', 'pw.invoice_line_id')
            ->join('invoice_lines as ws', 'ws.id', '=', 'pw.from_line_id')->whereColumn('ws.invoice_id', 'wl.invoice_id'), 'pw.invoice_line_id')
            ->selectRaw('pw.invoice_line_id as line_id, sum(pw.amount) as amount')->groupBy('pw.invoice_line_id');
        $madeThen = static fn (QueryBuilder $query): QueryBuilder => $madeBy === null ? $query : $query->where('created_at', '<=', $madeBy);
        // What the later lines that name a line gave back of it, with their taxes, each less its own voids,
        // all as they stood at the moment.
        $credited = $kept($database->table('invoice_lines as c'), 'c.gives_back_of_line_id')->whereNotNull('c.gives_back_of_line_id')
            ->leftJoinSub($madeThen($database->table('invoice_line_taxes'))->selectRaw('invoice_line_id as line_id, sum(amount) as amount')->groupBy('invoice_line_id'), 'ct', 'ct.line_id', '=', 'c.id')
            ->leftJoinSub($madeThen($database->table('invoice_adjustments')->where('type', LedgerAdjustmentType::Void->value))->selectRaw('invoice_line_id as line_id, sum(amount) as amount')->groupBy('invoice_line_id'), 'cv', 'cv.line_id', '=', 'c.id')
            ->selectRaw('c.gives_back_of_line_id as line_id, sum(greatest(0, -(c.amount + coalesce(ct.amount, 0)) - coalesce(cv.amount, 0))) as amount')->groupBy('c.gives_back_of_line_id');
        $sums = $kept($database->table('invoice_lines as l'), 'l.id')
            ->leftJoinSub($summed('invoice_line_taxes'), 't', 't.line_id', '=', 'l.id')
            ->leftJoinSub($adjusted, 'a', 'a.line_id', '=', 'l.id')
            ->leftJoinSub($allocated, 'p', 'p.line_id', '=', 'l.id')
            ->leftJoinSub($summed('refund_lines'), 'r', 'r.line_id', '=', 'l.id')
            ->leftJoinSub($givenBack, 'g', 'g.line_id', '=', 'l.id')
            ->leftJoinSub($credited, 'cr', 'cr.line_id', '=', 'l.id')
            ->leftJoinSub($within, 'w', 'w.line_id', '=', 'l.id')
            ->selectRaw('l.id, l.invoice_id, l.amount + coalesce(t.amount, 0) as total, coalesce(t.amount, 0) as tax, coalesce(a.voided, 0) as voided, coalesce(a.waived, 0) as waived, coalesce(p.amount, 0) - coalesce(g.amount, 0) as paid, greatest(0, coalesce(p.amount, 0) - coalesce(g.amount, 0) - coalesce(w.amount, 0)) as received, coalesce(r.amount, 0) as refunded, coalesce(cr.amount, 0) as credited');
        $judged = $database->table($sums, 's')->selectRaw(
            's.*, case when s.total < 0 then 0 else greatest(0, s.total - s.voided - s.waived) end as charged, '
            .self::OWED.' as owed, '
            .'case when s.voided > 0 and s.voided >= abs(s.total) then 1 else 0 end as void'
        );

        return $database->table($judged, 'j')
            ->selectRaw('j.*, case when j.total >= 0 and j.void = 0 and j.owed = 0 then 1 else 0 end as paid_in_full');
    }

    /**
     * What each of some lines owed after each moment a row of it was written (REP-2), as
     * {@see lineFigures()} decides what is owed, one row for each line and moment: the line itself, its
     * taxes, its voids and amounts waived, what paid it, less what a payment's void took back of that, and
     * what voids gave back of that as credit, each added up over the rows made by that moment. Rows made at the same moment are counted together.
     *
     * Each row has `line_id`, `at` and `owed`.
     *
     * @param  ConnectionInterface  $database  The database the rows are in.
     * @param  list<int>  $lineKeys  The lines, by row key.
     */
    public static function owedSteps(ConnectionInterface $database, array $lineKeys): QueryBuilder
    {
        $sessions = $database->table('invoice_lines')->whereIn('id', $lineKeys)->selectRaw('id as line_id, created_at as at, amount as total, 0 as voided, 0 as waived, 0 as paid')
            ->unionAll($database->table('invoice_line_taxes')->whereIn('invoice_line_id', $lineKeys)->selectRaw('invoice_line_id, created_at, amount, 0, 0, 0'))
            ->unionAll($database->table('invoice_adjustments')->whereIn('invoice_line_id', $lineKeys)
                ->selectRaw("invoice_line_id, created_at, 0, case when type = 'void' then amount else 0 end, case when type = 'waive' then amount else 0 end, 0"))
            ->unionAll($database->table('payment_allocations')->whereIn('invoice_line_id', $lineKeys)->selectRaw('invoice_line_id, created_at, 0, 0, 0, amount'))
            ->unionAll($database->table('payment_allocations as pa')->join('payment_voids as pv', 'pv.payment_id', '=', 'pa.payment_id')->whereIn('pa.invoice_line_id', $lineKeys)->selectRaw('pa.invoice_line_id, pv.created_at, 0, 0, 0, -pa.amount'))
            ->unionAll($database->table('credits')->whereIn('given_back_of_line_id', $lineKeys)->selectRaw('given_back_of_line_id, created_at, 0, 0, 0, -amount'));
        $window = 'over (partition by e.line_id order by e.at)';
        $sums = $database->table($sessions, 'e')
            ->selectRaw("e.line_id, e.at, sum(e.total) {$window} as total, sum(e.voided) {$window} as voided, sum(e.waived) {$window} as waived, sum(e.paid) {$window} as paid");

        return $database->table($sums, 's')->selectRaw('s.line_id, s.at, '.self::OWED.' as owed');
    }
}
