<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Area as CatalogueArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Jobs\Reports\RunHeavyReport;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Areas\Areas;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Reports\ReportDefinitions;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Reports\ReportQuery;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;

/**
 * Members not seen for a while (docs/design.md REP-4, ACC-13), run through the engine as a client runs it
 * and worked by its job: a member whose last entry is inside the days is not listed, one whose last entry
 * is before them is, with its day and the days since, and one never seen is listed first; a person who is
 * no member is not listed; a steward kept to some areas is refused it; and the same statements are read
 * for more members as for fewer. Other tests leave people of their own, so a row is looked for by its id.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class MembersNotSeenReportTest extends ReportsTestCase
{
    /** How many people the memberships' reports read together. */
    private const int BATCH = 500;

    #[Group('slow')]
    public function test_members_whose_last_entry_is_before_the_days_or_who_have_none_are_listed(): void
    {
        $area = $this->place();
        [$seen, $gone, $never] = [$this->member(), $this->member(), $this->member()];
        $nonmember = $this->people->person();
        $this->entered($seen, $area, 5);
        $this->entered($gone, $area, 100);
        $this->entered($gone, $area, 2, AccessAction::Ask);
        $this->entered($never, $area, 2, AccessAction::Ask);
        [, $reader] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::AccessAccessRecordView, Permission::AccessToolSessionView, Permission::MembersMembershipView, Permission::MembersReferralView]);
        $plan = $this->planOf($gone);

        $rows = $this->runHeavy(['on' => $this->days()->today()], $reader);

        $this->assertArrayNotHasKey($seen->public_id, $rows, 'Seen inside the 90 days.');
        $this->assertArrayNotHasKey($nonmember->public_id, $rows, 'No member.');
        $this->assertSame(['displayName' => $gone->display_name, 'plan' => $plan, 'lastEntry' => $this->days()->dayOf(now()->subDays(100)), 'daysSince' => 100], $rows[$gone->public_id] ?? null);
        $this->assertSame(['displayName' => $never->display_name, 'plan' => $this->planOf($never), 'lastEntry' => null, 'daysSince' => null], $rows[$never->public_id] ?? null);
        $order = array_keys($rows);
        $this->assertLessThan(array_search($gone->public_id, $order, true), array_search($never->public_id, $order, true), 'Those never seen come first.');
    }

    public function test_a_steward_of_some_areas_is_refused(): void
    {
        [$person, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView]);
        $levels = [];
        foreach (CatalogueArea::cases() as $area) {
            $levels[$area->value] = $area === CatalogueArea::Access ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Steward '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $this->place()->public_id)));

        $this->callOperation('POST', '/api/v1/reports/membersNotSeen/runs', ['on' => $this->days()->today()], $headers)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.record.view');
    }

    #[Group('slow')]
    public function test_it_reads_the_same_statements_for_more_members(): void
    {
        $this->keepInOneBatch(6);
        $area = $this->place();
        $this->entered($this->member(), $area, 100);
        $this->member();
        $definition = $this->app->make(ReportDefinitions::class)->find('membersNotSeen');
        $this->assertNotNull($definition);
        $query = new ReportQuery($this->days()->today(), $this->days()->today(), $this->days()->now());
        $definition->rows($query, 10_000);
        $few = $this->statementsOf(static fn (): array => $definition->rows($query, 10_000));
        foreach (range(1, 2) as $more) {
            $this->entered($this->member(), $area, 100);
            $this->member();
        }

        $this->assertSame($few, $this->statementsOf(static fn (): array => $definition->rows($query, 10_000)), 'More members take no read of their own.');
    }

    /**
     * A person in good standing on a plan of their own.
     */
    private function member(): Person
    {
        $person = $this->people->person();
        $this->fixture->inGoodStanding(holder: $person);

        return $person;
    }

    /**
     * The name of the plan of a person's membership.
     *
     * @param  Person  $person  The holder.
     */
    private function planOf(Person $person): string
    {
        return (string) DB::table('memberships')->join('plans', 'plans.id', '=', 'memberships.plan_id')->where('memberships.person_id', $person->id)->value('plans.name');
    }

    /**
     * An area of the test's own.
     */
    private function place(): Area
    {
        $area = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(Areas::class)->create('Area '.$this->ids->next()->value, null, null));
        $this->assertInstanceOf(Area::class, $area);

        return $area;
    }

    /**
     * Write one allowed check at an area to the access record, some days ago, as the one decider writes it.
     *
     * @param  Person  $person  Whose credential it was.
     * @param  Area  $area  Where.
     * @param  int  $daysAgo  How many days before now.
     * @param  AccessAction  $action  What the caller was doing: an ask is no entry.
     */
    private function entered(Person $person, Area $area, int $daysAgo, AccessAction $action = AccessAction::Start): void
    {
        $this->actors->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static fn (): bool => (new AccessRecord([
            'action' => $action,
            'person_id' => $person->id,
            'credential_type' => AccessCredentialType::Badge,
            'allowed' => true,
            'reason' => null,
            'checked_at' => now()->subDays($daysAgo)->utc(),
            'area_id' => $area->id,
            'agreements_not_asked' => false,
        ]))->save()));
    }

    /**
     * Run the report, worked by its job as a worker would, and read its rows once it is done, each its
     * cells by column, by the row's person.
     *
     * @param  array<string, string>  $day  The day.
     * @param  array<string, string>  $headers  Who runs it.
     * @return array<string, array<string, mixed>>
     */
    private function runHeavy(array $day, array $headers): array
    {
        $started = $this->callOperation('POST', '/api/v1/reports/membersNotSeen/runs', $day, $headers)->assertStatus(202);
        $this->assertAnswersAsDeclared($started);
        $this->assertSame('waiting', $started->json('state'), 'It is heavy.');
        $runId = (string) $started->json('id');
        $this->app->call([new RunHeavyReport($runId, 100), 'handle']);
        $read = $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $headers)->assertStatus(200);
        $this->assertAnswersAsDeclared($read);
        $this->assertSame('done', $read->json('state'));
        $rows = [];
        foreach ((array) $read->json('result.rows') as $row) {
            $rows[(string) $row['personId']] = array_column((array) $row['cells'], 'value', 'column');
        }

        return $rows;
    }

    /**
     * Make people until some more can be made without the people on file filling another batch, so a
     * count of statements before and after them reads the same batches.
     *
     * @param  int  $more  How many people the test will make.
     */
    private function keepInOneBatch(int $more): void
    {
        while (($this->stored(Person::class)->whereNull('merged_into_person_id')->count() % self::BATCH) + $more >= self::BATCH) {
            $this->people->person();
        }
    }

    /**
     * How many statements a piece of work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * The days as the organization counts them.
     */
    private function days(): MembershipDays
    {
        return $this->app->make(MembershipDays::class);
    }
}
