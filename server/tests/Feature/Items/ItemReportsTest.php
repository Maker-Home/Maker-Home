<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\WorkingTable;
use App\Models\Items\Item;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\ActedBy;
use App\Support\Memberships\MembershipFacts;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The storage reports (docs/design.md SVC-7, REP-1 to REP-3, REP-7): the holdings by state, those expired
 * or ended with their unit still occupied, those expiring soon and the units of each item, each for
 * today and for a past day, with each number as its definition says, and a row about a holder given only
 * to a caller who may see that holder's account. The units of an item count the entries standing on its
 * waitlist, and a run kept before that count was shown reads it, and its total, as empty.
 *
 * Each test builds one item with three units ten days ago: a holding of the first unit, recorded then,
 * had expired by then and its unit was confirmed empty today; the second unit is taken today by a holding
 * paid ten days on; the third by one whose last paid day was yesterday, in its grace.
 */
final class ItemReportsTest extends ItemWaitlistsTestCase
{
    private Item $item;

    /** @var list<ItemUnit> */
    private array $units;

    private RecurringItem $expired;

    private RecurringItem $active;

    private RecurringItem $grace;

    private string $today;

    private string $pastDay;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->subDays(10));
        $this->pastDay = $this->days()->today();
        $this->item = $this->items->item();
        $this->units = [$this->items->unit($this->item), $this->items->unit($this->item), $this->items->unit($this->item)];
        // Paid through 20 days before the past day, so its 14 days of grace ran out 6 days before it.
        $this->expired = $this->holdings->brought($this->people->person(), $this->yearly($this->item), $this->units[0], -20);
        $this->travelBack();
        $this->today = $this->days()->today();
        $this->writer()->confirmEmpty($this->units[0], ActedBy::person($this->people->person()));
        $this->active = $this->holdings->brought($this->people->person(), $this->yearly($this->item), $this->units[1], 10);
        $this->grace = $this->holdings->brought($this->people->person(), $this->yearly($this->item), $this->units[2], -1);
    }

    public function test_the_holdings_by_state_are_as_they_stood_on_the_day(): void
    {
        $this->assertSame([
            $this->holderId($this->expired) => 'ended',
            $this->holderId($this->active) => 'active',
            $this->holderId($this->grace) => 'grace',
        ], $this->cellBy('recurringItemsByState', $this->today, 'state'));
        $this->assertSame([$this->holderId($this->expired) => 'expired'], $this->cellBy('recurringItemsByState', $this->pastDay, 'state'), 'A past day gives only what was on file then, as it stood then.');
        $this->assertSame([$this->holderId($this->grace) => 'grace'], $this->cellBy('recurringItemsByState', $this->today, 'state', ['state' => 'grace']));
        $this->assertSame($this->units[1]->number, $this->cellBy('recurringItemsByState', $this->today, 'unit')[$this->holderId($this->active)]);
    }

    public function test_an_expired_holding_is_listed_with_its_unit_until_the_unit_is_found_empty(): void
    {
        $this->assertSame([], $this->cellBy('expiredItemUnits', $this->today, 'days'), 'Its unit was confirmed empty today.');

        $since = MembershipFacts::addDays($this->pastDay, -20 + 14 + 1);
        $this->assertSame([$this->holderId($this->expired) => $since], $this->cellBy('expiredItemUnits', $this->pastDay, 'since'));
        $this->assertSame([$this->holderId($this->expired) => 6], $this->cellBy('expiredItemUnits', $this->pastDay, 'days'), 'Counted from the first day it stood expired through the day, both counted.');
    }

    public function test_a_holding_whose_ending_was_asked_for_is_listed_from_the_day_after_its_last_paid_day(): void
    {
        $this->writer()->end($this->active);
        $this->travelTo(now()->addDays(14));
        $later = $this->days()->today();

        $this->assertSame([$this->holderId($this->active) => 'ended', $this->holderId($this->grace) => 'expired'], $this->cellBy('expiredItemUnits', $later, 'state'));
        $this->assertSame(MembershipFacts::addDays($this->today, 11), $this->cellBy('expiredItemUnits', $later, 'since')[$this->holderId($this->active)]);
        $this->assertSame(4, $this->cellBy('expiredItemUnits', $later, 'days')[$this->holderId($this->active)]);
    }

    public function test_the_holdings_expiring_soon_keep_to_the_days_ahead(): void
    {
        $this->assertSame([$this->holderId($this->grace), $this->holderId($this->active)], array_keys($this->cellBy('itemsExpiringSoon', $this->today, 'state')), 'The soonest first.');
        $this->assertSame([$this->holderId($this->grace)], array_keys($this->cellBy('itemsExpiringSoon', $this->today, 'state', ['days' => '7'])));
        $this->assertSame([], $this->cellBy('itemsExpiringSoon', $this->pastDay, 'state'), 'On the past day the one on file had expired.');
    }

    public function test_the_units_of_an_item_are_counted_as_they_stood_on_the_day(): void
    {
        $this->assertSame(['units' => 3, 'occupied' => 2, 'free' => 1, 'waiting' => 0], ApiTestCase::withoutTags($this->unitCounts($this->today)));
        $this->assertSame(['units' => 3, 'occupied' => 1, 'free' => 2, 'waiting' => 0], ApiTestCase::withoutTags($this->unitCounts($this->pastDay)));
    }

    public function test_the_waiting_count_is_of_the_entries_standing_at_the_end_of_the_day(): void
    {
        $this->travelTo(now()->subDays(2));
        $day = $this->days()->today();
        $item = $this->fullItem();
        $offered = $this->joined($item, $this->member());
        $this->joined($item, $this->member());
        $this->waitlists()->leave($this->joined($item, $this->member()), ActedBy::system());
        $this->items->unit($item);
        DB::transaction(fn (): int => $this->waitlists()->offer($this->stored(Item::class)->whereKey($item->id)->lockForUpdate()->sole()));
        $this->assertNotNull($this->fresh($offered)->offer_expires_at, 'The first in line is offered the unit added.');
        $this->travelBack();
        $this->joined($item, $this->member());

        $this->assertSame(['units' => 2, 'occupied' => 1, 'free' => 1, 'waiting' => 2], ApiTestCase::withoutTags($this->unitCounts($day, $item)), 'The one offered and the one waiting; not the one that left that day, nor the one made after it.');
        $this->assertSame(['units' => 2, 'occupied' => 1, 'free' => 1, 'waiting' => 3], ApiTestCase::withoutTags($this->unitCounts($this->days()->today(), $item)));
    }

    public function test_a_run_kept_before_the_waiting_count_was_shown_reads_it_as_empty(): void
    {
        $item = $this->fullItem();
        $this->joined($item, $this->member());
        $key = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersItemUnitView, Permission::ReportsReportRunExportPersonalData]);
        $run = (string) $this->callOperation('POST', '/api/v1/reports/itemUnitsByItem/runs', [], $key)->assertStatus(202)->json('id');
        $row = DB::table('report_runs')->where('public_id', $run)->sole();
        $result = json_decode((string) $row->result, true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($result);
        $this->assertIsArray($result['rows']);
        foreach (array_keys($result['rows']) as $place) {
            unset($result['rows'][$place]['c']['waiting']);
        }
        $this->app->make(WorkingStore::class)->write(WorkingTable::ReportRuns, static fn (Builder $runs): int => $runs->where('public_id', $run)->update(['result' => json_encode($result, JSON_THROW_ON_ERROR)]));

        $read = $this->callOperation('GET', '/api/v1/reportRuns/'.$run, null, $key)->assertStatus(200);
        $this->assertAnswersAsDeclared($read);
        $cells = [];
        foreach ((array) $read->json('result.rows') as $answered) {
            $byColumn = array_column((array) $answered['cells'], 'value', 'column');
            if ($byColumn['item'] === $item->name) {
                $cells = $byColumn;
            }
        }
        $this->assertSame(1, $cells['units'] ?? null);
        $this->assertArrayHasKey('waiting', $cells);
        $this->assertNull($cells['waiting']);
        $totals = array_column((array) $read->json('result.totals'), 'value', 'column');
        $this->assertIsInt($totals['units'] ?? null, 'A column with its cells kept is totaled.');
        $this->assertArrayHasKey('waiting', $totals);
        $this->assertNull($totals['waiting'], 'A column whose cells are all empty totals empty.');
    }

    public function test_a_run_for_a_past_day_gives_a_holder_only_to_a_caller_who_sees_their_account(): void
    {
        $sees = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $blind = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);
        $holder = $this->holderId($this->expired);

        $given = $this->callOperation('POST', '/api/v1/reports/expiredItemUnits/runs', ['on' => $this->pastDay], $sees)->assertStatus(202);
        $this->assertAnswersAsDeclared($given);
        $this->assertContains($holder, array_column((array) $given->json('result.rows'), 'personId'));

        $refused = $this->callOperation('POST', '/api/v1/reports/expiredItemUnits/runs', ['on' => $this->pastDay], $blind)->assertStatus(202);
        $this->assertAnswersAsDeclared($refused);
        $this->assertNotContains($holder, array_column((array) $refused->json('result.rows'), 'personId'));
        $this->assertStringNotContainsString($holder, (string) $refused->getContent());

        $this->callOperation('POST', '/api/v1/reports/recurringItemsByState/runs', ['parameters' => ['state' => 'expired']], $blind)
            ->assertStatus(403)->assertJsonPath('error.permission', 'members.membership.view');
        $this->callOperation('POST', '/api/v1/reports/itemUnitsByItem/runs', [], $blind)->assertStatus(403)->assertJsonPath('error.permission', 'members.itemUnit.view');
    }

    public function test_the_four_reports_are_in_the_catalogue(): void
    {
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersItemUnitView]);
        $keys = array_column((array) $this->callOperation('GET', '/api/v1/reports', null, $admin)->assertStatus(200)->json('items'), 'key');

        foreach (['recurringItemsByState', 'expiredItemUnits', 'itemsExpiringSoon', 'itemUnitsByItem'] as $key) {
            $this->assertContains($key, $keys);
        }
    }

    /**
     * One column's cell of each row of a report about this test's holdings, by the holder's public id, in
     * the order the report gives them.
     *
     * @param  string  $key  The report's key.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  string  $column  The column's key.
     * @param  array<string, string>  $parameters  The report's parameters.
     * @return array<string, mixed>
     */
    private function cellBy(string $key, string $day, string $column, array $parameters = []): array
    {
        $mine = array_map(fn (RecurringItem $holding): string => $this->holderId($holding), [$this->expired, $this->active, $this->grace]);
        $cells = [];
        foreach ($this->rowsOf($key, $day, $parameters) as $row) {
            $id = $row->personId?->value;
            if ($id !== null && in_array($id, $mine, true)) {
                $cells[$id] = $row->cells[$column] ?? null;
            }
        }

        return $cells;
    }

    /**
     * The counts of one item in the units report: this test's own where none is given.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  ?Item  $item  The item.
     * @return array<string, mixed>
     */
    private function unitCounts(string $day, ?Item $item = null): array
    {
        $name = ($item ?? $this->item)->name;
        foreach ($this->rowsOf('itemUnitsByItem', $day, []) as $row) {
            if ($row->cells['item'] === $name) {
                return ['units' => $row->cells['units'], 'occupied' => $row->cells['occupied'], 'free' => $row->cells['free'], 'waiting' => $row->cells['waiting']];
            }
        }

        return [];
    }

    /**
     * A report's rows for a day, from its definition.
     *
     * @param  string  $key  The report's key.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  array<string, string>  $parameters  The report's parameters.
     * @return list<ReportRowValues>
     */
    private function rowsOf(string $key, string $day, array $parameters): array
    {
        $definition = $this->app->make(ReportDefinitions::class)->find($key);
        $this->assertNotNull($definition);

        return $definition->rows(new ReportQuery($day, $day, $this->days()->momentOf($day), $parameters), 1000);
    }

    /**
     * A key made through the operation by an admin who holds what it is given and may give it. A key
     * holds exactly the permissions it is given, so it sees a person's account only with the permission
     * that shows it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that names it.
     */
    private function key(array $permissions): array
    {
        $held = [];
        foreach ([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions] as $permission) {
            $held[$permission->value] = $permission;
        }
        [, $admin] = $this->signedIn(array_values($held));
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * The public id of a holding's holder.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    private function holderId(RecurringItem $holding): string
    {
        return $this->stored(Person::class)->whereKey($holding->holder_person_id)->firstOrFail()->public_id;
    }

    /**
     * The organization's days.
     */
    private function days(): MembershipDays
    {
        return $this->app->make(MembershipDays::class);
    }
}
