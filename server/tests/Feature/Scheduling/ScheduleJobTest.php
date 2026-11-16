<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Contracts\CallerIdentifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Support\Api\Caller;
use App\Support\PublicId;
use Illuminate\Http\Request;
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
        $this->permissions->hold($adminId, Permission::SystemJobSchedule);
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
        $this->permissions->hold($adminId, Permission::SystemJobSchedule);
        $this->reauthentications->given = true;
        $runAt = now()->addYear()->startOfSecond();

        $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'once'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['runAt']]]);
        $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'morning', 'runAt' => $runAt->format('Y-m-d\TH:i:sP')], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['runAt']]]);
        $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'once', 'runAt' => $runAt->format('Y-m-d\TH:i:sP')], $as)
            ->assertStatus(201)->assertJsonPath('schedule', 'once')->assertJsonPath('runAt', $runAt->utc()->format('Y-m-d\TH:i:s\Z'));
    }

    public function test_only_a_schedulable_job_with_the_parameters_it_declares_is_scheduled(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobSchedule);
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

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobSchedule);
        $this->reauthentications->given = true;

        $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'morning', 'scheduledByPersonId' => $adminId->value], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['scheduledByPersonId']]]);
        $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'yearly'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['schedule']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobSchedule);
        [, $plain] = $this->person();
        [$memberId, $personal] = $this->person(TokenScope::PersonalToken);
        $this->permissions->hold($memberId, Permission::SystemJobSchedule);
        $body = ['job' => 'scheduling.purgeRuns', 'schedule' => 'morning'];

        $this->callOperation('POST', '/api/v1/scheduledJobs', $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('POST', '/api/v1/scheduledJobs', $body, $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/scheduledJobs', $body, $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', '/api/v1/scheduledJobs', $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
    }

    public function test_a_key_alone_is_refused_by_the_permission_function_and_nothing_is_made(): void
    {
        $keyId = $this->ids->next();
        $this->permissions->hold($keyId, Permission::SystemJobSchedule);
        $this->reauthentications->given = true;
        $this->app->instance(CallerIdentifier::class, new class($keyId) implements CallerIdentifier
        {
            /**
             * @param  PublicId  $keyId  The key every call comes with.
             */
            public function __construct(private readonly PublicId $keyId) {}

            /**
             * The key alone.
             *
             * @param  Request  $request  The request.
             */
            #[\Override]
            public function identify(Request $request): Caller
            {
                return new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->keyId);
            }
        });
        $before = DB::table('scheduled_jobs')->count();

        $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'morning'])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($before, DB::table('scheduled_jobs')->count());
    }
}
