<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\ToolSessionEndReason;
use App\Enums\Catalogue\HookName;
use App\Jobs\Access\AnnounceEndedToolSessions;
use App\Models\Access\AccessRecord;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\ToolSessionAnnouncements;
use App\Services\Access\ToolSessions;
use App\Services\Audit\MigrationWindow;
use App\Services\Hooks\HookFanOut;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Scheduling\SchedulableJobs;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

/**
 * The hooks of a tool session (docs/design.md ACC-9, section 6.3, INT-8), the clock stopped, every check
 * real and every hook read from the outbox the real announcer writes: an allowed check at a tool announces
 * `session.started` with its ids and facts, and an extension announces nothing; a scan off, a reader's end,
 * a key revoked and a tool retired each announce `session.ended` with the reason, and a repeat end nothing;
 * the job run every minute announces a session past its limit once, as time up and not reported, and a
 * reader's late end after it announces nothing, and at its limit and for a minute after the job leaves it to
 * an end heard then; loaded past sessions announce nothing; a subscription that
 * carries no personal data is sent the ids alone; and the job's statements do not grow with the sessions
 * but for each hook's own.
 */
final class ToolSessionHooksTest extends ToolSessionsTestCase
{
    public function test_an_allowed_check_at_a_tool_announces_the_session_started_with_its_ids_and_facts(): void
    {
        $tool = $this->tool(['sessionMode' => 'onOnly', 'sessionSeconds' => 900]);
        $reader = $this->readerAt($tool);
        $person = $this->states->inGoodStanding();

        $id = (string) $this->scan($person, $reader)->json('sessionId');

        $now = CarbonImmutable::now('UTC');
        $this->assertSame([self::sorted([
            'ids' => ['toolSessionId' => $id, 'toolId' => $tool, 'personId' => $person->public_id, 'hardwareId' => $reader['id']],
            'facts' => ['mode' => 'onOnly', 'startedAt' => $now->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $now->addSeconds(900)->format('Y-m-d\TH:i:s\Z')],
        ])], $this->announcedOf(HookName::SessionStarted, $id));
    }

    public function test_an_extension_of_a_session_that_runs_on_only_announces_nothing(): void
    {
        $reader = $this->readerAt($this->tool(['sessionMode' => 'onOnly', 'sessionSeconds' => 600]));
        $person = $this->states->inGoodStanding();
        $id = (string) $this->scan($person, $reader)->json('sessionId');
        $this->travel(5)->minutes();

        $this->assertSame($id, $this->scan($person, $reader)->assertJsonPath('allowed', true)->json('sessionId'));

        $this->assertCount(1, $this->announcedOf(HookName::SessionStarted, $id));
        $this->assertSame([], $this->announcedOf(HookName::SessionEnded, $id));
    }

    public function test_a_scan_off_and_a_readers_end_each_announce_the_session_ended_with_the_reason(): void
    {
        $tool = $this->tool();
        $reader = $this->readerAt($tool);
        $person = $this->states->inGoodStanding();
        $scannedOff = (string) $this->scan($person, $reader)->json('sessionId');
        $this->travel(72)->minutes();
        $this->scan($person, $reader)->assertJsonPath('reason', 'sessionEnded');
        $done = (string) $this->scan($person, $reader)->json('sessionId');
        $this->travel(10)->minutes();
        $this->end($done, $reader['headers'], ['reason' => 'done'])->assertStatus(204);

        $now = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');
        $ids = ['toolId' => $tool, 'personId' => $person->public_id, 'hardwareId' => $reader['id']];
        $this->assertSame([self::sorted([
            'ids' => ['toolSessionId' => $scannedOff, ...$ids],
            'facts' => ['endedAt' => CarbonImmutable::now('UTC')->subMinutes(10)->format('Y-m-d\TH:i:s\Z'), 'endReason' => 'scannedOff', 'endReported' => true, 'seconds' => 4320],
        ])], $this->announcedOf(HookName::SessionEnded, $scannedOff));
        $this->assertSame([self::sorted([
            'ids' => ['toolSessionId' => $done, ...$ids],
            'facts' => ['endedAt' => $now, 'endReason' => 'done', 'endReported' => true, 'seconds' => 600],
        ])], $this->announcedOf(HookName::SessionEnded, $done));
    }

    public function test_a_repeat_of_a_readers_end_announces_nothing(): void
    {
        $reader = $this->readerAt($this->tool());
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        $this->end($id, $reader['headers'], ['reason' => 'idle'])->assertStatus(204);
        $this->travel(1)->minutes();

        $this->end($id, $reader['headers'], ['reason' => 'done'])->assertStatus(204);

        $ended = $this->announcedOf(HookName::SessionEnded, $id);
        $this->assertCount(1, $ended);
        $this->assertSame('idle', $ended[0]['facts']['endReason'] ?? null);
    }

    public function test_a_key_revoked_and_a_tool_retired_each_announce_the_session_ended_as_stopped(): void
    {
        $reader = $this->readerAt($this->tool());
        $revoked = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        $key = '/api/v1/integrationKeys/'.$this->keyOf($reader['id'])->public_id;
        $this->callOperationFromRead('DELETE', $key, headers: $this->withTagOf($key, $this->manager['headers']))->assertStatus(200);

        $tool = $this->tool();
        $other = $this->readerAt($tool);
        $retired = (string) $this->scan($this->states->inGoodStanding(), $other)->json('sessionId');
        $this->app->make(MigrationWindow::class)->during(static fn (): int => DB::table('hardware')->where('public_id', $other['id'])->update(['tool_id' => null]));
        $this->callOperationFromRead('DELETE', '/api/v1/tools/'.$tool, headers: $this->manager['headers'])->assertStatus(200);

        foreach ([$revoked, $retired] as $id) {
            $ended = $this->announcedOf(HookName::SessionEnded, $id);
            $this->assertCount(1, $ended);
            $this->assertSame(['stopped', true], [$ended[0]['facts']['endReason'] ?? null, $ended[0]['facts']['endReported'] ?? null]);
        }
    }

    public function test_the_job_announces_a_session_past_its_limit_once_as_time_up_and_a_late_end_announces_nothing_more(): void
    {
        $this->assertContains(AnnounceEndedToolSessions::class, $this->app->make(SchedulableJobs::class)->all());
        $event = collect($this->app->make(Schedule::class)->events())->first(static fn (mixed $event): bool => $event->description === AnnounceEndedToolSessions::key());
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression, 'Run every minute.');

        $tool = $this->tool(['sessionSeconds' => 600]);
        $reader = $this->readerAt($tool);
        $person = $this->states->inGoodStanding();
        $id = (string) $this->scan($person, $reader)->json('sessionId');
        $limit = CarbonImmutable::now('UTC')->addSeconds(600)->format('Y-m-d\TH:i:s\Z');
        $this->travel(600)->seconds();
        $this->assertFalse($this->readTool($tool)->json('inUse'), 'Ended at its limit.');
        $this->runJob();
        $this->assertSame([], $this->announcedOf(HookName::SessionEnded, $id), 'At its limit the job leaves it to an end heard then.');
        $this->travel(ToolSessionAnnouncements::GRACE - 1)->seconds();
        $this->runJob();
        $this->assertSame([], $this->announcedOf(HookName::SessionEnded, $id), 'Not until the grace has passed.');
        $this->travel(1)->seconds();

        $this->runJob();
        $this->runJob();

        $this->assertSame([self::sorted([
            'ids' => ['toolSessionId' => $id, 'toolId' => $tool, 'personId' => $person->public_id, 'hardwareId' => $reader['id']],
            'facts' => ['endedAt' => $limit, 'endReason' => 'timeUp', 'endReported' => false, 'seconds' => 600],
        ])], $this->announcedOf(HookName::SessionEnded, $id));
        $this->assertNull($this->storedSession($id)->ended_at, 'The job writes nothing on the session.');

        $this->end($id, $reader['headers'], ['reason' => 'timeUp'])->assertStatus(204);
        $this->assertSame(ToolSessionEndReason::TimeUp, $this->storedSession($id)->end_reason);
        $this->assertCount(1, $this->announcedOf(HookName::SessionEnded, $id), 'A late end announces nothing more.');
    }

    public function test_a_loaded_past_session_and_one_written_already_past_its_limit_announce_nothing(): void
    {
        $reader = $this->readerAt($this->tool());
        $live = $this->storedSession((string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId'));
        $tool = $this->stored(Tool::class)->whereKey($live->tool_id)->sole();
        $person = $this->stored(Person::class)->whereKey($live->person_id)->sole();
        $key = $this->stored(IntegrationKey::class)->whereKey($live->integration_key_id)->sole();
        $opened = $this->stored(AccessRecord::class)->whereKey($live->opened_by_access_record_id)->sole();
        $now = CarbonImmutable::now()->toDateTimeImmutable();
        $sessions = $this->app->make(ToolSessions::class);
        [$ended, $toLimit] = DB::transaction(static fn (): array => [
            $sessions->writeEnded($tool, $person, $key, $opened, $now->modify('-3 hours'), $now->modify('-1 hour'), ToolSessionEndReason::Done, $now->modify('-2 hours')),
            $sessions->writeEnded($tool, $person, $key, $opened, $now->modify('-3 hours'), $now->modify('-2 hours'), null, null),
        ]);

        $this->runJob();

        foreach ([$ended, $toLimit] as $past) {
            $this->assertSame([], $this->announcedOf(HookName::SessionStarted, $past->public_id));
            $this->assertSame([], $this->announcedOf(HookName::SessionEnded, $past->public_id));
        }
    }

    public function test_a_subscription_that_carries_no_personal_data_is_sent_the_ids_alone(): void
    {
        [$plain, $personal] = DB::transaction(function (): array {
            $subscriptions = $this->app->make(WebhookSubscriptions::class);

            return [
                $subscriptions->add('https://hooks.example.test/plain', [HookName::SessionStarted], false)->subscription->id,
                $subscriptions->add('https://hooks.example.test/personal', [HookName::SessionStarted], true)->subscription->id,
            ];
        });
        $reader = $this->readerAt($this->tool());
        $id = (string) $this->scan($this->states->inGoodStanding(), $reader)->json('sessionId');
        $hookId = (string) DB::table('hook_outbox')->where('name', HookName::SessionStarted->value)->where('ids->toolSessionId', $id)->value('public_id');

        $this->app->make(HookFanOut::class)->fanOut($hookId);

        $bodies = [];
        foreach ([$plain, $personal] as $subscription) {
            $body = json_decode((string) DB::table('hook_deliveries')->where('webhook_subscription_id', $subscription)->value('body'), true);
            $this->assertIsArray($body);
            $bodies[] = $body;
        }
        $this->assertSame($id, $bodies[0]['ids']['toolSessionId'] ?? null);
        $this->assertNull($bodies[0]['facts'], 'Ids and no facts.');
        $this->assertSame($bodies[0]['ids'], $bodies[1]['ids']);
        $this->assertEqualsCanonicalizing(['mode', 'startedAt', 'endsAt'], array_keys(is_array($bodies[1]['facts']) ? $bodies[1]['facts'] : []));
    }

    public function test_the_jobs_statements_grow_by_the_chunk_and_not_by_the_session_but_for_each_hooks_own(): void
    {
        $reader = $this->readerAt($this->tool(['sessionSeconds' => 60]));
        $counts = [];
        // A chunk of three: two sessions are one chunk, seven are three.
        foreach ([2, 7] as $sessions) {
            for ($i = 0; $i < $sessions; $i++) {
                $this->scan($this->states->inGoodStanding(), $reader)->assertJsonPath('allowed', true);
                $this->travel(61)->seconds();
            }
            $this->travel(ToolSessionAnnouncements::GRACE)->seconds();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $announced = $this->app->make(ToolSessionAnnouncements::class, ['chunk' => 3])->announceUnended();
            DB::disableQueryLog();
            $statements = count(array_filter(DB::getQueryLog(), static fn (array $query): bool => ! str_contains((string) $query['query'], 'hook_outbox') && ! str_starts_with((string) $query['query'], 'insert into "jobs"')));
            $this->assertSame($sessions, $announced);
            $counts[] = $statements;
        }

        $this->assertGreaterThan(0, $counts[0]);
        $this->assertLessThanOrEqual(5, $counts[0], 'One claim and four reads for a chunk.');
        $this->assertSame(3 * $counts[0], $counts[1], 'Three chunks take three times the statements of one, whatever the sessions in each.');
    }

    /**
     * Run the job once, as the schedule runs it.
     */
    private function runJob(): void
    {
        $this->app->call([new AnnounceEndedToolSessions, 'handle']);
    }

    /**
     * An announcement as the outbox keeps it: its ids and its facts each in the order of their names.
     *
     * @param  array{ids: array<string, mixed>, facts: array<string, mixed>}  $announced  The announcement.
     * @return array{ids: array<string, mixed>, facts: array<string, mixed>}
     */
    private static function sorted(array $announced): array
    {
        ksort($announced['ids']);
        ksort($announced['facts']);

        return $announced;
    }

    /**
     * Each announcement of a hook about one session, in order, with its ids and its facts, each sorted by name.
     *
     * @param  HookName  $hook  The hook.
     * @param  string  $sessionId  The session's public id.
     * @return list<array{ids: array<string, mixed>, facts: array<string, mixed>}>
     */
    private function announcedOf(HookName $hook, string $sessionId): array
    {
        $announced = [];
        foreach (DB::table('hook_outbox')->where('name', $hook->value)->where('ids->toolSessionId', $sessionId)->orderBy('id')->get(['ids', 'facts']) as $row) {
            $ids = json_decode((string) $row->ids, true);
            $facts = json_decode((string) $row->facts, true);
            $announced[] = self::sorted(['ids' => is_array($ids) ? $ids : [], 'facts' => is_array($facts) ? $facts : []]);
        }

        return $announced;
    }

    /**
     * The key a piece of hardware holds now.
     *
     * @param  string  $hardwareId  The piece's public id.
     */
    private function keyOf(string $hardwareId): IntegrationKey
    {
        $piece = $this->stored(Hardware::class)->where('public_id', $hardwareId)->sole();

        return $this->stored(IntegrationKey::class)->where('hardware_id', $piece->id)->whereNull('revoked_at')->sole();
    }
}
