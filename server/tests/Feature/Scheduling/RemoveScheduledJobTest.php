<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;

/**
 * The operation removeScheduledJob (docs/design.md OPS-12, SEC-10): a job a person scheduled is removed,
 * audited, and a row the caller cannot reach is answered exactly as one that does not exist.
 */
final class RemoveScheduledJobTest extends JobsTestCase
{
    public function test_a_row_is_removed_audited_and_cannot_be_removed_twice(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemScheduledJobCreate);
        $this->permissions->hold($adminId, Permission::SystemScheduledJobDelete);
        $id = $this->schedule($as);
        $this->permissions->reach($adminId, $id);

        $response = $this->callOperationFromRead('DELETE', '/api/v1/scheduledJobs/'.$id, headers: $as);

        $response->assertStatus(204)->assertContent('');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(0, DB::table('scheduled_jobs')->where('public_id', $id)->count());
        $this->assertSame(['created', 'deleted'], DB::table('audit_entries')->where('record_type', 'scheduledJob')
            ->where('record_public_id', $id)->orderBy('sequence')->pluck('action')->all());
        $this->callOperationFromRead('DELETE', '/api/v1/scheduledJobs/'.$id, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_row_the_caller_cannot_reach_is_answered_as_one_that_does_not_exist(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemScheduledJobCreate);
        $this->permissions->hold($adminId, Permission::SystemScheduledJobDelete);
        [$otherId, $other] = $this->person();
        $this->permissions->hold($otherId, Permission::SystemScheduledJobCreate);
        $this->permissions->hold($otherId, Permission::SystemScheduledJobDelete);
        $id = $this->schedule($other);
        $this->permissions->reach($otherId, $id);

        $notTheirs = $this->callOperationFromRead('DELETE', '/api/v1/scheduledJobs/'.$id, headers: $as);
        $missing = $this->callOperationFromRead('DELETE', '/api/v1/scheduledJobs/'.$this->ids->next()->value, headers: $as);
        $malformed = $this->callOperationFromRead('DELETE', '/api/v1/scheduledJobs/notAnId', headers: $as);

        $notTheirs->assertStatus(404);
        $missing->assertStatus(404);
        $malformed->assertStatus(404);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
        $this->assertSame(1, DB::table('scheduled_jobs')->where('public_id', $id)->count());
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemScheduledJobCreate);
        $this->permissions->hold($adminId, Permission::SystemScheduledJobDelete);
        $id = $this->schedule($as);
        $this->permissions->reach($adminId, $id);

        $this->callOperationFromRead('DELETE', '/api/v1/scheduledJobs/'.$id.'?reason=done', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->assertSame(1, DB::table('scheduled_jobs')->where('public_id', $id)->count());
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemScheduledJobCreate);
        $this->permissions->hold($adminId, Permission::SystemScheduledJobDelete);
        $id = $this->schedule($as);
        [, $plain] = $this->person();

        $this->callOperationFromRead('DELETE', '/api/v1/scheduledJobs/'.$id)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperationFromRead('DELETE', '/api/v1/scheduledJobs/'.$id, headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * Schedule a job through the operation.
     *
     * @param  array<string, string>  $as  The scheduler's header.
     * @return string The row's id.
     */
    private function schedule(array $as): string
    {
        $this->reauthentications->given = true;

        return (string) $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'morning'], $as)
            ->assertStatus(201)->json('id');
    }
}
