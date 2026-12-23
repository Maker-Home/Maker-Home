<?php

declare(strict_types=1);

namespace Tests\Feature\JobQueue;

use App\Enums\Catalogue\Permission;
use App\Services\Scheduling\SchedulerRuns;
use Carbon\CarbonImmutable;
use Tests\Support\Audit\AuditTestTables;

/**
 * The counts readSystemStatus answers of the job queue and the scheduler (ADM-17, OPS-12,
 * `docs/reference/architecture.md`): the items waiting and failed, and the scheduler's runs that failed in the last 24 hours.
 * The run's database keeps what every other test left, so each count is read before and after.
 */
final class SystemStatusCountsTest extends JobQueueApiTestCase
{
    public function test_the_items_waiting_and_failed_and_the_runs_failed_in_the_last_day_are_counted(): void
    {
        AuditTestTables::ensure();
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemJobView);
        $before = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);
        $runs = $this->app->make(SchedulerRuns::class);
        $now = CarbonImmutable::now();
        $this->travelTo($now->subHours(25));
        $runs->finish($runs->start('systemStatusCounts.old'), 'An old run failed.');
        $this->travelTo($now);

        $this->pushItem($this->ownName('waiting'));
        $this->failedItem($this->ownName('failed'));
        $runs->finish($runs->start('systemStatusCounts.new'), 'A run failed.');
        $runs->finish($runs->start('systemStatusCounts.fine'), null);
        $after = $this->callOperation('GET', '/api/v1/systemStatus', headers: $as);

        $after->assertStatus(200);
        $this->assertSame((int) $before->json('jobQueue.waitingCount') + 1, $after->json('jobQueue.waitingCount'));
        $this->assertSame((int) $before->json('jobQueue.failedCount') + 1, $after->json('jobQueue.failedCount'));
        $this->assertSame((int) $before->json('scheduler.failedRunCount') + 1, $after->json('scheduler.failedRunCount'));
    }
}
