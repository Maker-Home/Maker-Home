<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\Permission;
use App\Enums\Scheduling\Schedule;
use App\Models\Scheduling\ScheduledJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\FakeActorContext;

/**
 * Removing a job a person scheduled takes the tag of its row, since it has no read of one (docs/design.md
 * API-26, OPS-12), the clock stopped: it is refused without the tag, and from a tag a change of its schedule
 * moved past, with nothing removed and no audit entry, and taken from the current one. When it last ran is
 * worked out from its runs, so a run leaves its tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class ScheduledJobTagsTest extends JobsTestCase
{
    use GuardedWrites;

    public function test_removing_a_job_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemScheduledJobCreate);
        $this->permissions->grant($adminId, Permission::SystemScheduledJobDelete);
        $this->permissions->grant($adminId, Permission::SystemScheduledJobView);
        $this->reauthentications->given = true;
        $writes = ['removeScheduledJob' => [
            'record' => function () use ($adminId, $as): string {
                $id = (string) $this->callOperation('POST', '/api/v1/scheduledJobs', ['job' => 'scheduling.purgeRuns', 'schedule' => 'morning'], $as)->assertStatus(201)->json('id');
                $this->permissions->authorize($adminId, $id);

                return '/api/v1/scheduledJobs/'.$id;
            },
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers),
            'meanwhile' => function (string $read): void {
                $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): bool => (new ScheduledJob)->newQuery()->where('public_id', basename($read))->sole()->update(['schedule' => Schedule::Daily])));
            },
            'stored' => static fn (string $read): array => (array) DB::table('scheduled_jobs')->where('public_id', basename($read))->first(),
            'row' => '/api/v1/scheduledJobs',
        ]];

        $this->assertRefusedWithoutTag($writes, $as);
        $this->assertStaleRefusedAndCurrentTaken($writes, $as);
    }
}
