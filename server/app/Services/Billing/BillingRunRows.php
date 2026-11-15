<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Billing\BillingRunOutcome;
use App\Enums\WorkingTable;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Billing\BillingRunRow;
use App\Support\People\PersonMerge;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The rows of the billing runs (docs/design.md PAY-33; the working table `billing_run_rows`): for each day
 * and each payer asked about, what the schedule did, the invoice and the charge it made, and why it did
 * what it did, in words for an admin. A payer has one row a day: asking again writes it again, but a row
 * that says what fell due was held never takes the place of one that says what was done. What a charge
 * came to is read from the charge, never kept here. A merge of two people moves the merged person's rows
 * to the person kept.
 */
final readonly class BillingRunRows implements PersonReferenceHolder
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes and reads the table.
     * @param  CursorPager  $pager  Pages the rows.
     * @param  ClockInterface  $clock  When a row is written.
     * @param  PublicIdGenerator  $ids  Each row's own id, by which a merge names the rows it moves.
     */
    public function __construct(
        private WorkingStore $store,
        private CursorPager $pager,
        private ClockInterface $clock,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * Write what the schedule did for a payer on a day.
     *
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  Person  $payer  The payer.
     * @param  BillingRunOutcome  $outcome  What it did.
     * @param  ?string  $invoiceId  The public id of the invoice it raised or found; null for none.
     * @param  ?string  $chargeId  The public id of the charge it ordered or found; null for none.
     * @param  string  $words  Why, in words for an admin.
     */
    public function write(string $onDay, Person $payer, BillingRunOutcome $outcome, ?string $invoiceId, ?string $chargeId, string $words): void
    {
        $this->store->statement(
            WorkingTable::BillingRunRows,
            'INSERT INTO billing_run_rows (public_id, on_day, payer_person_id, outcome, invoice_id, charge_id, words, written_at) VALUES (?, ?::date, ?, ?, ?, ?, ?, ?::timestamptz) '
            .'ON CONFLICT (on_day, payer_person_id) DO UPDATE SET outcome = EXCLUDED.outcome, invoice_id = EXCLUDED.invoice_id, charge_id = EXCLUDED.charge_id, '
            .'words = EXCLUDED.words, written_at = EXCLUDED.written_at WHERE EXCLUDED.outcome <> ? OR billing_run_rows.outcome = ?',
            [$this->ids->next()->value, $onDay, $payer->id, $outcome->value, $invoiceId, $chargeId, $words, $this->moment(), BillingRunOutcome::LeftOut->value, BillingRunOutcome::LeftOut->value],
        );
    }

    /**
     * One page of the rows of the days from one day to another, both included, in the order they were
     * first written.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`.
     * @param  PageRequest  $page  The page.
     * @return Page<BillingRunRow>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function between(string $from, string $to, PageRequest $page): Page|Refusal
    {
        $query = $this->store->table(WorkingTable::BillingRunRows)
            ->join('people', 'people.id', '=', 'billing_run_rows.payer_person_id')
            ->whereBetween('billing_run_rows.on_day', [$from, $to])
            ->orderBy('billing_run_rows.id')
            ->select(['billing_run_rows.id', 'billing_run_rows.on_day', 'people.public_id as payer_id', 'billing_run_rows.outcome', 'billing_run_rows.invoice_id', 'billing_run_rows.charge_id', 'billing_run_rows.words']);
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        $rows = [];
        foreach ($found->items as $row) {
            $row = (array) $row;
            $rows[] = new BillingRunRow(
                (string) $row['on_day'],
                (string) $row['payer_id'],
                BillingRunOutcome::from((string) $row['outcome']),
                $row['invoice_id'] === null ? null : (string) $row['invoice_id'],
                $row['charge_id'] === null ? null : (string) $row['charge_id'],
                (string) $row['words'],
            );
        }

        return new Page($rows, $found->nextCursor);
    }

    /**
     * What the schedule did for a payer on a day; null where it wrote nothing.
     *
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  Person  $payer  The payer.
     */
    public function of(string $onDay, Person $payer): ?BillingRunOutcome
    {
        $outcome = $this->store->table(WorkingTable::BillingRunRows)->where('on_day', $onDay)->where('payer_person_id', $payer->id)->value('outcome');

        return is_string($outcome) ? BillingRunOutcome::from($outcome) : null;
    }

    /**
     * A row names its payer and nothing a merge could refuse.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the merged person's rows to the person kept; a day both have a row for keeps the kept person's.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->store->statement(
            WorkingTable::BillingRunRows,
            'DELETE FROM billing_run_rows WHERE payer_person_id = ? AND on_day IN (SELECT on_day FROM billing_run_rows WHERE payer_person_id = ?)',
            [$merge->from->id, $merge->to->id],
        );
        $this->store->statement(WorkingTable::BillingRunRows, 'UPDATE billing_run_rows SET payer_person_id = ? WHERE payer_person_id = ?', [$merge->to->id, $merge->from->id]);
    }

    /**
     * Now, as the database is given it.
     */
    private function moment(): string
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT_FORMAT);
    }
}
