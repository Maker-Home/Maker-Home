<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use Illuminate\Support\Facades\DB;

/**
 * The operation scheduleJob (docs/design.md OPS-12, D134, SEC-59, AUD-4): a person with the permission and
 * a reauthentication puts a schedulable job on a schedule with the parameters it declares, audited, and nothing
 * else can be scheduled.
 */
final class ScheduleJobTest extends JobsTestCase
{
    public function test_a_job_is_scheduled_audited_and_answered_as_declared_and_not_stored(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemScheduledJobCreate);
        $this->reauthentications->given = true;
        $name = $this->ownName('scheduled');

        $response = $this->callOperation('POST', '/api/v1/scheduledJobs', [
            'job' => 'testing.recordThing',
            'schedule' => 'morning',
            'parameters' => ['name' => $name, 'count' => 3, 'flag' => true],
        ], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $response->assertJsonPath('job', 'testing.recordThing')
            ->assertJsonPath('builtIn', false)
            ->assertJsonPath('schedule', 'morning')
            ->assertJsonPath('runAt', null)
            ->assertJsonPath('parameters.name', $name)
            ->assertJsonPath('parameters.flag', true)
            ->assertJsonPath('scheduledByPersonId', $adminId->value)
            ->assertJsonPath('lastRunAt', null);
        $this->assertEquals(3, $response->json('parameters.count'));
        $id = (string) $response->json('id');
        $entry = DB::table('audit_entries')->where('record_type', 'scheduledJob')->where('record_public_id', $id)->first();
        $this->assertNotNull($entry);
        $this->assertSame('created', $entry->action);
        $this->assertSame($adminId->value, $entry->actor_person_id);
        $this->assertSame('scheduleJob', $entry->operation_id);
        $this->assertSame([Reauthentication::Recent, 'scheduleJob', []], $this->reauthentications->asked[0]);
    }

    public function test_a_one_off_job_needs_its_time_and_only_it_has_one(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemScheduledJobCreate);
        $this->reauthentications->given = true;
        $runAt = now()->addYear()->startOfSecond();

        $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'once'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['runAt']]]);
        $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'morning', 'runAt' => $runAt->format('Y-m-d\TH:i:sP')], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['runAt']]]);
        $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'once', 'runAt' => $runAt->format('Y-m-d\TH:i:sP')], $as)
            ->assertStatus(201)->assertJsonPath('schedule', 'once')->assertJsonPath('runAt', $runAt->utc()->format('Y-m-d\TH:i:s\Z'));
    }

    public function test_only_a_schedulable_job_with_the_parameters_it_declares_is_scheduled(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemScheduledJobCreate);
        $this->reauthentications->given = true;
        $before = DB::table('scheduled_jobs')->count();

        foreach ([
            [['job' => 'App\Jobs\RateLimits\PurgeSecurityEvents', 'schedule' => 'morning'], 'job'],
            [['job' => 'Tests\Support\Scheduling\NotSchedulableJob', 'schedule' => 'morning'], 'job'],
            [['job' => 'testing.recordThing', 'schedule' => 'morning'], 'parameters.name'],
            [['job' => 'testing.recordThing', 'schedule' => 'morning', 'parameters' => ['name' => 'x', 'other' => 1]], 'parameters.other'],
            [['job' => 'testing.recordThing', 'schedule' => 'morning', 'parameters' => ['name' => 'x', 'count' => true]], 'parameters.count'],
            [['job' => 'testing.recordThing', 'schedule' => 'morning', 'parameters' => ['name' => 7]], 'parameters.name'],
        ] as [$body, $field]) {
            $this->callOperation('POST', '/api/v1/scheduledJobs', $body, $as)
                ->assertStatus(422)->assertJsonPath('error.code', 'notSchedulable')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
        $this->assertSame($before, DB::table('scheduled_jobs')->count());
    }
}
