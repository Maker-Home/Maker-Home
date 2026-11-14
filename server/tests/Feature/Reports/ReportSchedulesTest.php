<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ExportPath;
use App\Enums\Reports\ReportScheduleFrequency;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Reports\Export;
use App\Models\Reports\ReportSchedule;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Reports\ReportNotices;
use App\Services\Reports\ReportSchedules;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;

/**
 * Reports sent on a schedule (docs/design.md REP-5, REP-7, SLK-10): made with a proof, to a role whose
 * holders are worked out when it is sent, or to a shared place, through the whole API layer.
 */
final class ReportSchedulesTest extends ReportsTestCase
{
    public function test_a_personal_report_to_a_role_needs_the_export_permission_and_is_sent_to_each_holder_then(): void
    {
        $role = $this->role([Permission::ReportsReportRun, Permission::MembersPersonList]);
        [, $manager] = $this->signedIn([Permission::ReportsScheduleManage, Permission::ReportsReportRun, Permission::MembersPersonList]);
        [, $exporter] = $this->signedIn([Permission::ReportsScheduleManage, Permission::ReportsReportRun, Permission::MembersPersonList, Permission::ReportsPersonalDataExport]);
        $body = ['reportKey' => 'peopleList', 'frequency' => 'daily', 'roleId' => $role->public_id];

        $this->callOperation('POST', '/api/v1/reportSchedules', $body, [...$manager, 'Idempotency-Key' => $this->ids->next()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        $made = $this->callOperation('POST', '/api/v1/reportSchedules', $body, [...$exporter, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201);
        $this->assertAnswersAsDeclared($made);
        $schedule = $this->stored(ReportSchedule::class)->where('public_id', (string) $made->json('id'))->firstOrFail();

        $first = $this->people->withSignIn();
        $second = $this->people->withSignIn();
        foreach ([$first, $second] as $holder) {
            $this->assertInstanceOf(RoleGrant::class, DB::transaction(fn (): object => $this->app->make(RoleGrantService::class)->give($holder, $role, null, null)));
        }
        $tomorrow = now()->addDay()->format('Y-m-d');
        $schedules = $this->app->make(ReportSchedules::class);

        $this->assertSame(2, $schedules->send($schedule, $tomorrow));
        $this->assertSame(0, $schedules->send($schedule, $tomorrow), 'A schedule sent twice in a day makes no second run.');

        $runs = DB::table('report_runs')->where('schedule_public_id', $schedule->public_id)->get();
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $runs->pluck('person_id')->map(intval(...))->all());
        $this->assertSame([now()->format('Y-m-d')], $runs->pluck('to_day')->unique()->values()->all(), 'A daily schedule sends the day before the day it is sent.');
        $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === ReportNotices::RUN_READY));
        $this->assertCount(2, $told);
        $export = $this->stored(Export::class)->where('path', ExportPath::Schedule->value)->where('report_key', 'peopleList')->latest('id')->firstOrFail();
        $this->assertStringContainsString('2 holders', $export->sent_to);

        [, $holder] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList], person: $first);
        $own = (string) $runs->firstWhere('person_id', $first->id)?->public_id;
        $this->assertNotSame([], $this->callOperation('GET', '/api/v1/reportRuns/'.$own, null, $holder)->assertStatus(200)->json('result.rows'));
        $this->callOperation('GET', '/api/v1/reportRuns/'.(string) $runs->firstWhere('person_id', $second->id)?->public_id, null, $holder)->assertStatus(404);
    }

    public function test_a_schedule_to_a_shared_place_posts_only_its_name_day_and_row_count(): void
    {
        [, $manager] = $this->signedIn([Permission::ReportsScheduleManage, Permission::ReportsReportRun, Permission::MembersPersonList]);
        $place = ['pluginId' => $this->ids->next()->value, 'place' => 'placeholderChannel'];

        $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'peopleList', 'frequency' => 'weekly', 'roleId' => $this->ids->next()->value, 'place' => $place], [...$manager, 'Idempotency-Key' => $this->ids->next()->value])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['roleId']]]);
        $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'peopleList', 'frequency' => 'weekly', 'roleId' => $this->ids->next()->value], [...$manager, 'Idempotency-Key' => $this->ids->next()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $made = $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'peopleList', 'frequency' => 'weekly', 'place' => $place], [...$manager, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201);
        $schedule = $this->stored(ReportSchedule::class)->where('public_id', (string) $made->json('id'))->firstOrFail();
        $schedules = $this->app->make(ReportSchedules::class);

        $this->assertFalse($schedules->isDue($schedule, now()->addDays(3)->format('Y-m-d')));
        $this->assertTrue($schedules->isDue($schedule, now()->addDays(7)->format('Y-m-d')));
        $this->assertSame(1, $schedules->send($schedule, now()->addDays(7)->format('Y-m-d')));

        $posted = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === ReportNotices::POSTED));
        $this->assertCount(1, $posted);
        $this->assertSame(['reportName', 'day', 'rowCount', 'link'], array_keys($posted[0]['target']->parameters));

        $listed = $this->callOperation('GET', '/api/v1/reportSchedules', null, $manager)->assertStatus(200);
        $this->assertAnswersAsDeclared($listed);
        $this->assertContains($schedule->public_id, array_column((array) $listed->json('items'), 'id'));
        $this->callOperation('DELETE', '/api/v1/reportSchedules/'.$schedule->public_id, null, $manager)->assertStatus(204);
        $this->callOperation('DELETE', '/api/v1/reportSchedules/'.$schedule->public_id, null, $manager)->assertStatus(404);
    }

    public function test_making_a_schedule_asks_a_proof_each_time_and_a_key(): void
    {
        [, $manager] = $this->signedIn([Permission::ReportsScheduleManage, Permission::ReportsReportRun, Permission::MembersPersonList]);
        $body = ['reportKey' => 'peopleList', 'frequency' => ReportScheduleFrequency::Monthly->value, 'place' => ['pluginId' => $this->ids->next()->value, 'place' => 'placeholderChannel']];

        $this->callOperation('POST', '/api/v1/reportSchedules', $body, $manager)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->proofs->given = false;
        $this->callOperation('POST', '/api/v1/reportSchedules', $body, [...$manager, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');
    }

    /**
     * A role of the test's own giving some permissions, with nobody holding it.
     *
     * @param  list<Permission>  $permissions  What it gives.
     */
    private function role(array $permissions): Role
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        foreach ($permissions as $permission) {
            $level = $permission->level();
            if ($level !== null && ! $levels[$permission->area()->value]->includes($level)) {
                $levels[$permission->area()->value] = $level;
            }
        }

        return $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($levels), []));
    }
}
