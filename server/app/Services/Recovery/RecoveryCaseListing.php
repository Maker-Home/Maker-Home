<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Recovery\RecoveryCaseFilter;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The list of cases of failed payments across people (docs/design.md PAY-35, ADM-12, P6): every case, the
 * oldest first, kept to what the filter asks, paged by a sealed cursor; and the list of the cases one person
 * pays for, the newest first, kept to standings the same way (PAY-22, POR-6).
 *
 * Every filter but standing is a condition of the query: the type, the day the case's first line was due,
 * whether a personal contact was logged, and whether a hold is in force today, each read from the records
 * when asked. Where a case stands is derived when asked, so a list kept to standings reads cases in
 * batches, each read in a fixed number of statements ({@see RecoveryReader::standingsOf()}), and keeps
 * those that stand so, until it has a page or has read {@see SCAN_LIMIT} cases; it then gives the page it
 * has, perhaps short, with a cursor to read on from.
 */
final readonly class RecoveryCaseListing
{
    /** The most cases one call reads to find a page kept to standings. */
    public const int SCAN_LIMIT = 1000;

    /** The fewest cases read in one batch. */
    private const int SMALLEST_BATCH = 100;

    /** The SQL of the day a case's first line was due, in a query of `recovery_cases`. */
    private const string DUE_ON = '(SELECT invoices.due_on FROM recovery_case_lines JOIN invoice_lines ON invoice_lines.id = recovery_case_lines.invoice_line_id JOIN invoices ON invoices.id = invoice_lines.invoice_id WHERE recovery_case_lines.recovery_case_id = recovery_cases.id ORDER BY recovery_case_lines.id LIMIT 1)';

    /**
     * @param  CursorPager  $pager  Seals and opens cursors.
     * @param  RecoveryReader  $reader  Where each case stands.
     * @param  MembershipDays  $days  Today, which a hold's day is held to.
     */
    public function __construct(
        private CursorPager $pager,
        private RecoveryReader $reader,
        private MembershipDays $days,
    ) {}

    /**
     * One page of the cases, the oldest first.
     *
     * @param  RecoveryCaseFilter  $filter  What the list is kept to.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<RecoveryCase>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(RecoveryCaseFilter $filter, PageRequest $page): Page|Refusal
    {
        $query = $this->query($filter);
        if ($filter->standings === []) {
            /** @var Builder<Model> $query The pager takes any model's query. */
            /** @var Page<RecoveryCase>|Refusal */
            return $this->pager->page($query, $page);
        }

        return $this->pageByStanding($query, $filter->standings, $page);
    }

    /**
     * One page of the cases a person pays for, the newest first, kept to standings where any are named,
     * as the list across people is kept to them. The caller has been allowed the person already.
     *
     * @param  Person  $payer  The payer.
     * @param  list<RecoveryCaseStanding>  $standings  Only cases that stand so now; every case where empty.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<RecoveryCase>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function ofPayer(Person $payer, array $standings, PageRequest $page): Page|Refusal
    {
        if ($standings === []) {
            return $this->reader->casesOf($payer, $page);
        }

        return $this->pageByStanding($this->reader->casesOfQuery($payer), $standings, $page);
    }

    /**
     * The cases the filter keeps but for standing, the oldest first.
     *
     * @param  RecoveryCaseFilter  $filter  The filter.
     * @return Builder<RecoveryCase>
     */
    private function query(RecoveryCaseFilter $filter): Builder
    {
        $query = RecoveryCase::query();
        if ($filter->types !== []) {
            $query->whereIn('type', array_map(static fn (InvoiceLineType $type): string => $type->value, $filter->types));
        }
        if ($filter->from !== null) {
            $query->whereRaw(self::DUE_ON.' >= ?', [$filter->from]);
        }
        if ($filter->until !== null) {
            $query->whereRaw(self::DUE_ON.' <= ?', [$filter->until]);
        }
        if ($filter->contacted !== null) {
            $contacted = static function (QueryBuilder $notes): void {
                $notes->selectRaw('1')->from('recovery_case_notes')->whereColumn('recovery_case_notes.recovery_case_id', 'recovery_cases.id')->where('recovery_case_notes.contact', true);
            };
            $filter->contacted ? $query->whereExists($contacted) : $query->whereNotExists($contacted);
        }
        if ($filter->held !== null) {
            $today = $this->days->today();
            $held = static function (QueryBuilder $holds) use ($today): void {
                $holds->selectRaw('1')->from('recovery_holds')->whereColumn('recovery_holds.recovery_case_id', 'recovery_cases.id')->whereNull('recovery_holds.released_at')
                    ->where(static fn (QueryBuilder $day): QueryBuilder => $day->whereNull('recovery_holds.expected_payment_on')->orWhere('recovery_holds.expected_payment_on', '>=', $today));
            };
            $filter->held ? $query->whereExists($held) : $query->whereNotExists($held);
        }

        return $query->orderBy('id');
    }

    /**
     * One page of a query's cases that stand as the filter asks now.
     *
     * @param  Builder<RecoveryCase>  $query  The query, filtered and ordered.
     * @param  list<RecoveryCaseStanding>  $standings  The standings kept.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<RecoveryCase>|Refusal
     */
    private function pageByStanding(Builder $query, array $standings, PageRequest $page): Page|Refusal
    {
        $cursor = null;
        if ($page->cursor !== null) {
            $cursor = $this->pager->open($page->cursor);
            if ($cursor === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $kept = [];
        $read = 0;
        while (true) {
            $chunk = min(self::SCAN_LIMIT - $read, max($page->limit, self::SMALLEST_BATCH));
            try {
                $paginator = (clone $query)->cursorPaginate($chunk, ['*'], 'cursor', $cursor);
            } catch (\UnexpectedValueException) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
            /** @var list<RecoveryCase> $rows */
            $rows = array_values($paginator->items());
            $read += count($rows);
            $standingOf = $this->reader->standingsOf($rows);
            foreach ($rows as $index => $case) {
                if (! in_array($standingOf[$case->id] ?? null, $standings, true)) {
                    continue;
                }
                $kept[] = $case;
                if (count($kept) === $page->limit) {
                    $last = $index === count($rows) - 1 && ! $paginator->hasMorePages();

                    return new Page($kept, $last ? null : $this->pager->seal($this->pager->cursorAfter($paginator, $case)));
                }
            }
            $next = $paginator->hasMorePages() && $rows !== [] ? $this->pager->cursorAfter($paginator, $rows[count($rows) - 1]) : null;
            if ($next === null) {
                return new Page($kept, null);
            }
            if ($read >= self::SCAN_LIMIT) {
                return new Page($kept, $this->pager->seal($next));
            }
            $cursor = $next;
        }
    }
}
