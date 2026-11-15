<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ExportPath;
use App\Enums\Reports\ReportScheduleFrequency;
use App\Jobs\Reports\SendReportSchedules;
use App\Models\Permissions\RoleGrant;
use App\Models\Reports\Export;
use App\Models\Reports\ReportSchedule;
use App\Services\Permissions\RoleGrantService;
use App\Services\Reports\ReportNotices;
use App\Support\Notifications\NotificationTarget;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reports sent on a schedule (docs/design.md REP-5, REP-7, SLK-10): made with a proof, to a role whose
 * holders are worked out when it is sent, or to a shared place, through the whole API layer.
 */
final class ReportSchedulesTest extends ReportsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        DB::transaction(static function (): void {
            foreach ((new ReportSchedule)->newQuery()->orderBy('id')->get() as $left) {
                $left->delete();
            }
        });
        $this->travelTo(CarbonImmutable::now()->startOfDay()->addHours(12));
        $this->useRealActors();
    }

    public function test_a_personal_report_to_a_role_needs_the_export_permission_and_is_sent_to_each_holder_then(): void
    {
        $role = $this->role([Permission::ReportsReportRun, Permission::MembersPersonList]);
        [, $manager] = $this->signedIn([Permission::ReportsScheduleManage, Permission::ReportsReportRun, Permission::MembersPersonList]);
        [, $exporter] = $this->signedIn([Permission::ReportsScheduleManage, Permission::ReportsReportRun, Permission::MembersPersonList, Permission::MembersPersonViewAdmin, Permission::ReportsPersonalDataExport]);
        $body = ['reportKey' => 'peopleList', 'frequency' => 'daily', 'roleId' => $role->public_id];

        $this->callOperation('POST', '/api/v1/reportSchedules', $body, [...$manager, 'Idempotency-Key' => $this->ids->next()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        $made = $this->callOperation('POST', '/api/v1/reportSchedules', $body, [...$exporter, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201);
        $this->assertAnswersAsDeclared($made);
        $schedule = $this->stored(ReportSchedule::class)->where('public_id', (string) $made->json('id'))->firstOrFail();
        $announced = array_values(array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0] === HookName::ReportScheduleCreated && ($hook[1]['reportScheduleId'] ?? null) === $schedule->public_id));
        $this->assertCount(1, $announced);
        $this->assertTrue($announced[0][1]['sendsPersonalData'], 'A schedule that sends personal data to a role is announced so, and the board is told.');

        $first = $this->people->withSignIn();
        $second = $this->people->withSignIn();
        foreach ([$first, $second] as $holder) {
            $this->assertInstanceOf(RoleGrant::class, DB::transaction(fn (): object => $this->app->make(RoleGrantService::class)->give($holder, $role, null, null)));
        }
        $this->travel(1)->days();

        $this->runScheduled(SendReportSchedules::class);
        $this->runScheduled(SendReportSchedules::class);

        $runs = DB::table('report_runs')->where('schedule_public_id', $schedule->public_id)->get();
        $this->assertCount(2, $runs, 'A schedule sent twice in a day makes no second run.');
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $runs->pluck('person_id')->map(intval(...))->all());
        $this->assertSame([now()->subDay()->format('Y-m-d')], $runs->pluck('to_day')->unique()->values()->all(), 'A daily schedule sends the day before the day it is sent.');
        $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === ReportNotices::RUN_READY));
        $this->assertCount(2, $told);
        $export = $this->stored(Export::class)->where('path', ExportPath::Schedule->value)->where('report_key', 'peopleList')->latest('id')->firstOrFail();
        $this->assertStringContainsString('2 holders', $export->sent_to);

        [, $holder] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList, Permission::MembersPersonViewAdmin], person: $first);
        $own = (string) $runs->firstWhere('person_id', $first->id)?->public_id;
        $this->assertNotSame([], $this->callOperation('GET', '/api/v1/reportRuns/'.$own, null, $holder)->assertStatus(200)->json('result.rows'));
        $this->callOperation('GET', '/api/v1/reportRuns/'.(string) $runs->firstWhere('person_id', $second->id)?->public_id, null, $holder)->assertStatus(404);
    }

    public function test_a_people_list_schedule_asks_the_class_its_past_day_tells_of_its_maker_when_made_and_sent_and_of_each_holder_when_read(): void
    {
        $role = $this->role([Permission::ReportsReportRun, Permission::MembersPersonList]);
        $needed = [Permission::ReportsScheduleManage, Permission::ReportsReportRun, Permission::MembersPersonList, Permission::ReportsPersonalDataExport];
        [, $without] = $this->signedIn($needed);
        [$maker, $with] = $this->signedIn($needed);
        $this->give($maker, [Permission::MembersPersonViewAdmin]);
        $body = ['reportKey' => 'peopleList', 'frequency' => 'daily', 'roleId' => $role->public_id];

        $refused = $this->callOperation('POST', '/api/v1/reportSchedules', $body, [...$without, 'Idempotency-Key' => $this->ids->next()->value]);
        $made = $this->callOperation('POST', '/api/v1/reportSchedules', $body, [...$with, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201);

        $refused->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', VisibilityClass::Admin->seenWith()->value);
        $this->assertSame(1, $this->stored(ReportSchedule::class)->count(), 'A maker who does not see what its past day tells makes no schedule.');
        $schedule = $this->stored(ReportSchedule::class)->where('public_id', (string) $made->json('id'))->firstOrFail();
        $seeing = $this->people->withSignIn();
        $blind = $this->people->withSignIn();
        foreach ([$seeing, $blind] as $holder) {
            $this->assertInstanceOf(RoleGrant::class, DB::transaction(fn (): object => $this->app->make(RoleGrantService::class)->give($holder, $role, null, null)));
        }
        $this->travel(1)->days();
        $this->runScheduled(SendReportSchedules::class);

        $runs = DB::table('report_runs')->where('schedule_public_id', $schedule->public_id)->pluck('public_id', 'person_id');
        $this->assertCount(2, $runs);
        [, $seeingHeaders] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList, Permission::MembersPersonViewAdmin], person: $seeing);
        [, $blindHeaders] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList, Permission::ReportsPersonalDataExport], person: $blind);
        $this->assertNotSame([], $this->callOperation('GET', '/api/v1/reportRuns/'.(string) $runs[$seeing->id], null, $seeingHeaders)->assertStatus(200)->json('result.rows'));
        $this->callOperation('GET', '/api/v1/reportRuns/'.(string) $runs[$blind->id], null, $blindHeaders)
            ->assertStatus(403)->assertJsonPath('error.permission', VisibilityClass::Admin->seenWith()->value)->assertJsonMissingPath('result');
        foreach (['exports', 'personalExports'] as $export) {
            $this->callOperation('POST', '/api/v1/reportRuns/'.(string) $runs[$blind->id].'/'.$export, null, $blindHeaders)
                ->assertStatus(403)->assertJsonPath('error.permission', VisibilityClass::Admin->seenWith()->value);
        }

        $grant = $this->stored(RoleGrant::class)->where('person_id', $maker->id)->latest('id')->firstOrFail();
        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(RoleGrantService::class)->end($grant, null)));
        $this->travel(1)->days();
        $this->runScheduled(SendReportSchedules::class);

        $this->assertSame(2, DB::table('report_runs')->where('schedule_public_id', $schedule->public_id)->count(), 'A maker who no longer sees what its past day tells sends nothing more.');
        [, $manager] = $this->signedIn([Permission::ReportsScheduleManage]);
        $this->assertSame([true], array_column(array_filter((array) $this->callOperation('GET', '/api/v1/reportSchedules', null, $manager)->json('items'), static fn (array $item): bool => $item['id'] === $schedule->public_id), 'outlivedMaker'));
    }

    public function test_a_schedule_to_a_shared_place_posts_only_its_name_and_day(): void
    {
        $plugin = $this->transport();
        [, $manager] = $this->signedIn([Permission::ReportsScheduleManage, Permission::ReportsReportRun, Permission::MembersPersonList, Permission::MembersPersonViewAdmin]);
        $place = ['pluginId' => $plugin->id->value, 'place' => 'placeholderChannel'];

        $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'peopleList', 'frequency' => 'weekly', 'roleId' => $this->ids->next()->value, 'place' => $place], [...$manager, 'Idempotency-Key' => $this->ids->next()->value])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['roleId']]]);
        $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'peopleList', 'frequency' => 'weekly', 'roleId' => $this->ids->next()->value], [...$manager, 'Idempotency-Key' => $this->ids->next()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $made = $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'peopleList', 'frequency' => 'weekly', 'place' => $place], [...$manager, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201);
        $schedule = $this->stored(ReportSchedule::class)->where('public_id', (string) $made->json('id'))->firstOrFail();
        $this->travel(3)->days();
        $this->runScheduled(SendReportSchedules::class);
        $postedEarly = $this->postedBy($schedule);
        $this->travel(4)->days();
        $this->runScheduled(SendReportSchedules::class);

        $this->assertSame([], $postedEarly, 'A weekly schedule is not due before its weekday.');
        $posted = $this->postedBy($schedule);
        $this->assertCount(1, $posted);
        $this->assertSame(ReportNotices::POSTED_PERSONAL, $posted[0]['key'], 'The people list holds personal data, so its post carries no count.');
        $this->assertSame(['reportName', 'day', 'link'], array_keys($posted[0]['target']->parameters));

        $manager = $this->signedIn([Permission::ReportsScheduleManage])[1];
        $listed = $this->callOperation('GET', '/api/v1/reportSchedules', null, $manager)->assertStatus(200);
        $this->assertAnswersAsDeclared($listed);
        $this->assertContains($schedule->public_id, array_column((array) $listed->json('items'), 'id'));
        $this->callOperation('DELETE', '/api/v1/reportSchedules/'.$schedule->public_id, null, $manager)->assertStatus(204);
        $this->callOperation('DELETE', '/api/v1/reportSchedules/'.$schedule->public_id, null, $manager)->assertStatus(404);
    }

    public function test_making_a_schedule_asks_a_proof_each_time_and_a_key(): void
    {
        [, $manager] = $this->signedIn([Permission::ReportsScheduleManage, Permission::ReportsReportRun, Permission::MembersPersonList]);
        $body = ['reportKey' => 'peopleList', 'frequency' => ReportScheduleFrequency::Monthly->value, 'place' => ['pluginId' => $this->transport()->id->value, 'place' => 'placeholderChannel']];

        $this->callOperation('POST', '/api/v1/reportSchedules', $body, $manager)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->proofs->given = false;
        $this->callOperation('POST', '/api/v1/reportSchedules', $body, [...$manager, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');
    }

    /**
     * What the notifier was asked to post for a schedule.
     *
     * @param  ReportSchedule  $schedule  The schedule.
     * @return list<array{key: string, target: NotificationTarget}>
     */
    private function postedBy(ReportSchedule $schedule): array
    {
        $posted = [];
        foreach ($this->notifier->sent as $origin => $sent) {
            if (str_contains($origin, '.'.$schedule->public_id.'.')) {
                $posted[] = $sent;
            }
        }

        return $posted;
    }
}
