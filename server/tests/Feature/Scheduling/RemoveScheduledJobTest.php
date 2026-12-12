<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;

/**
 * The operation removeScheduledJob (docs/design.md OPS-12, SEC-10): a job a person scheduled is removed,
 * audited, and not found once it is gone. The test's permission function answers the record step too.
 */
final class RemoveScheduledJobTest extends JobsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->askTheDoubleForAuthorization();
    }

    public function test_a_row_is_removed_audited_and_cannot_be_removed_twice(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemScheduledJobCreate);
        $this->permissions->grant($adminId, Permission::SystemScheduledJobDelete);
        $id = $this->schedule($as);
        $this->permissions->authorize($adminId, $id);

        $response = $this->callOperationFromRead('DELETE', '/api/v1/scheduledJobs/'.$id, headers: $as);

        $response->assertStatus(204)->assertContent('');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(0, DB::table('scheduled_jobs')->where('public_id', $id)->count());
        $this->assertSame(['created', 'deleted'], DB::table('audit_entries')->where('record_type', 'scheduledJob')
            ->where('record_public_id', $id)->orderBy('sequence')->pluck('action')->all());
        $this->callOperationFromRead('DELETE', '/api/v1/scheduledJobs/'.$id, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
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
