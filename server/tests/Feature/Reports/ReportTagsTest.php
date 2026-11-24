<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ReportScheduleFrequency;
use App\Models\Reports\ReportSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\FakeActorContext;

/**
 * The writes of a saved view and of a report's schedule take the tag of their row, since neither has a read of
 * one (docs/design.md API-26, RPT-6, RPT-9), the clock stopped: changing and removing a view, and removing a
 * schedule, are each refused without the tag, and from a tag another change moved past, with nothing written and
 * no audit entry, and taken from the current one, a change answering the view with its new tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class ReportTagsTest extends ReportsTestCase
{
    use GuardedWrites;

    /** What a person who saves views of the list of people holds. */
    private const array OPENS_PEOPLE = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView];

    /** What an admin who schedules a personal report to a role holds. */
    private const array SCHEDULER = [Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->startOfDay()->addHours(12));
        $this->useRealActors();
    }

    public function test_each_write_of_a_view_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::OPENS_PEOPLE);
        $record = fn (): string => '/api/v1/savedViews/'.$this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'View '.bin2hex(random_bytes(4)), 'parameters' => ['standing' => 'good'], 'shared' => false], [...$as, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id');
        $renamed = function (string $read) use ($as): void {
            $this->callOperationFromRead('PATCH', $read, ['name' => 'Renamed '.bin2hex(random_bytes(4))], $as)->assertStatus(200);
        };
        $stored = static fn (string $read): array => (array) DB::table('saved_views')->where('public_id', basename($read))->first();
        $writes = [
            'changeSavedView' => ['record' => $record, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['shared' => true], $headers), 'meanwhile' => $renamed, 'stored' => $stored, 'row' => '/api/v1/savedViews'],
            'removeSavedView' => ['record' => $record, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers), 'meanwhile' => $renamed, 'stored' => $stored, 'row' => '/api/v1/savedViews'],
        ];

        $this->assertRefusedWithoutTag($writes, $as);
        $this->assertStaleRefusedAndCurrentTaken($writes, $as);
    }

    public function test_removing_a_schedule_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::SCHEDULER);
        $role = $this->role(self::OPENS_PEOPLE);
        $writes = ['removeReportSchedule' => [
            'record' => fn (): string => '/api/v1/reportSchedules/'.$this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'peopleList', 'frequency' => 'daily', 'roleId' => $role->public_id], [...$as, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id'),
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers),
            'meanwhile' => function (string $read): void {
                $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): bool => (new ReportSchedule)->newQuery()->where('public_id', basename($read))->sole()->update(['frequency' => ReportScheduleFrequency::Weekly])));
            },
            'stored' => static fn (string $read): array => (array) DB::table('report_schedules')->where('public_id', basename($read))->first(),
            'row' => '/api/v1/reportSchedules',
        ]];

        try {
            $this->assertRefusedWithoutTag($writes, $as);
            $this->assertStaleRefusedAndCurrentTaken($writes, $as);
        } finally {
            DB::transaction(static function () use ($role): void {
                foreach ((new ReportSchedule)->newQuery()->where('role_id', $role->id)->orderBy('id')->get() as $left) {
                    $left->delete();
                }
            });
        }
    }
}
