<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\HookName;
use App\Jobs\IntegrationKeys\AnnounceQuietKeys;
use App\Services\IntegrationKeys\QuietKeyAnnouncements;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/**
 * Keys that go quiet and are heard from again (docs/design.md INT-14): a key expected to call at least
 * every so often that has not is quiet, derived from its stamp; the daily job announces
 * `integration.quiet` once when that becomes true and `integration.heard` once when it calls again, and
 * running it twice announces nothing more. A key not expected to call, and a revoked key, are never
 * quiet.
 */
final class QuietKeysTest extends IntegrationKeysTestCase
{
    public function test_quiet_and_heard_are_each_announced_once_however_often_the_job_runs(): void
    {
        $admin = $this->admin();
        $this->travelTo(now()->startOfMinute());
        $key = $this->makeKey($admin['headers'], ['system.integrationKey.view'], ['heartbeatIntervalSeconds' => 3600]);
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($key['key']))->assertStatus(200);
        $calledAt = now()->utc()->format('Y-m-d\TH:i:s\Z');

        $this->travel(59)->minutes();
        $this->runJob();
        $this->assertSame([], $this->about(HookName::IntegrationQuiet, $key['id']), 'Not quiet within the hour.');

        $this->travel(1)->minutes();
        $this->runJob();
        $this->assertSame([], $this->about(HookName::IntegrationQuiet, $key['id']), 'Not quiet within the minute a stamp may lag its call.');

        $this->travel(2)->minutes();
        $this->runJob();
        $this->runJob();
        $this->assertSame([['integrationKeyId' => $key['id'], 'lastUsedAt' => $calledAt, 'heartbeatIntervalSeconds' => 3600]], $this->about(HookName::IntegrationQuiet, $key['id']));
        // The admin's role has sat idle past its time, so the second factor is proven again (SEC-21).
        $this->callers->proveSecondFactor($admin['session']);
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$key['id'], headers: $admin['headers'])->assertJsonPath('quiet', true);
        $this->assertSame([], $this->about(HookName::IntegrationHeard, $key['id']));

        $this->travel(1)->minutes();
        $this->callOperation('GET', '/api/v1/integrationKeys?limit=1', headers: $this->withKey($key['key']))->assertStatus(200);
        $heardAt = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $this->runJob();
        $this->runJob();

        $this->assertSame([['integrationKeyId' => $key['id'], 'lastUsedAt' => $heardAt]], $this->about(HookName::IntegrationHeard, $key['id']));
        $this->assertCount(1, $this->about(HookName::IntegrationQuiet, $key['id']));
        $this->callOperation('GET', '/api/v1/integrationKeys/'.$key['id'], headers: $admin['headers'])->assertJsonPath('quiet', false);

        $this->travel(2)->hours();
        $this->runJob();
        $this->assertCount(2, $this->about(HookName::IntegrationQuiet, $key['id']), 'Quiet again after it was heard, and announced again.');
    }

    public function test_a_key_that_never_called_goes_quiet_from_when_it_was_made(): void
    {
        $admin = $this->admin();
        $this->travelTo(now()->startOfMinute());
        $key = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['heartbeatIntervalSeconds' => 600]);

        $this->travel(12)->minutes();
        $this->runJob();

        $this->assertSame([['integrationKeyId' => $key['id'], 'lastUsedAt' => null, 'heartbeatIntervalSeconds' => 600]], $this->about(HookName::IntegrationQuiet, $key['id']));
    }

    public function test_a_key_not_expected_to_call_and_a_revoked_key_are_never_quiet(): void
    {
        $admin = $this->admin();
        $this->travelTo(now()->startOfMinute());
        $unexpected = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view']);
        $revoked = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['heartbeatIntervalSeconds' => 60]);
        $cleared = $this->makeKey($admin['headers'], ['system.job.view', 'system.scheduledJob.view'], ['heartbeatIntervalSeconds' => 60]);
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$revoked['id'], headers: $this->withTagOf('/api/v1/integrationKeys/'.$revoked['id'], $admin['headers']))->assertStatus(200);
        $this->travel(5)->minutes();
        $this->runJob();
        $this->assertCount(1, $this->about(HookName::IntegrationQuiet, $cleared['id']));
        $this->callOperation('PATCH', '/api/v1/integrationKeys/'.$cleared['id'], ['heartbeatIntervalSeconds' => null], $this->withTagOf('/api/v1/integrationKeys/'.$cleared['id'], $admin['headers']))->assertStatus(200);
        $this->runJob();

        $this->assertSame([], $this->about(HookName::IntegrationQuiet, $unexpected['id']));
        $this->assertSame([], $this->about(HookName::IntegrationQuiet, $revoked['id']));
        $this->assertSame([], $this->about(HookName::IntegrationHeard, $cleared['id']), 'A key no longer expected is not heard from.');
        $this->assertNull(DB::table('key_activity')->join('integration_keys', 'integration_keys.id', '=', 'key_activity.integration_key_id')
            ->where('integration_keys.public_id', $cleared['id'])->value('quiet_announced_at'), 'Its claim is cleared.');
    }

    public function test_the_job_is_schedulable_and_scheduled_daily(): void
    {
        $this->assertContains(AnnounceQuietKeys::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === AnnounceQuietKeys::key()));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events[0]->expression);
        $this->assertSame([], AnnounceQuietKeys::parameters());
    }

    /**
     * Run the daily job once, as the scheduler would.
     */
    private function runJob(): void
    {
        $this->app->call([new AnnounceQuietKeys, 'handle'], ['announcements' => $this->app->make(QuietKeyAnnouncements::class)]);
    }

    /**
     * What each hook of a name announced about one key said.
     *
     * @param  HookName  $hook  The hook.
     * @param  string  $keyId  The key's id.
     * @return list<array<string, string|int|bool|null>>
     */
    private function about(HookName $hook, string $keyId): array
    {
        return array_values(array_filter($this->announced($hook), static fn (array $about): bool => $about['integrationKeyId'] === $keyId));
    }
}
