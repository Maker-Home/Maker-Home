<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\SuspensionRepository;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ExportPath;
use App\Enums\Reports\ReportPeriodType;
use App\Enums\Reports\ReportScheduleFrequency;
use App\Jobs\Files\RemoveKeptFile;
use App\Jobs\Reports\PurgeReportRuns;
use App\Jobs\Reports\SendReportSchedules;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Reports\Export;
use App\Models\Reports\ReportSchedule;
use App\Services\Files\StoredFiles;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportExports;
use App\Services\Reports\ReportSchedules;
use App\Services\Reports\ScheduleDays;
use App\Support\ActedBy;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Reports\ReportSort;
use App\Support\Reports\ReportsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\MemoryLogger;
use Tests\Support\Reports\SampleReport;
use Tests\Support\Reports\SortedSampleReport;

/**
 * The reports part's scheduled jobs (docs/design.md REP-5, REP-7, REP-8, SLK-9, SLK-10, AUD-4), each run
 * as the scheduler runs it, under the real actor context with nobody acting, and with the real notifier
 * over a message transport of the test's own where it tells anyone. The purge collects the old
 * downloads' files and the runs that no longer stand, as the system; a schedule's run stands until the
 * schedule is next due, and no longer once it is removed. Each day a schedule is due is sent once, as
 * the system for its maker; a day missed is sent by the next run for its own period; a send left part
 * way is finished; a schedule that outlived its maker sends nothing; a schedule sends the copy of its
 * view; and a post of a report that holds personal data carries no count. Each test starts from no
 * schedule, so a run sends only what the test made.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ReportScheduleSendsTest extends ReportsTestCase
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

    #[Group('slow')]
    public function test_the_hourly_job_sends_a_role_its_report_as_the_system_for_its_maker_with_nobody_acting(): void
    {
        $this->realNotifier();
        $this->app->make(MarkedFrontends::class)->noneOnFile();
        $role = $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [$maker, $schedule] = $this->scheduleToRole('peopleList', $role, ReportScheduleFrequency::Daily);
        [$first, $second] = $this->holders($role, 2);
        $this->travel(1)->days();
        $day = $this->today();

        $this->runScheduled(SendReportSchedules::class);
        $this->runScheduled(SendReportSchedules::class);

        foreach ([$first, $second] as $holder) {
            $told = $this->outbox->to($this->emailOf($holder));
            $this->assertCount(1, $told, 'Each holder is told once, however often the job runs.');
            $this->assertStringNotContainsString('/admin/', $told[0]->text, 'With no first-party frontend on file the notice carries no link (SLK-8).');
        }
        $export = $this->stored(Export::class)->where('report_schedule', $schedule->public_id)->sole();
        $this->assertSame([ExportPath::Schedule, $maker->id, $day], [$export->path, $export->person_id, $export->schedule_day], 'The export names the schedule, its day and its maker.');
        $entry = DB::table('audit_entries')->where('record_public_id', $export->public_id)->where('action', 'created')->sole();
        $this->assertSame([ActorType::System->value, $maker->public_id, ReportSchedules::CAUSE], [$entry->actor_type, $entry->for_person_id, $entry->cause]);
        $this->assertSame('0 * * * *', $this->event(SendReportSchedules::class)->expression, 'It runs hourly, so a send that failed is tried again.');
    }

    public function test_a_day_the_scheduler_missed_is_sent_by_the_next_run_once_for_its_own_period(): void
    {
        $plugin = $this->realNotifier();
        $destination = 'placeholderChannel'.$this->ids->next()->value;
        $sample = $this->sample(static fn (ReportQuery $query): array => [new ReportRowValues(null, ['group' => 'a', 'count' => 2])], Permission::MembersPersonListView, ReportPeriodType::Period, personal: false);
        [, $manager] = $this->signedIn([Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => $sample->key(), 'frequency' => 'weekly', 'destination' => ['pluginId' => $plugin->id->value, 'destination' => $destination]], [...$manager, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(201);
        $made = CarbonImmutable::parse($this->today());

        $this->travel(8)->days();
        $this->runScheduled(SendReportSchedules::class);
        $this->travel(7)->days();
        $this->runScheduled(SendReportSchedules::class);
        $this->runScheduled(SendReportSchedules::class);

        $this->assertSame(
            [[$made->format('Y-m-d'), $made->addDays(6)->format('Y-m-d')], [$made->addDays(7)->format('Y-m-d'), $made->addDays(13)->format('Y-m-d')]],
            array_map(static fn (ReportQuery $query): array => [$query->from, $query->to], $sample->asked),
            'The week missed on its day is sent the day after, for its own week, and the next week follows it with no gap and no overlap.',
        );
        $posts = $this->outbox->to($destination);
        $this->assertCount(2, $posts);
        $this->assertStringContainsString(': 1 rows.', $posts[0]->text, 'A report that holds no personal data is posted with how many rows it found.');
    }

    #[Group('slow')]
    public function test_a_send_a_holder_could_not_be_told_in_is_finished_by_the_next_run_and_tells_nobody_twice(): void
    {
        $this->realNotifier();
        $role = $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [, $schedule] = $this->scheduleToRole('peopleList', $role, ReportScheduleFrequency::Daily);
        [$first, $second] = $this->holders($role, 2);
        $this->outbox->unavailable[$this->emailOf($second)] = 1;
        $this->travel(1)->days();

        $this->runScheduled(SendReportSchedules::class);
        $told = [count($this->outbox->to($this->emailOf($first))), count($this->outbox->to($this->emailOf($second)))];
        $this->travel(1)->hours();
        $this->runScheduled(SendReportSchedules::class);

        $this->assertSame([1, 0], $told, 'One holder who cannot be told now stops nobody else.');
        $this->assertSame([1, 1], [count($this->outbox->to($this->emailOf($first))), count($this->outbox->to($this->emailOf($second)))], 'The next run tells the one left, and nobody twice.');
        $this->assertSame(1, $this->stored(Export::class)->where('report_schedule', $schedule->public_id)->count(), 'The sending is one export.');
        $this->assertSame(2, DB::table('report_runs')->where('schedule_public_id', $schedule->public_id)->count());
    }

    #[Group('slow')]
    public function test_two_runs_at_once_send_once(): void
    {
        $role = $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [, $schedule] = $this->scheduleToRole('peopleList', $role, ReportScheduleFrequency::Daily);
        $this->holders($role, 1);
        $this->travel(1)->days();
        $holder = $this->otherConnection();
        $holder->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([ReportSchedules::LOCK]);

        $this->runScheduled(SendReportSchedules::class);
        $whileHeld = DB::table('report_runs')->where('schedule_public_id', $schedule->public_id)->count();
        $holder->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([ReportSchedules::LOCK]);
        $this->runScheduled(SendReportSchedules::class);

        $this->assertSame(0, $whileHeld, 'A run that finds another at work sends nothing.');
        $this->assertSame(1, DB::table('report_runs')->where('schedule_public_id', $schedule->public_id)->count());
    }

    #[Group('slow')]
    public function test_a_schedule_that_outlived_its_maker_sends_nothing_logs_each_day_due_and_shows_so(): void
    {
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $role = $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $this->holders($role, 1);
        [$lost, $withoutPermission] = $this->scheduleToRole('peopleList', $role, ReportScheduleFrequency::Daily);
        [$suspended, $ofSuspended] = $this->scheduleToRole('peopleList', $role, ReportScheduleFrequency::Daily);
        [, $standing] = $this->scheduleToRole('peopleList', $role, ReportScheduleFrequency::Daily);
        $grant = $this->stored(RoleGrant::class)->where('person_id', $lost->id)->sole();
        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(RoleGrantService::class)->end($grant, ActedBy::system())));
        $this->assertInstanceOf(Suspension::class, DB::transaction(fn (): mixed => $this->app->make(SuspensionRepository::class)->suspend($suspended, 'A reason a test gives.', ActedBy::person($this->people->person()))));
        $this->travel(2)->days();

        $this->runScheduled(SendReportSchedules::class);

        foreach ([$withoutPermission, $ofSuspended] as $outlived) {
            $this->assertSame(0, DB::table('report_runs')->where('schedule_public_id', $outlived->public_id)->count(), 'Nothing is sent.');
            $errors = array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'error' && ($entry['context']['scheduleId'] ?? null) === $outlived->public_id);
            $this->assertSame(['A report schedule has outlived its maker and sends nothing', 'A report schedule has outlived its maker and sends nothing'], array_column($errors, 'message'), 'Each day that was due logs an error.');
        }
        $this->assertSame(2, DB::table('report_runs')->where('schedule_public_id', $standing->public_id)->count(), 'A schedule whose maker still holds what it needs sends each day.');
        [, $manager] = $this->signedIn([Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView]);
        $listed = $this->callOperation('GET', '/api/v1/reportSchedules', null, $manager)->assertStatus(200);
        $this->assertRespondsAsDeclared($listed);
        $outlived = array_column((array) $listed->json('items'), 'outlivedMaker', 'id');
        $this->assertSame([true, true, false], [$outlived[$withoutPermission->public_id], $outlived[$ofSuspended->public_id], $outlived[$standing->public_id]]);
    }

    public function test_a_schedule_sends_the_copy_of_its_view_whatever_is_done_to_the_view_after_and_another_persons_view_is_answered_as_none(): void
    {
        $plugin = $this->realNotifier();
        $sample = $this->sample(static fn (ReportQuery $query): array => [new ReportRowValues(null, ['group' => 'a', 'count' => 1])], Permission::MembersPersonListView, personal: false);
        $permissions = [Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView];
        [, $maker] = $this->signedIn($permissions);
        [, $other] = $this->signedIn($permissions);
        $viewId = (string) $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => $sample->key(), 'name' => 'Red', 'parameters' => ['colour' => 'red']], [...$maker, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(201)->json('id');
        $theirViewId = (string) $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => $sample->key(), 'name' => 'Theirs', 'parameters' => ['colour' => 'blue']], [...$other, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(201)->json('id');
        $body = static fn (string $view): array => ['reportKey' => $sample->key(), 'savedViewId' => $view, 'frequency' => 'daily', 'destination' => ['pluginId' => $plugin->id->value, 'destination' => 'placeholderChannel']];

        $theirs = $this->callOperation('POST', '/api/v1/reportSchedules', $body($theirViewId), [...$maker, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(422);
        $none = $this->callOperation('POST', '/api/v1/reportSchedules', $body($this->ids->next()->value), [...$maker, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(422);
        $made = $this->callOperation('POST', '/api/v1/reportSchedules', $body($viewId), [...$maker, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(201);
        $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['parameters' => ['colour' => 'blue']], $maker)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/savedViews/'.$viewId, null, $maker)->assertStatus(204);
        $this->travel(1)->days();
        $this->runScheduled(SendReportSchedules::class);

        $this->assertSame($none->json('error'), $theirs->json('error'), 'Another person\'s view is answered in the words of none.');
        $this->assertSame($viewId, $made->json('savedViewId'));
        $this->assertSame([['colour' => 'red']], ApiTestCase::withoutTags(array_map(static fn (ReportQuery $query): array => $query->parameters, $sample->asked)), 'The schedule sends what was confirmed when it was made.');
    }

    public function test_a_schedule_copies_its_views_order_and_sends_in_it_whatever_is_done_to_the_view_after(): void
    {
        $plugin = $this->realNotifier();
        [, $maker] = $this->signedIn([Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $viewId = (string) $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'peopleList', 'name' => 'Newest first', 'sort' => '-createdAt'], [...$maker, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(201)->json('id');
        $made = $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'peopleList', 'savedViewId' => $viewId, 'frequency' => 'daily', 'destination' => ['pluginId' => $plugin->id->value, 'destination' => 'placeholderChannel']], [...$maker, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(201);
        $this->assertSame('-createdAt', $made->json('sort'), 'The schedule answers its order.');
        $this->callOperationFromRead('PATCH', '/api/v1/savedViews/'.$viewId, ['sort' => 'displayName'], $maker)->assertStatus(200);
        $this->travel(1)->days();
        $this->runScheduled(SendReportSchedules::class);

        $this->assertSame('-createdAt', $this->stored(ReportSchedule::class)->where('public_id', $made->json('id'))->value('sort'), 'The schedule keeps the order confirmed when it was made.');
        $this->assertSame(['-createdAt'], DB::table('report_runs')->where('schedule_public_id', $made->json('id'))->pluck('sort')->all(), 'Its send is run in that order.');
    }

    #[Group('slow')]
    public function test_a_schedule_outlives_its_maker_once_they_lose_the_permission_its_filter_or_its_order_asks(): void
    {
        $plugin = $this->realNotifier();
        $sorted = new SortedSampleReport(new SampleReport('sorted'.substr($this->ids->next()->value, 0, 12), ReportPeriodType::Day, false, Permission::MembersPersonListView, static fn (ReportQuery $query): array => []), [new ReportSort('age', VisibilityClass::Private)]);
        $this->app->make(ReportDefinitions::class)->add(static fn (): SortedSampleReport => $sorted);
        [$maker, $headers] = $this->signedIn([Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersMembershipView]);
        $this->grantPermissionsTo($maker, [Permission::MoneyPaymentMethodView, Permission::MembersPersonView]);
        $schedule = function (string $reportKey, array $view) use ($plugin, $headers): string {
            $viewId = (string) $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => $reportKey, 'name' => 'View '.$this->ids->next()->value, ...$view], [...$headers, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(201)->json('id');

            return (string) $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => $reportKey, 'savedViewId' => $viewId, 'frequency' => 'daily', 'destination' => ['pluginId' => $plugin->id->value, 'destination' => 'placeholderChannel']], [...$headers, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(201)->json('id');
        };
        $byFilter = $schedule('peopleList', ['parameters' => ['savedMethod' => 'none']]);
        $byOrder = $schedule($sorted->key(), ['sort' => 'age']);
        $plain = $schedule($sorted->key(), []);
        [, $manager] = $this->signedIn([Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView]);
        $outlived = fn (): array => array_column((array) $this->callOperation('GET', '/api/v1/reportSchedules?limit=100', null, $manager)->assertStatus(200)->json('items'), 'outlivedMaker', 'id');
        $this->assertSame([false, false, false], [$outlived()[$byFilter], $outlived()[$byOrder], $outlived()[$plain]]);

        $extra = $this->stored(RoleGrant::class)->where('person_id', $maker->id)->orderByDesc('id')->firstOrFail();
        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(RoleGrantService::class)->end($extra, ActedBy::system())));

        $this->assertSame([true, true, false], [$outlived()[$byFilter], $outlived()[$byOrder], $outlived()[$plain]], 'A schedule whose filter or order its maker may no longer use sends nothing.');
    }

    #[Group('slow')]
    public function test_a_post_of_a_report_that_holds_personal_data_carries_no_count_and_a_place_no_transport_posts_to_is_refused(): void
    {
        $plugin = $this->realNotifier();
        $origin = $this->app->make(MarkedFrontends::class)->onFile('https://reports-'.strtolower(Str::random(10)).'.example.org');
        $chatless = $this->transport(['carriesEmail']);
        [, $manager] = $this->signedIn([Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $this->people->person();
        $destination = 'placeholderChannel'.$this->ids->next()->value;
        $body = static fn (string $pluginId): array => ['reportKey' => 'peopleList', 'frequency' => 'daily', 'destination' => ['pluginId' => $pluginId, 'destination' => $destination]];

        foreach ([$this->ids->next()->value, $chatless->id->value] as $refused) {
            $this->callOperation('POST', '/api/v1/reportSchedules', $body($refused), [...$manager, 'Idempotency-Key' => self::idempotencyKey()])
                ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['destination.pluginId']]]);
        }
        $this->callOperation('POST', '/api/v1/reportSchedules', $body($plugin->id->value), [...$manager, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(201);
        $this->travel(1)->days();
        $this->runScheduled(SendReportSchedules::class);

        $posts = $this->outbox->to($destination);
        $this->assertCount(1, $posts);
        $this->assertDoesNotMatchRegularExpression('/\d+ rows/', $posts[0]->text, 'How many people stand so is not told to everyone in the destination.');
        $this->assertStringContainsString(' '.$origin.'/admin/reports', $posts[0]->text, 'The post links to the reports page by the whole address of the first-party frontend on file (SLK-8).');
    }

    public function test_the_daily_purge_removes_old_downloads_files_and_runs_as_the_system_with_nobody_acting(): void
    {
        $this->storage();
        [, $exporter] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::ReportsReportRunExportPersonalData]);
        $sample = $this->sample(static fn (ReportQuery $query): array => []);
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $exporter)->assertStatus(202)->json('id');
        $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exportPersonalData', null, $exporter)->assertStatus(200)->streamedContent();
        $export = $this->stored(Export::class)->where('report_run', $runId)->where('path', ExportPath::PersonalDownload->value)->sole();
        $files = $this->app->make(StoredFiles::class);
        $kept = $files->of(ReportExports::PURPOSE, $export);
        $this->assertCount(1, $kept);
        $file = $kept[0];
        $this->assertSame(0, $this->removalsOf($file));
        $this->travel(25)->hours();

        $this->runScheduled(PurgeReportRuns::class);

        $this->assertSame([], $files->of(ReportExports::PURPOSE, $export), 'The file of the download is gone.');
        $this->assertSame(1, $this->removalsOf($file), 'Its removal from the store is queued.');
        $this->assertTrue($this->stored(Export::class)->whereKey($export->id)->exists(), 'The export stays as the record that the rows left.');
        $this->assertFalse(DB::table('report_runs')->where('public_id', $runId)->exists(), 'The run that no longer stands is collected.');
        $this->assertSame(1, DB::table('audit_entries')->where('record_table', 'stored_files')->where('record_public_id', $file->public_id)->where('action', 'deleted')->where('cause', PurgeReportRuns::CAUSE)->where('actor_type', ActorType::System->value)->count());
    }

    #[Group('slow')]
    public function test_a_monthly_schedules_run_stands_a_week_after_it_was_sent_and_not_once_its_schedule_is_removed(): void
    {
        $this->settings->set(ReportsSettings::RUN_KEEP_HOURS, 1);
        $role = $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [$maker, $schedule] = $this->scheduleToRole('peopleList', $role, ReportScheduleFrequency::Monthly);
        [$holder] = $this->holders($role, 1);
        $due = ScheduleDays::dueAfter(ReportScheduleFrequency::Monthly, $this->today(), $this->today());
        $this->travelTo(CarbonImmutable::parse($due)->addHours(12));
        $this->runScheduled(SendReportSchedules::class);
        $runId = (string) DB::table('report_runs')->where('schedule_public_id', $schedule->public_id)->where('person_id', $holder->id)->value('public_id');

        $this->travel(7)->days();
        $this->runScheduled(PurgeReportRuns::class);
        $reader = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView], person: $holder)[1];
        $read = $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $reader);
        $this->callOperationFromRead('DELETE', '/api/v1/reportSchedules/'.$schedule->public_id, null, $this->signedInAgain($maker))->assertStatus(204);
        $gone = $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $reader);

        $read->assertStatus(200);
        $this->assertSame('done', $read->json('state'), 'A run sent on a schedule stands until the schedule is next due, past the hours of a run asked for.');
        $gone->assertStatus(404);
    }

    #[Group('slow')]
    public function test_a_merge_of_two_holders_who_were_both_sent_a_schedules_day_keeps_the_person_kept_s_run(): void
    {
        $role = $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [, $schedule] = $this->scheduleToRole('peopleList', $role, ReportScheduleFrequency::Daily);
        [$kept, $merged] = $this->holders($role, 2);
        $this->travel(1)->days();
        $this->runScheduled(SendReportSchedules::class);
        $keptRun = (string) DB::table('report_runs')->where('schedule_public_id', $schedule->public_id)->where('person_id', $kept->id)->value('public_id');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged));

        $this->assertSame([$keptRun], DB::table('report_runs')->where('schedule_public_id', $schedule->public_id)->pluck('public_id')->all(), 'The merged person\'s run of the same day goes, and the merge is not stopped.');
    }

    /**
     * A schedule of a report to a role, made through the operation by a person who holds what it needs.
     *
     * @param  string  $reportKey  The report.
     * @param  Role  $role  The role it goes to.
     * @param  ReportScheduleFrequency  $frequency  How often.
     * @return array{0: Person, 1: ReportSchedule} Its maker, and it.
     */
    private function scheduleToRole(string $reportKey, Role $role, ReportScheduleFrequency $frequency): array
    {
        [$maker, $headers] = $this->signedIn([Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::ReportsReportRunExportPersonalData]);
        $made = $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => $reportKey, 'frequency' => $frequency->value, 'roleId' => $role->public_id], [...$headers, 'Idempotency-Key' => self::idempotencyKey()])->assertStatus(201);

        return [$maker, $this->stored(ReportSchedule::class)->where('public_id', (string) $made->json('id'))->firstOrFail()];
    }

    /**
     * People with a sign-in who hold a role from now.
     *
     * @param  Role  $role  The role.
     * @param  int  $count  How many.
     * @return list<Person>
     */
    private function holders(Role $role, int $count): array
    {
        $holders = [];
        for ($i = 0; $i < $count; $i++) {
            $holder = $this->people->withSignIn();
            $this->assertInstanceOf(RoleGrant::class, DB::transaction(fn (): object => $this->app->make(RoleGrantService::class)->grantRole($holder, $role, null, ActedBy::system())));
            $holders[] = $holder;
        }

        return $holders;
    }

    /**
     * How many removals of one stored file are waiting on the queue. The run's database is shared by
     * every test, so another test's removals are left out.
     *
     * @param  StoredFile  $file  The file whose removals are counted.
     */
    private function removalsOf(StoredFile $file): int
    {
        $removals = 0;
        foreach (DB::table('jobs')->where('payload', 'like', '%RemoveKeptFile%')->pluck('payload') as $payload) {
            $command = json_decode((string) $payload, true, 32, JSON_THROW_ON_ERROR)['data']['command'] ?? null;
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [RemoveKeptFile::class]]) : null;
            if ($job instanceof RemoveKeptFile && $job->pluginRecordId === $file->plugin_id && $job->location === $file->location) {
                $removals++;
            }
        }

        return $removals;
    }

    /**
     * Today, in the organization's time zone.
     */
    private function today(): string
    {
        return $this->app->make(MembershipDays::class)->today();
    }

    /**
     * The schedule's event of a job.
     *
     * @param  class-string  $job  The job.
     */
    private function event(string $job): Event
    {
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === $job));
        $this->assertCount(1, $events);

        return $events[0];
    }

    /**
     * A second connection to the run's database, on which a test holds a lock.
     */
    private function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
