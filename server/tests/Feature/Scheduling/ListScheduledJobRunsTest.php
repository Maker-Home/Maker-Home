<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Services\Scheduling\SchedulerRuns;

/**
 * The operation listScheduledJobRuns (docs/design.md OPS-12): every run with its status, process, host,
 * start and end, the newest first, filtered by job, by row and by status; a skipped run reads as failed.
 */
final class ListScheduledJobRunsTest extends JobsTestCase
{
    public function test_the_runs_of_one_job_are_listed_newest_first_and_not_stored(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView);
        $job = 'testing.'.lcfirst($this->ownName('runs'));
        $runs = $this->app->make(SchedulerRuns::class);
        $runs->finish($runs->start($job), null);
        $runs->finish($runs->start($job), 'It failed.');
        $runs->skipped($job);
        $running = $runs->start($job);

        $response = $this->callOperation('GET', '/api/v1/scheduledJobRuns?job='.urlencode($job), headers: $as);

        $response->assertStatus(200)->assertJsonPath('nextCursor', null);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['running', 'failed', 'failed', 'succeeded'], array_column((array) $response->json('items'), 'status'));
        $response->assertJsonPath('items.0.endedAt', null)
            ->assertJsonPath('items.0.job', $job)
            ->assertJsonPath('items.0.scheduledJobId', null)
            ->assertJsonPath('items.0.processId', getmypid());
        $this->assertIsString($response->json('items.0.host'));
        $this->assertIsString($response->json('items.1.endedAt'));
        $runs->finish($running, null);
    }

    public function test_runs_are_filtered_by_status_and_by_row_and_paged(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView);
        $job = 'testing.'.lcfirst($this->ownName('filtered'));
        $row = $this->ids->next()->value;
        $runs = $this->app->make(SchedulerRuns::class);
        $runs->finish($runs->start($job, $row), null);
        $runs->skipped($job, $row);
        $runs->finish($runs->start($job), null);

        $failed = $this->callOperation('GET', '/api/v1/scheduledJobRuns?job='.urlencode($job).'&status=failed', headers: $as)->assertStatus(200);
        $ofRow = $this->callOperation('GET', '/api/v1/scheduledJobRuns?scheduledJobId='.$row, headers: $as)->assertStatus(200);
        $first = $this->callOperation('GET', '/api/v1/scheduledJobRuns?job='.urlencode($job).'&limit=2', headers: $as)->assertStatus(200);
        $second = $this->callOperation('GET', '/api/v1/scheduledJobRuns?job='.urlencode($job).'&limit=2&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);

        $this->assertSame([$row], array_column((array) $failed->json('items'), 'scheduledJobId'));
        $this->assertSame(['failed', 'succeeded'], array_column((array) $ofRow->json('items'), 'status'));
        $this->assertCount(2, (array) $first->json('items'));
        $this->assertCount(1, (array) $second->json('items'));
        $second->assertJsonPath('nextCursor', null);
    }

    public function test_an_undeclared_input_field_and_an_unknown_status_are_refused(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView);

        $this->callOperation('GET', '/api/v1/scheduledJobRuns?host=here', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['host']]]);
        $this->callOperation('GET', '/api/v1/scheduledJobRuns?status=skipped', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['status']]]);
        $this->callOperation('GET', '/api/v1/scheduledJobRuns?scheduledJobId=no-such-id', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['scheduledJobId']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $plain] = $this->person();
        [$memberId, $personal] = $this->person(TokenScope::PersonalToken);
        $this->permissions->hold($memberId, Permission::SystemJobView);

        $this->callOperation('GET', '/api/v1/scheduledJobRuns')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/scheduledJobRuns', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/scheduledJobRuns', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
