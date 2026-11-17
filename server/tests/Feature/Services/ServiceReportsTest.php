<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Services\Service;
use App\Models\Services\ServiceHolding;
use App\Models\Services\ServiceUnit;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\Memberships\MembershipFacts;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The storage reports (docs/design.md SVC-7, REP-1 to REP-3, REP-7): the holdings by state, those expired
 * or ended with their unit still occupied, those expiring soon and the units of each service, each for
 * today and for a past day, with each number as its definition says, and a row about a holder given only
 * to a caller who may see that holder's account.
 *
 * Each test builds one service with three units ten days ago: a holding of the first unit, recorded then,
 * had expired by then and its unit was confirmed empty today; the second unit is taken today by a holding
 * paid ten days on; the third by one whose last paid day was yesterday, in its grace.
 */
final class ServiceReportsTest extends ServiceHoldingsTestCase
{
    private Service $service;

    /** @var list<ServiceUnit> */
    private array $units;

    private ServiceHolding $expired;

    private ServiceHolding $active;

    private ServiceHolding $grace;

    private string $today;

    private string $pastDay;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->subDays(10));
        $this->pastDay = $this->days()->today();
        $this->service = $this->services->service();
        $this->units = [$this->services->unit($this->service), $this->services->unit($this->service), $this->services->unit($this->service)];
        // Paid through 20 days before the past day, so its 14 days of grace ran out 6 days before it.
        $this->expired = $this->holdings->brought($this->people->person(), $this->yearly($this->service), $this->units[0], -20);
        $this->travelBack();
        $this->today = $this->days()->today();
        $this->writer()->confirmEmpty($this->units[0], $this->people->person());
        $this->active = $this->holdings->brought($this->people->person(), $this->yearly($this->service), $this->units[1], 10);
        $this->grace = $this->holdings->brought($this->people->person(), $this->yearly($this->service), $this->units[2], -1);
    }

    public function test_the_holdings_by_state_are_as_they_stood_on_the_day(): void
    {
        $this->assertSame([
            $this->holderId($this->expired) => 'ended',
            $this->holderId($this->active) => 'active',
            $this->holderId($this->grace) => 'grace',
        ], $this->cellBy('serviceHoldingsByState', $this->today, 'state'));
        $this->assertSame([$this->holderId($this->expired) => 'expired'], $this->cellBy('serviceHoldingsByState', $this->pastDay, 'state'), 'A past day gives only what was on file then, as it stood then.');
        $this->assertSame([$this->holderId($this->grace) => 'grace'], $this->cellBy('serviceHoldingsByState', $this->today, 'state', ['state' => 'grace']));
        $this->assertSame($this->units[1]->number, $this->cellBy('serviceHoldingsByState', $this->today, 'unit')[$this->holderId($this->active)]);
    }

    public function test_an_expired_holding_is_listed_with_its_unit_until_the_unit_is_found_empty(): void
    {
        $this->assertSame([], $this->cellBy('expiredServiceUnits', $this->today, 'days'), 'Its unit was confirmed empty today.');

        $since = MembershipFacts::addDays($this->pastDay, -20 + 14 + 1);
        $this->assertSame([$this->holderId($this->expired) => $since], $this->cellBy('expiredServiceUnits', $this->pastDay, 'since'));
        $this->assertSame([$this->holderId($this->expired) => 6], $this->cellBy('expiredServiceUnits', $this->pastDay, 'days'), 'Counted from the first day it stood expired through the day, both counted.');
    }

    public function test_a_holding_whose_ending_was_asked_for_is_listed_from_the_day_after_its_last_paid_day(): void
    {
        $this->writer()->end($this->active);
        $this->travelTo(now()->addDays(14));
        $later = $this->days()->today();

        $this->assertSame([$this->holderId($this->active) => 'ended', $this->holderId($this->grace) => 'expired'], $this->cellBy('expiredServiceUnits', $later, 'state'));
        $this->assertSame(MembershipFacts::addDays($this->today, 11), $this->cellBy('expiredServiceUnits', $later, 'since')[$this->holderId($this->active)]);
        $this->assertSame(4, $this->cellBy('expiredServiceUnits', $later, 'days')[$this->holderId($this->active)]);
    }

    public function test_the_holdings_expiring_soon_keep_to_the_days_ahead(): void
    {
        $this->assertSame([$this->holderId($this->grace), $this->holderId($this->active)], array_keys($this->cellBy('servicesExpiringSoon', $this->today, 'state')), 'The soonest first.');
        $this->assertSame([$this->holderId($this->grace)], array_keys($this->cellBy('servicesExpiringSoon', $this->today, 'state', ['days' => '7'])));
        $this->assertSame([], $this->cellBy('servicesExpiringSoon', $this->pastDay, 'state'), 'On the past day the one on file had expired.');
    }

    public function test_the_units_of_a_service_are_counted_as_they_stood_on_the_day(): void
    {
        $this->assertSame(['units' => 3, 'occupied' => 2, 'free' => 1], $this->unitCounts($this->today));
        $this->assertSame(['units' => 3, 'occupied' => 1, 'free' => 2], $this->unitCounts($this->pastDay));
    }

    public function test_a_run_for_a_past_day_gives_a_holder_only_to_a_caller_who_sees_their_account(): void
    {
        $sees = $this->key([Permission::ReportsReportRun, Permission::MembersServiceHoldingList, Permission::MembersPersonView, Permission::ReportsPersonalDataExport, Permission::MembersMembershipView]);
        $blind = $this->key([Permission::ReportsReportRun, Permission::MembersServiceHoldingList, Permission::MembersPersonView, Permission::ReportsPersonalDataExport]);
        $holder = $this->holderId($this->expired);

        $given = $this->callOperation('POST', '/api/v1/reports/expiredServiceUnits/runs', ['on' => $this->pastDay], $sees)->assertStatus(202);
        $this->assertAnswersAsDeclared($given);
        $this->assertContains($holder, array_column((array) $given->json('result.rows'), 'personId'));

        $refused = $this->callOperation('POST', '/api/v1/reports/expiredServiceUnits/runs', ['on' => $this->pastDay], $blind)->assertStatus(202);
        $this->assertAnswersAsDeclared($refused);
        $this->assertNotContains($holder, array_column((array) $refused->json('result.rows'), 'personId'));
        $this->assertStringNotContainsString($holder, (string) $refused->getContent());

        $this->callOperation('POST', '/api/v1/reports/serviceHoldingsByState/runs', ['parameters' => ['state' => 'expired']], $blind)
            ->assertStatus(403)->assertJsonPath('error.permission', 'members.membership.view');
        $this->callOperation('POST', '/api/v1/reports/serviceUnitsByService/runs', [], $blind)->assertStatus(403)->assertJsonPath('error.permission', 'members.serviceUnit.view');
    }

    public function test_the_four_reports_are_in_the_catalogue(): void
    {
        [, $admin] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersServiceHoldingList, Permission::MembersServiceUnitView]);
        $keys = array_column((array) $this->callOperation('GET', '/api/v1/reports', null, $admin)->assertStatus(200)->json('items'), 'key');

        foreach (['serviceHoldingsByState', 'expiredServiceUnits', 'servicesExpiringSoon', 'serviceUnitsByService'] as $key) {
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
        $mine = array_map(fn (ServiceHolding $holding): string => $this->holderId($holding), [$this->expired, $this->active, $this->grace]);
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
     * The counts of this test's service in the units report.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return array<string, mixed>
     */
    private function unitCounts(string $day): array
    {
        foreach ($this->rowsOf('serviceUnitsByService', $day, []) as $row) {
            if ($row->cells['service'] === $this->service->name) {
                return ['units' => $row->cells['units'], 'occupied' => $row->cells['occupied'], 'free' => $row->cells['free']];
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
        foreach ([Permission::SystemIntegrationKeyManage, ...$permissions] as $permission) {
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
     * @param  ServiceHolding  $holding  The holding.
     */
    private function holderId(ServiceHolding $holding): string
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
