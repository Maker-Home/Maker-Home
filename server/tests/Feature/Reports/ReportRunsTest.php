<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ExportPath;
use App\Enums\Reports\ReportPeriodType;
use App\Jobs\Reports\RunHeavyReport;
use App\Jobs\Reports\TellReportRun;
use App\Models\Reports\Export;
use App\Services\Reports\ReportNotices;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Reports\ReportsSettings;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\Jobs\DatabaseJobRecord;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * Running a report, reading its run, and the catalogue (docs/design.md REP-1, REP-2, REP-4, REP-6,
 * REP-7, REP-8, REP-9, AUD-2), through the whole API layer.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ReportRunsTest extends ReportsTestCase
{
    public function test_the_catalogue_lists_only_the_reports_the_caller_may_run_each_with_its_definitions(): void
    {
        [, $reports] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);

        $this->assertNotContains('peopleList', array_column((array) $this->callOperation('GET', '/api/v1/reports', null, $reports)->assertStatus(200)->json('items'), 'key'));
        $this->callOperation('GET', '/api/v1/reports/peopleList', null, $reports)->assertStatus(403)->assertJsonPath('error.permission', 'members.person.list');

        $response = $this->callOperation('GET', '/api/v1/reports', null, $admin)->assertStatus(200);
        $this->assertAnswersAsDeclared($response);
        $keys = array_column((array) $response->json('items'), 'key');
        $this->assertContains('peopleList', $keys);
        $this->assertNotSame([], $response->json('items.'.array_search('peopleList', $keys, true).'.numbers'));
        $this->assertAnswersAsDeclared($this->callOperation('GET', '/api/v1/reports/peopleList', null, $admin)->assertStatus(200));
        $this->callOperation('GET', '/api/v1/reports/noSuchReport', null, $admin)->assertStatus(404);
    }

    #[Group('slow')]
    public function test_a_report_run_for_a_past_day_gives_what_was_true_then(): void
    {
        $before = $this->people->person(name: 'Early Person '.$this->ids->next()->value);
        $this->travel(3)->days();
        $after = $this->people->person(name: 'Late Person '.$this->ids->next()->value);
        // A run for a past day tells the day each person came on file, which is for those who see the admin class.
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $yesterday = now()->subDay()->format('Y-m-d');

        $response = $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['on' => $yesterday], $admin)->assertStatus(202);
        $this->assertAnswersAsDeclared($response);
        $this->assertSame('done', $response->json('state'));
        $people = array_column((array) $response->json('result.rows'), 'personId');
        $this->assertContains($before->public_id, $people);
        $this->assertNotContains($after->public_id, $people);

        $today = $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $admin)->assertStatus(202);
        $this->assertContains($after->public_id, array_column((array) $today->json('result.rows'), 'personId'));
    }

    public function test_a_caller_without_the_reports_own_permission_cannot_run_it(): void
    {
        [, $caller] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);

        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $caller)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.person.list');
    }

    public function test_a_field_the_run_does_not_declare_and_a_day_after_today_are_refused(): void
    {
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);

        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['colour' => 'red'], $admin)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['on' => now()->addDays(2)->format('Y-m-d')], $admin)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['on']]]);
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['parameters' => ['standing' => 'nonsense']], $admin)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['parameters']]]);
    }

    #[Group('slow')]
    public function test_a_run_is_read_only_by_its_caller_and_another_callers_run_is_not_found(): void
    {
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        [, $other] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $admin)->assertStatus(202)->json('id');

        $read = $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $admin)->assertStatus(200);
        $this->assertAnswersAsDeclared($read);
        $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $other)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/reportRuns/'.$this->unknownId()->value, null, $admin)->assertStatus(404);
    }

    public function test_a_person_the_caller_may_not_be_given_is_in_no_row_and_no_total(): void
    {
        [$member, $caller] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        $stranger = $this->people->person();
        $sample = $this->sample(static fn (ReportQuery $query): array => [
            new ReportRowValues($member->publicId(), ['name' => $member->display_name, 'group' => 'a', 'count' => 2, 'dateOfBirth' => '1990-01-01']),
            new ReportRowValues($stranger->publicId(), ['name' => $stranger->display_name, 'group' => 'a', 'count' => 5, 'dateOfBirth' => '1980-01-01']),
            new ReportRowValues(null, ['name' => null, 'group' => 'b', 'count' => 1]),
        ], Permission::MoneyAccountView, Permission::MoneyAccountMineView);

        $response = $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $caller)->assertStatus(202);
        $this->assertAnswersAsDeclared($response);

        $this->assertSame([$member->public_id, null], array_column((array) $response->json('result.rows'), 'personId'));
        $this->assertSame([['column' => 'count', 'value' => 3, 'currency' => null]], ApiTestCase::withoutTags($response->json('result.totals')));
        $this->assertStringNotContainsString($stranger->display_name, (string) $response->getContent());
    }

    public function test_a_cell_of_a_class_the_caller_does_not_see_is_empty_and_the_reading_is_recorded(): void
    {
        $person = $this->people->person();
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $sample = $this->sample(static fn (ReportQuery $query): array => [
            new ReportRowValues($person->publicId(), ['name' => $person->display_name, 'group' => 'a', 'count' => 1, 'dateOfBirth' => '1990-01-01']),
        ]);

        $response = $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $admin)->assertStatus(202);

        $cells = array_column((array) $response->json('result.rows.0.cells'), 'value', 'column');
        $this->assertSame($person->display_name, $cells['name']);
        $this->assertNull($cells['dateOfBirth'], 'A role at the members view level does not see a person\'s age.');
        $shown = $this->stored(Export::class)->where('report_run', (string) $response->json('id'))->firstOrFail();
        $this->assertSame([ExportPath::Shown, 1, 1], [$shown->path, $shown->row_count, $shown->people_count]);
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $shown->public_id)->where('type', 'sensitiveRead')->count());
    }

    public function test_a_period_is_set_beside_the_one_before_and_rows_are_grouped(): void
    {
        [$member, $caller] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        $sample = $this->sample(static fn (ReportQuery $query): array => [
            new ReportRowValues($member->publicId(), ['name' => $member->display_name, 'group' => 'a', 'count' => $query->to === now()->subDay()->format('Y-m-d') ? 4 : 7]),
            new ReportRowValues(null, ['group' => 'a', 'count' => 1]),
            new ReportRowValues(null, ['group' => 'b', 'count' => 2]),
        ], Permission::MoneyAccountView, Permission::MoneyAccountMineView, ReportPeriodType::Period);
        $from = now()->subDays(7)->format('Y-m-d');
        $to = now()->subDay()->format('Y-m-d');

        $response = $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', ['from' => $from, 'to' => $to, 'comparePrevious' => true, 'groupBy' => 'group'], $caller)->assertStatus(202);
        $this->assertAnswersAsDeclared($response);

        $this->assertSame([['column' => 'count', 'value' => 7, 'currency' => null]], ApiTestCase::withoutTags($response->json('result.totals')));
        $this->assertSame([['column' => 'count', 'value' => 10, 'currency' => null]], ApiTestCase::withoutTags($response->json('result.previousTotals')));
        $this->assertSame([now()->subDays(14)->format('Y-m-d'), now()->subDays(8)->format('Y-m-d')], [$sample->asked[1]->from, $sample->asked[1]->to]);
        $groups = array_map(static fn (array $row): array => array_column($row['cells'], 'value', 'column'), (array) $response->json('result.rows'));
        $this->assertSame([['a', 5], ['b', 2]], array_map(static fn (array $cells): array => [$cells['group'], $cells['count']], $groups));
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['comparePrevious' => true], $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView])[1])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['comparePrevious']]]);
    }

    public function test_a_heavy_report_is_worked_by_the_worker_and_its_person_is_told(): void
    {
        [$member, $caller] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        $sample = $this->sample(static fn (ReportQuery $query): array => [
            new ReportRowValues($member->publicId(), ['name' => $member->display_name, 'group' => 'a', 'count' => 3]),
        ], Permission::MoneyAccountView, Permission::MoneyAccountMineView, heavy: true);

        $started = $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $caller)->assertStatus(202);
        $this->assertAnswersAsDeclared($started);
        $this->assertSame(['waiting', null], [$started->json('state'), $started->json('result')]);
        $this->assertSame([], $sample->asked, 'A heavy report is not worked in the call.');
        $runId = (string) $started->json('id');

        $pushed = $this->pushed(RunHeavyReport::class, $runId);
        $this->assertCount(1, $pushed);
        $this->assertSame([1, 100, true], [$pushed[0]['maxTries'], $pushed[0]['timeout'], $pushed[0]['failOnTimeout']], 'Its work cannot be split: it is tried once, for the setting\'s seconds.');
        $this->app->call([new RunHeavyReport($runId, 100), 'handle']);
        $this->app->call([new RunHeavyReport($runId, 100), 'handle']);

        $this->assertCount(1, $sample->asked, 'A job tried again works nothing twice.');
        $read = $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $caller)->assertStatus(200);
        $this->assertSame(['done', 3], [$read->json('state'), $read->json('result.totals.0.value')]);
        $this->assertCount(2, $this->pushed(TellReportRun::class, $runId), 'A run found done is told again, which the notifier sends once.');
        $this->app->call([new TellReportRun($runId), 'handle']);
        $this->app->call([new TellReportRun($runId), 'handle']);
        $this->assertSame(ReportNotices::RUN_READY, $this->notifier->sent[ReportNotices::RUN_READY.'.'.$runId]['key']);
    }

    public function test_a_heavy_runs_person_a_transport_could_not_reach_at_first_is_told_by_the_next_try_and_once(): void
    {
        $this->realNotifier();
        [$member, $caller] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        $sample = $this->sample(static fn (ReportQuery $query): array => [], Permission::MoneyAccountView, Permission::MoneyAccountMineView, heavy: true);
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $caller)->assertStatus(202)->json('id');
        $this->app->call([new RunHeavyReport($runId, 100), 'handle']);
        $this->outbox->unavailable[$this->emailOf($member)] = 1;

        try {
            $this->app->call([new TellReportRun($runId), 'handle']);
            $this->fail('A message the transport cannot take now leaves the job to be tried again.');
        } catch (MessageNotYetSent) {
        }
        $this->app->call([new TellReportRun($runId), 'handle']);
        $this->app->call([new TellReportRun($runId), 'handle']);

        $this->assertCount(1, $this->outbox->to($this->emailOf($member)), 'The person is told once the transport can take it, and once.');
    }

    public function test_a_heavy_run_whose_report_throws_or_whose_job_failed_for_good_is_failed_and_its_person_told(): void
    {
        [, $caller] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        $throws = $this->sample(static fn (ReportQuery $query): array => throw new \RuntimeException('The report could not be read.'), Permission::MoneyAccountView, Permission::MoneyAccountMineView, heavy: true);
        $killed = $this->sample(static fn (ReportQuery $query): array => [], Permission::MoneyAccountView, Permission::MoneyAccountMineView, heavy: true);
        $thrownId = (string) $this->callOperation('POST', '/api/v1/reports/'.$throws->key().'/runs', [], $caller)->assertStatus(202)->json('id');
        $killedId = (string) $this->callOperation('POST', '/api/v1/reports/'.$killed->key().'/runs', [], $caller)->assertStatus(202)->json('id');

        $this->app->call([new RunHeavyReport($thrownId, 100), 'handle']);
        $row = DB::table('jobs')->where('payload', 'like', '%'.$killedId.'%')->where('payload', 'like', '%RunHeavyReport%')->sole();
        $queue = $this->app->make(QueueManager::class)->connection('database');
        $this->assertInstanceOf(DatabaseQueue::class, $queue);
        $job = new DatabaseJob($this->app, $queue, new DatabaseJobRecord($row), 'database', 'default');
        event(new JobFailed('database', $job, new \RuntimeException('Killed for its time.')));
        foreach ([$thrownId, $killedId] as $runId) {
            $this->app->call([new TellReportRun($runId), 'handle']);
        }

        foreach ([$thrownId, $killedId] as $runId) {
            $this->assertSame('failed', $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $caller)->assertStatus(200)->json('state'));
            $this->assertSame(ReportNotices::RUN_FAILED, $this->notifier->sent[ReportNotices::RUN_FAILED.'.'.$runId]['key'] ?? null, 'Its person is told, so nobody waits for a run that never comes.');
        }
        $this->assertSame([], $killed->asked);
    }

    #[Group('slow')]
    public function test_a_run_past_its_hours_is_not_found_to_read_before_the_purge_collects_it(): void
    {
        $this->settings->set(ReportsSettings::RUN_KEEP_HOURS, 1);
        $permissions = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView];
        [$person, $caller] = $this->signedIn($permissions);
        $runId = (string) $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $caller)->assertStatus(202)->json('id');
        $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $caller)->assertStatus(200);

        $this->travel(61)->minutes();
        $caller = $this->signedInAgain($person);

        $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $caller)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertTrue(DB::table('report_runs')->where('public_id', $runId)->exists(), 'Whether it stands is derived: the purge has not run.');
    }

    /**
     * The payloads of the jobs of a class for one run waiting on the queue.
     *
     * @param  class-string  $job  The job's class.
     * @param  string  $runId  The run's public id.
     * @return list<array<string, mixed>>
     */
    private function pushed(string $job, string $runId): array
    {
        $payloads = [];
        foreach (DB::table('jobs')->where('payload', 'like', '%'.$runId.'%')->orderBy('id')->pluck('payload') as $payload) {
            $decoded = json_decode((string) $payload, true, 32, JSON_THROW_ON_ERROR);
            if (is_array($decoded) && ($decoded['displayName'] ?? null) === $job) {
                $payloads[] = $decoded;
            }
        }

        return $payloads;
    }

    #[Group('slow')]
    public function test_a_key_without_the_export_permission_is_refused_a_personal_report_and_one_with_it_leaves_an_export(): void
    {
        $person = $this->people->person();
        $without = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $with = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, VisibilityClass::Name->seenWith(), Permission::ReportsReportRunExportPersonalData]);

        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $without)->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        $this->assertNotContains('peopleList', array_column((array) $this->callOperation('GET', '/api/v1/reports', null, $without)->json('items'), 'key'));

        $exportsBefore = $this->stored(Export::class)->where('path', ExportPath::KeyPull->value)->count();
        $response = $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $with)->assertStatus(202);
        $this->assertContains($person->public_id, array_column((array) $response->json('result.rows'), 'personId'));
        $export = $this->stored(Export::class)->where('path', ExportPath::KeyPull->value)->where('report_run', (string) $response->json('id'))->firstOrFail();
        $this->assertSame($exportsBefore + 1, $this->stored(Export::class)->where('path', ExportPath::KeyPull->value)->count());
        $this->assertSame(count((array) $response->json('result.rows')), $export->row_count);
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $export->public_id)->where('action', 'exported')->count());
    }
}
