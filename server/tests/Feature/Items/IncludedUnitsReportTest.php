<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\IncludedUnitType;
use App\Models\Items\Item;
use App\Models\Items\RecurringItem;
use App\Models\Items\UnitRelease;
use App\Services\Items\Items;
use App\Services\Items\Reports\IncludedUnitsReport;
use App\Services\Memberships\MembershipDays;
use App\Support\Items\IncludedUnitInput;
use App\Support\Items\ItemChange;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The units included by plan, role and certification (docs/design.md SVC-11, REP-1, REP-2, REP-4): one
 * row for each row of an item's included units, by type and then name, each with its units and the
 * holdings held under it on the day, as they stood at that day's end, a holding whose unit was found empty
 * no more; a row taken off is listed only for a day something was held under it, and a row only from the
 * day it was added; a row with nothing held is listed with nought; it is run only with the
 * permission that manages items, its rows name nobody, and its statements do not grow with its rows.
 *
 * The run's database keeps what other tests left, so each test reads the rows of its own items alone.
 */
final class IncludedUnitsReportTest extends IncludedSourcesTestCase
{
    public function test_a_plan_s_a_role_s_and_a_certification_s_row_each_count_what_is_held_under_them(): void
    {
        $plan = $this->fixture->plan(4);
        $role = $this->role();
        $certification = $this->certification(null, 0, 0);
        $item = $this->numberedItem([
            new IncludedUnitInput(IncludedUnitType::Certification, $certification->public_id, 1),
            new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 2),
            new IncludedUnitInput(IncludedUnitType::Plan, $plan->public_id, 3),
        ]);
        [$member] = $this->onPlan($plan);
        [$second] = $this->onPlan($plan);
        $steward = $this->member();
        $this->holds($steward, $role);
        $instructor = $this->member();
        $this->certified($instructor, $certification, $this->dayOf(0));
        foreach ([$member, $second, $steward, $instructor] as $holder) {
            $this->assertNull($this->take($holder, $item)->charge, 'Each is included.');
        }

        $this->assertSame([
            ['Plan', $plan->name, 3, 2],
            ['Role', $role->name, 2, 1],
            ['Certification', $certification->name, 1, 1],
        ], $this->rowsFor($item, $this->dayOf(0)), 'A plan, a role, then a certification, each with its own count.');
    }

    public function test_a_holding_counts_for_a_day_its_term_covers_and_not_before_it_was_made_or_after_its_term_ended(): void
    {
        $plan = $this->fixture->plan(4);
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Plan, $plan->public_id, 1)]);
        [$member] = $this->onPlan($plan);
        $this->assertInstanceOf(RecurringItem::class, $this->take($member, $item)->holding);

        $this->assertSame([['Plan', $plan->name, 1, 1]], $this->rowsFor($item, $this->dayOf(0)), 'Today.');
        $this->assertSame([], $this->rowsFor($item, $this->dayOf(-1)), 'The day before it was made, the row was not there.');
        $this->onDay(21);
        $this->assertSame([['Plan', $plan->name, 1, 0]], $this->rowsFor($item, $this->dayOf(21)), 'Its term ended the day before.');
        $this->assertSame([['Plan', $plan->name, 1, 1]], $this->rowsFor($item, $this->dayOf(20)), 'A past day its term covered.');
    }

    public function test_a_row_taken_off_is_listed_only_for_a_day_something_was_held_under_it_and_one_with_nothing_held_shows_nought(): void
    {
        $role = $this->role();
        $other = $this->role();
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1)]);
        $steward = $this->member();
        $this->holds($steward, $role);
        $this->assertNull($this->take($steward, $item)->charge);
        $this->setRows($item, [new IncludedUnitInput(IncludedUnitType::Role, $other->public_id, 1)]);

        $this->assertSame(self::byName([['Role', $other->name, 1, 0], ['Role', $role->name, 1, 1]]), $this->rowsFor($item, $this->dayOf(0)), 'Taken off, it is listed while held under, by name; the row offered with nothing held shows nought.');
        $this->assertSame([], $this->rowsFor($item, $this->dayOf(-1)), 'On a day nothing was held under it, it is not listed, nor the row added after that day.');
    }

    public function test_a_holding_whose_unit_was_found_empty_is_not_held_from_then_on(): void
    {
        $role = $this->role();
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1)]);
        $steward = $this->member();
        $this->holds($steward, $role);
        $holding = $this->take($steward, $item)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->onDay(1);
        $this->assertSame([['Role', $role->name, 1, 1]], $this->rowsFor($item, $this->dayOf(1)), 'Its term covers the day.');

        // An admin confirms the unit empty only once every term of its holding has passed, so the release is
        // written here as a row, to hold the report to the one decider's rule alone: a released holding is
        // counted against no row.
        DB::transaction(static fn (): bool => (new UnitRelease(['item_unit_id' => $holding->item_unit_id, 'recurring_item_id' => $holding->id, 'confirmed_at' => CarbonImmutable::now()]))->save());

        $this->assertSame([['Role', $role->name, 1, 0]], $this->rowsFor($item, $this->dayOf(1)), 'Found empty, it holds nothing.');
        $this->assertSame([['Role', $role->name, 1, 1]], $this->rowsFor($item, $this->dayOf(0)), 'A day before it was found empty, it was held.');
    }

    public function test_it_is_run_only_with_the_permission_that_manages_items_and_its_rows_name_nobody(): void
    {
        $role = $this->role();
        $item = $this->numberedItem([new IncludedUnitInput(IncludedUnitType::Role, $role->public_id, 1)]);

        [, $without] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        $this->callOperation('POST', '/api/v1/reports/includedUnits/runs', [], $without)
            ->assertStatus(403)->assertJsonPath('error.permission', Permission::MembersItemEdit->value);

        [, $with] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersItemEdit]);
        $given = $this->callOperation('POST', '/api/v1/reports/includedUnits/runs', [], $with)->assertStatus(202);
        $this->assertAnswersAsDeclared($given);
        $mine = [];
        foreach ((array) $given->json('result.rows') as $row) {
            $cells = array_column((array) $row['cells'], 'value', 'column');
            if ($cells['item'] === $item->name) {
                $mine[] = [$row['personId'], $cells['type'], $cells['includedWith'], $cells['units'], $cells['held']];
            }
        }
        $this->assertSame([[null, 'Role', $role->name, 1, 0]], $mine);
    }

    public function test_its_statements_are_the_same_for_one_row_of_each_type_and_for_twenty_rows(): void
    {
        $plans = [$this->fixture->plan(1), $this->fixture->plan(1)];
        $roles = [$this->role(), $this->role()];
        $certifications = [$this->certification(null, 0, 0), $this->certification(null, 0, 0)];
        $this->numberedItem([
            new IncludedUnitInput(IncludedUnitType::Plan, $plans[0]->public_id, 1),
            new IncludedUnitInput(IncludedUnitType::Role, $roles[0]->public_id, 1),
            new IncludedUnitInput(IncludedUnitType::Certification, $certifications[0]->public_id, 1),
        ]);
        $few = $this->statementsOf();

        $rows = [];
        foreach ([[IncludedUnitType::Plan, $plans], [IncludedUnitType::Role, $roles], [IncludedUnitType::Certification, $certifications]] as [$type, $records]) {
            foreach ($records as $record) {
                $rows[] = new IncludedUnitInput($type, $record->public_id, 1);
            }
        }
        for ($made = 0; $made < 3; $made++) {
            $this->numberedItem($rows);
        }
        $this->numberedItem(array_slice($rows, 0, 2));

        $this->assertSame($few, $this->statementsOf(), 'Twenty more rows read in the same statements.');
        $this->assertLessThanOrEqual(5, $few);
    }

    /**
     * The rows of one item in the report for a day, each its type, what it is included with, its units
     * and what was held under it.
     *
     * @param  Item  $item  The item.
     * @param  string  $day  The day, `Y-m-d`.
     * @return list<array{0: mixed, 1: mixed, 2: mixed, 3: mixed}>
     */
    private function rowsFor(Item $item, string $day): array
    {
        $rows = [];
        foreach ($this->app->make(IncludedUnitsReport::class)->rows($this->dayQuery($day), 1000) as $row) {
            if ($row->cells['item'] === $item->name) {
                $this->assertNull($row->personId);
                $rows[] = [$row->cells['type'], $row->cells['includedWith'], $row->cells['units'], $row->cells['held']];
            }
        }

        return $rows;
    }

    /**
     * Rows sorted by what they are included with, as the report sorts the rows of one item and type.
     *
     * @param  list<array{0: mixed, 1: mixed, 2: mixed, 3: mixed}>  $rows  The rows.
     * @return list<array{0: mixed, 1: mixed, 2: mixed, 3: mixed}>
     */
    private static function byName(array $rows): array
    {
        usort($rows, static fn (array $one, array $other): int => (string) $one[1] <=> (string) $other[1]);

        return $rows;
    }

    /**
     * How many statements the report runs for today.
     */
    private function statementsOf(): int
    {
        $query = $this->dayQuery($this->dayOf(0));
        $report = $this->app->make(IncludedUnitsReport::class);
        $statements = 0;
        DB::listen(static function () use (&$statements): void {
            $statements++;
        });
        $before = $statements;
        $report->rows($query, 1000);

        return $statements - $before;
    }

    /**
     * The query of a day, read at its end.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    private function dayQuery(string $day): ReportQuery
    {
        return new ReportQuery($day, $day, $this->app->make(MembershipDays::class)->momentOf($day));
    }

    /**
     * Set an item's included units whole.
     *
     * @param  Item  $item  The item.
     * @param  list<IncludedUnitInput>  $rows  Its rows.
     */
    private function setRows(Item $item, array $rows): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Items::class)->change($item, new ItemChange(includedUnits: $rows)));
    }
}
