<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Jobs\Imports\PurgeImportRuns;
use App\Jobs\Imports\RunImport;
use App\Services\Imports\ImportRuns;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportSettings;
use App\Support\JobQueue\LongQueue;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/**
 * How runs are kept and how long one may take (docs/design.md MIG-3, R86, R88): runs and their lists
 * are purged past the setting's age but for each source's latest finished run and any run in progress;
 * a queued run carries its own time limit from the setting, is tried twice, so a second try after its
 * worker was killed finds the run settled and leaves it, and the queue never hands a run still within its
 * limit to a second worker.
 */
final class ImportRunKeepingTest extends ImportsTestCase
{
    public function test_old_runs_are_purged_with_their_lists_but_each_sources_latest_finished_run(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('x1', ''));
        $oldest = $this->importFrom($source, true);
        $older = $this->importFrom($source, true);
        $this->travel(ImportSettings::DEFAULT_KEEP_DAYS + 1)->days();
        $waiting = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $waiting);
        $this->assertNotEmpty($this->unplacedOf($oldest));

        $this->app->call([new PurgeImportRuns, 'handle']);

        $this->assertNull($this->runs()->find($oldest->publicId->value), 'An old run is removed.');
        $this->assertSame([], $this->unplacedOf($oldest), 'With what it could not place.');
        $this->assertSame(0, DB::table('import_comparison_rows')->where('import_run_id', $oldest->id)->count(), 'And its comparison.');
        $this->assertNotNull($this->runs()->find($older->publicId->value), 'The source\'s latest finished run stays, whatever its age.');
        $this->assertNotNull($this->runs()->find($waiting->publicId->value), 'A run in progress is never removed.');
    }

    public function test_the_purge_is_scheduled_daily(): void
    {
        $events = array_filter($this->app->make(Schedule::class)->events(), static fn (object $event): bool => str_contains((string) $event->description, 'PurgeImportRuns'));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', array_values($events)[0]->expression);
    }

    public function test_a_queued_run_has_its_own_time_limit_and_is_tried_twice(): void
    {
        $source = $this->source();
        $this->settings->set(ImportSettings::RUN_SECONDS, 2400);

        $run = $this->runs()->start($source, true, null, null);

        $this->assertInstanceOf(ImportRunRecord::class, $run);
        $payload = json_decode((string) DB::table('jobs')->orderByDesc('id')->value('payload'), true);
        $this->assertIsArray($payload);
        $this->assertSame(RunImport::class, $payload['displayName']);
        $this->assertSame([2400, 2, true], [$payload['timeout'], $payload['maxTries'], $payload['failOnTimeout']], 'Tried twice, and failed at once by the timeout.');
        $this->settings->set(ImportSettings::RUN_SECONDS, 999999);
        $this->assertSame(ImportSettings::MOST_RUN_SECONDS, $this->app->make(ImportRuns::class)->runSeconds(), 'The setting is held inside its bounds.');
    }

    public function test_the_job_queue_never_hands_a_run_within_its_limit_to_a_second_worker(): void
    {
        $job = new RunImport('h4Tq9ZsL', ImportSettings::MOST_RUN_SECONDS);

        $this->assertSame([LongQueue::CONNECTION, LongQueue::CONNECTION], [$job->connection, $job->queue], 'A run goes by the connection and the list of long jobs.');
        $this->assertSame(LongQueue::CONNECTION, config('queue.connections.'.LongQueue::CONNECTION.'.queue'));
        $this->assertGreaterThan(ImportSettings::MOST_RUN_SECONDS, (int) config('queue.connections.'.LongQueue::CONNECTION.'.retry_after'));
        $this->assertLessThan(ImportSettings::MOST_RUN_SECONDS, (int) config('queue.connections.database.retry_after'), 'The default connection hands a job a killed worker held on within minutes.');
    }
}
