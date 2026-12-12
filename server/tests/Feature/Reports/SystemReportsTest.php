<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginFaultType;
use App\Http\Requests\ReportRuns\RunReportRequest;
use App\Services\Integrations\PluginFaults;
use App\Services\JobQueue\JobQueueItems;
use App\Services\Memberships\MembershipDays;
use App\Support\JobQueue\QueuedJobDetails;
use App\Support\JobQueue\QueueItem;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\JobQueue\WriteThingJob;

/**
 * The two reports of the system (docs/design.md REP-4, INT-11, OPS-4): the plugins' faults in a period,
 * counted for each plugin and type with the day of the last, the period before beside them; and the jobs
 * failed for good now, counted by type of work, an item tried again leaving the count.
 *
 * The clock is stopped at a moment of this test's own, far from where other tests count; plugins are
 * looked for by their names, and failed jobs are counted before and after.
 */
final class SystemReportsTest extends ReportsTestCase
{
    private MembershipDays $days;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->days = $this->app->make(MembershipDays::class);
        $this->travelTo(CarbonImmutable::now('UTC')->addYears(2)->addDays(random_int(1, 1500))->setTime(12, 0));
    }

    public function test_plugin_faults_are_counted_by_plugin_and_type_with_the_period_before_beside_them(): void
    {
        $first = $this->transport();
        $second = $this->transport();
        $faults = $this->app->make(PluginFaults::class);
        $this->travel(-3)->days();
        $faults->record($first, 'messageTransportInterface.send', PluginFaultType::Threw, 'It threw.');
        $this->travel(3)->days();
        $faults->record($first, 'messageTransportInterface.send', PluginFaultType::Threw, 'It threw.');
        $faults->record($first, 'messageTransportInterface.send', PluginFaultType::Threw, 'It threw again.');
        $faults->record($first, 'messageTransportInterface.send', PluginFaultType::TimedOut, 'It took too long.');
        $faults->record($second, 'messageTransportInterface.selfTest', PluginFaultType::Nonsense, 'A value it answered breaks its contract.');
        [, $as] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);

        $response = $this->runReport('pluginFaults', ['from' => $this->day(-1), 'to' => $this->day(0), 'comparePrevious' => true], $as);

        $expected = [
            $first->name() => [
                ['plugin' => $first->name(), 'type' => 'Threw an error', 'faults' => 2, 'last' => $this->day(0)],
                ['plugin' => $first->name(), 'type' => 'Timed out', 'faults' => 1, 'last' => $this->day(0)],
            ],
            $second->name() => [['plugin' => $second->name(), 'type' => 'Invalid answer', 'faults' => 1, 'last' => $this->day(0)]],
        ];
        ksort($expected, SORT_STRING);
        $this->assertSame(array_merge(...array_values($expected)), array_values(array_filter($this->rows($response), static fn (array $row): bool => isset($expected[$row['plugin']]))), 'A fault before the period is left out.');
        $this->assertStringNotContainsString('It threw', (string) $response->getContent(), 'No summary is read.');
    }

    public function test_failed_jobs_count_a_failed_item_by_its_type_and_drop_it_once_it_is_tried_again(): void
    {
        $queue = 'report-'.$this->ids->next()->value;
        [, $as] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::SystemJobView, Permission::SystemScheduledJobView]);
        $before = $this->failedOfType($as);
        $item = $this->failedItem($queue);

        $failed = $this->runReport('failedJobs', [], $as);

        $row = array_values(array_filter($this->rows($failed), static fn (array $row): bool => $row['job'] === 'writeThingJob'))[0] ?? [];
        $this->assertSame([($before['failed'] ?? 0) + 1, $this->day(0)], [$row['failed'] ?? null, $row['lastFailed'] ?? null]);
        $this->assertStringNotContainsString('told to fail', (string) $failed->getContent(), 'No error text is read.');
        $items = $this->app->make(JobQueueItems::class);
        $this->assertInstanceOf(QueueItem::class, DB::transaction(static fn (): mixed => $items->retry($item)));
        $this->assertSame($before['failed'] ?? null, $this->failedOfType($as)['failed'] ?? null, 'An item tried again leaves the count.');
    }

    /**
     * Call an operation, as the base class does, forgetting the form request of a run after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(RunReportRequest::class);

        return $response;
    }

    /**
     * A job of the test's own that failed for good on a queue a worker serves, stored as the queue stores
     * a failure.
     *
     * @param  string  $queue  The queue.
     */
    private function failedItem(string $queue): QueueItem
    {
        $served = $this->app->make(JobQueueItems::class)->servedQueues;
        $this->app->when(JobQueueItems::class)->needs('$servedQueues')->give(static fn (): array => [...$served, $queue]);
        $this->app->forgetInstance(JobQueueItems::class);
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new WriteThingJob('fail'))->onQueue($queue)));
        $row = DB::table('jobs')->where('queue', $queue)->first();
        $this->assertNotNull($row);
        DB::table('jobs')->where('id', $row->id)->delete();
        $this->app->make(FailedJobProviderInterface::class)->log('database', $queue, (string) $row->payload, new \RuntimeException('The job was told to fail.'));
        $id = QueuedJobDetails::fromPayload((array) json_decode((string) $row->payload, true))?->id;
        $item = $this->app->make(JobQueueItems::class)->find((string) $id);
        $this->assertInstanceOf(QueueItem::class, $item);

        return $item;
    }

    /**
     * The failed jobs report's row of the test's type of job, its cells by column; empty where it has none.
     *
     * @param  array<string, string>  $as  Who runs it.
     * @return array<string, mixed>
     */
    private function failedOfType(array $as): array
    {
        return array_values(array_filter($this->rows($this->runReport('failedJobs', [], $as)), static fn (array $row): bool => $row['job'] === 'writeThingJob'))[0] ?? [];
    }

    /**
     * A day some days from today, `Y-m-d`.
     *
     * @param  int  $days  How many days on; a negative count goes back.
     */
    private function day(int $days): string
    {
        return $this->days->dayOf(CarbonImmutable::now()->addDays($days));
    }

    /**
     * Run a report through its operation, answered as declared.
     *
     * @param  string  $report  Its key.
     * @param  array<string, mixed>  $body  The period, and anything else asked.
     * @param  array<string, string>  $as  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(string $report, array $body, array $as): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $body, $as)->assertStatus(202);
        $this->assertRespondsAsDeclared($response);
        $this->assertSame('done', $response->json('state'));

        return $response;
    }

    /**
     * A run's rows, each its cells by column.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return list<array<string, mixed>>
     */
    private function rows(TestResponse $response): array
    {
        return array_map(static fn (array $row): array => array_column((array) $row['cells'], 'value', 'column'), array_values((array) $response->json('result.rows')));
    }
}
