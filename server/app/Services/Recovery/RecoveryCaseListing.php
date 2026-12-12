<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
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
 * Every filter is applied before the page is cut (docs/design.md API-5). Every filter but standing is a
 * condition of the query: the type, the day the case's first line was due, whether a personal contact was
 * logged, and whether a hold is in force today, each read from the records when asked. Where a case stands
 * is decided by one function ({@see RecoveryReader::standingsOf()}), so a list kept to standings asks it of
 * every candidate the other filters keep, {@see BATCH} at a time, each batch in a fixed number of
 * statements, before the page; the row keys of the cases that stand so are then a condition of the query,
 * which is paged as any other. The candidates are narrowed in SQL by the one stored fact the function reads
 * first: a case an admin closed is ended whatever else is true of it
 * ({@see RecoveryReader::standingFrom()}), so where ended is not asked a closed case is no candidate, and
 * the cases closed over the years cost a list of open cases nothing. The candidates stay a superset, and
 * the function decides each.
 */
final readonly class RecoveryCaseListing
{
    /** How many cases where each stands is asked of at once. */
    private const int BATCH = 500;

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
     * @return Page<RecoveryCase>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(RecoveryCaseFilter $filter, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($filter);

        /** @var Page<RecoveryCase>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where a case stands in the list of cases across people (docs/design.md ADM-1, PAY-35): the cases on
     * either side, its place and the total, placed by its own row whether or not the filter keeps it now.
     *
     * @param  RecoveryCaseFilter  $filter  What the list is kept to.
     * @param  RecoveryCase  $case  The case.
     * @return Neighbors<RecoveryCase>
     */
    public function neighbors(RecoveryCaseFilter $filter, RecoveryCase $case): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($filter);

        /** @var Neighbors<RecoveryCase> */
        return $this->pager->neighbors($query, $case);
    }

    /**
     * One page of the cases a person pays for, the newest first, kept to standings where any are named,
     * as the list across people is kept to them. The caller has been allowed the person already.
     *
     * @param  Person  $payer  The payer.
     * @param  list<RecoveryCaseStanding>  $standings  Only cases that stand so now; every case where empty.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<RecoveryCase>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function ofPayer(Person $payer, array $standings, PageRequest $page): Page|Refusal
    {
        if ($standings === []) {
            return $this->reader->casesOf($payer, $page);
        }

        /** @var Builder<Model> $kept The pager takes any model's query. */
        $kept = $this->keptToStandings($this->reader->casesOfQuery($payer), $standings);

        /** @var Page<RecoveryCase>|Refusal */
        return $this->pager->page($kept, $page);
    }

    /**
     * The list of cases across people, as a page of it and a case's neighbors both read it: the cases the
     * filter keeps, the oldest first by row key, which holds no null and makes the order total. Where
     * standings are named, the cases that stand so now are worked out first and are a condition of the query.
     *
     * @param  RecoveryCaseFilter  $filter  What the list is kept to.
     * @return Builder<RecoveryCase>
     */
    private function listQuery(RecoveryCaseFilter $filter): Builder
    {
        $query = $this->query($filter);

        return $filter->standings === [] ? $query : $this->keptToStandings($query, $filter->standings);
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
     * A query's cases that stand as the filter asks now: where every case of the query stands is asked
     * first, and the cases that stand so are a condition of the query, which is then paged or placed as any
     * other.
     *
     * @param  Builder<RecoveryCase>  $query  The query, filtered and ordered.
     * @param  list<RecoveryCaseStanding>  $standings  The standings kept.
     * @return Builder<RecoveryCase>
     */
    private function keptToStandings(Builder $query, array $standings): Builder
    {
        $keys = $this->keysStanding($query, $standings);

        return $query->whereRaw('recovery_cases.id = any(?::bigint[])', ['{'.implode(',', $keys).'}']);
    }

    /**
     * The row keys of a query's cases that stand one of some ways now, asked of every candidate of the
     * query {@see BATCH} at a time, in the order of their keys: every case of the query, but a closed one
     * where ended is not asked.
     *
     * @param  Builder<RecoveryCase>  $query  The query, filtered; it is not changed.
     * @param  list<RecoveryCaseStanding>  $standings  The standings kept.
     * @return list<int>
     */
    private function keysStanding(Builder $query, array $standings): array
    {
        $candidates = clone $query;
        if (! in_array(RecoveryCaseStanding::Ended, $standings, true)) {
            // A closed case is ended whatever else is true of it: it can stand no other way.
            $candidates->whereNotExists(static function (QueryBuilder $closures): void {
                $closures->selectRaw('1')->from('recovery_closures')->whereColumn('recovery_closures.recovery_case_id', 'recovery_cases.id');
            });
        }
        $keys = [];
        $after = 0;
        do {
            /** @var list<RecoveryCase> $batch */
            $batch = array_values((clone $candidates)->reorder()->where('recovery_cases.id', '>', $after)->orderBy('recovery_cases.id')->limit(self::BATCH)->get()->all());
            foreach ($this->reader->standingsOf($batch) as $key => $standing) {
                if (in_array($standing, $standings, true)) {
                    $keys[] = $key;
                }
            }
            $after = $batch === [] ? $after : $batch[count($batch) - 1]->id;
        } while (count($batch) === self::BATCH);

        return $keys;
    }
}
