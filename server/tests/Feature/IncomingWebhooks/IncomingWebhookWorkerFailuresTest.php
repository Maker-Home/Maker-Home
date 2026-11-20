<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\IncomingWebhooks\IncomingWebhookLocks;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\IncomingWebhooks\IncomingWebhookWorker;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\ScriptedPlugin;
use Tests\Support\MemoryLogger;

/**
 * The webhook queue's job when things go wrong (docs/design.md OPS-13, PAY-54, PAY-55, SEC-26, INT-2,
 * INT-11): a call whose sender cannot be asked is asked again once each delay has passed and never
 * sooner, waits with its body for as long as it takes, and raises one error for its plugin; an admin
 * may give it up, and a replay starts its delays again; a plugin placed after the worker started is
 * found; calls wait while their plugin cannot be handed out and go on once an admin accepts it; one job
 * works a bounded share of a record within a time limit; a job that fails for good settles only the call
 * it began, and a busy record costs a job no try; a plugin that throws while processing fails its call
 * and is recorded; and a call refused at the door keeps nothing, so it is not replayed.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class IncomingWebhookWorkerFailuresTest extends IncomingWebhooksTestCase
{
    public function test_an_unproven_call_whose_sender_cannot_be_asked_is_asked_again_only_once_each_delay_has_passed_and_waits_with_its_body_for_as_long_as_it_takes(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $this->script->misbehave($plugin->name(), 'askBack', 'throw');
        $this->travelTo(CarbonImmutable::now()->setMicrosecond(0));
        $large = (string) json_encode(['record' => 'r1', 'id' => 'unreached', 'unsigned' => true, 'padding' => str_repeat('x', self::LARGE_PADDING)]);
        $this->sendCall($plugin->id, $large)->assertStatus(204);
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'r1', 'id' => 'second', 'unsigned' => true]))->assertStatus(204);
        $this->signed($plugin, ['record' => 'r1', 'id' => 'genuine'])->assertStatus(204);

        $this->assertSame(3, $this->workDueCalls($plugin), 'The door pushed a job for each call, and each is worked.');
        $this->assertSame([1, 1], [(int) $this->rows($plugin)[0]->ask_tries, (int) $this->rows($plugin)[0]->attempts], 'Only the first job asked: the jobs after it found the call not yet due and asked nothing.');
        $tries = 1;
        foreach ([...IncomingWebhookWorker::ASK_BACK_DELAYS_SECONDS, 3600, 3600] as $delay) {
            $askedAt = CarbonImmutable::parse((string) $this->rows($plugin)[0]->asked_at);
            $this->assertSame([$askedAt->getTimestamp() + $delay], $this->jobTimes($plugin), "The next try is pushed for {$delay} seconds after the last.");
            $this->travelTo($askedAt->addSeconds($delay - 1));
            $this->assertSame(0, $this->workDueCalls($plugin));
            $this->app->make(IncomingWebhookWorker::class)->work($plugin->id->value, $this->recordKey('r1'), 0.0, 'an-early-job');
            $this->assertSame($tries, (int) $this->rows($plugin)[0]->ask_tries, 'A job that comes before the delay has passed spends no try.');
            $this->travelTo($askedAt->addSeconds($delay));
            $this->assertSame(1, $this->workDueCalls($plugin));
            $tries++;
            $this->assertSame($tries, (int) $this->rows($plugin)[0]->ask_tries);
        }

        $rows = $this->rows($plugin);
        $this->assertSame(['waiting', 'waiting', 'waiting'], array_column($rows, 'state'), 'A call whose sender could not be asked is never refused for that, and the calls behind it wait.');
        $this->assertSame($large, $this->keptBody($rows[0]), 'It keeps its body whole, larger than a refused call keeps.');
        $this->assertSame([], $this->script->processed[$plugin->name()] ?? []);
        $this->assertCount(1, $this->waitingErrors($log), 'One error is logged when it first passes its tries, and no second while it waits.');
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookView]);
        $this->callOperation('GET', '/api/v1/incomingWebhooks?pluginId='.$plugin->id->value, headers: $as)->assertStatus(200)
            ->assertJsonPath('waitingForSender', 1)
            ->assertJsonPath('waitingForSenderSince', fn (string $since): bool => CarbonImmutable::parse($since)->equalTo(CarbonImmutable::parse((string) $rows[0]->received_at)));

        $this->script->misbehave($plugin->name(), 'askBack', 'none');
        $this->travelTo(CarbonImmutable::parse((string) $rows[0]->asked_at)->addSeconds(3600));
        $this->workDueCalls($plugin);

        $this->assertSame(['unreached', 'second', 'genuine'], $this->script->processed[$plugin->name()], 'Once its sender answers, it is proven and worked in its place, and the calls behind it after it.');
    }

    public function test_the_calls_of_one_plugin_waiting_for_their_sender_log_one_error_and_a_later_outage_another(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $this->script->misbehave($plugin->name(), 'askBack', 'throw');
        $this->travelTo(CarbonImmutable::now()->setMicrosecond(0));
        foreach (['a', 'b'] as $record) {
            $this->sendCall($plugin->id, (string) json_encode(['record' => $record, 'id' => $record, 'unsigned' => true]))->assertStatus(204);
        }

        $this->askUntilTried($plugin, IncomingWebhookWorker::ASK_BACK_TRIES);
        $this->assertSame([5, 5], array_map('intval', array_column($this->rows($plugin), 'ask_tries')));
        $this->assertCount(1, $this->waitingErrors($log), 'The plugin\'s calls past their tries raise one error between them.');

        $this->script->misbehave($plugin->name(), 'askBack', 'none');
        $this->askUntilTried($plugin, 6);
        $this->assertSame(['a', 'b'], $this->script->processed[$plugin->name()]);
        $this->script->misbehave($plugin->name(), 'askBack', 'throw');
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'c', 'id' => 'c', 'unsigned' => true]))->assertStatus(204);
        $this->askUntilTried($plugin, IncomingWebhookWorker::ASK_BACK_TRIES);

        $this->assertCount(2, $this->waitingErrors($log), 'Once no call waits so, the next outage raises its own error.');
    }

    public function test_a_call_waiting_for_its_sender_replayed_starts_its_delays_again_and_given_up_keeps_nothing_and_is_not_replayed(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $this->script->misbehave($plugin->name(), 'askBack', 'throw');
        $this->travelTo(CarbonImmutable::now()->setMicrosecond(0));
        $large = (string) json_encode(['record' => 'r6', 'id' => 'outage', 'unsigned' => true, 'padding' => str_repeat('x', self::LARGE_PADDING)]);
        $this->sendCall($plugin->id, $large)->assertStatus(204);
        $this->askUntilTried($plugin, IncomingWebhookWorker::ASK_BACK_TRIES);
        $row = $this->rows($plugin)[0];
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay, Permission::SystemIncomingWebhookView]);
        $this->permissions->reach($adminId, $this->publicId((string) $row->public_id));
        $this->callOperation('GET', '/api/v1/incomingWebhooks/'.$row->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('proven', false)->assertJsonPath('mayBeGivenUp', true)->assertJsonPath('body', $large);

        DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->delete();
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$row->public_id.'/replays', headers: $as)->assertStatus(202)->assertJsonPath('mayBeGivenUp', false);
        $this->workDueCalls($plugin);
        $replayed = $this->rows($plugin)[0];
        $this->assertSame(['waiting', 1, IncomingWebhookWorker::ASK_BACK_TRIES + 1], [$replayed->state, (int) $replayed->ask_tries, (int) $replayed->attempts], 'A replay asks as at its arrival: its first try is its first again, and its attempts stay the total.');
        $this->assertSame([CarbonImmutable::parse((string) $replayed->asked_at)->getTimestamp() + IncomingWebhookWorker::ASK_BACK_DELAYS_SECONDS[0]], $this->jobTimes($plugin), 'Its delays start again.');
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$row->public_id.'/refusals', headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'notFailed');
        $this->askUntilTried($plugin, IncomingWebhookWorker::ASK_BACK_TRIES);

        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$row->public_id.'/refusals', headers: $as)->assertStatus(200)
            ->assertJsonPath('state', 'refused')->assertJsonPath('mayBeGivenUp', false);
        $this->assertNull($this->rows($plugin)[0]->kept_body, 'Nobody vouched for what was kept of it, and a refused call keeps no body.');
        $this->callOperation('GET', '/api/v1/incomingWebhooks/'.$row->public_id, headers: $as)->assertStatus(200)->assertJsonPath('body', null);
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$row->public_id.'/replays', headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'callNotKept');
    }

    public function test_a_plugin_placed_after_the_worker_read_its_folders_is_found_and_its_calls_worked(): void
    {
        $stale = new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class));
        $stale->found();
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r2', 'id' => 'new'])->assertStatus(204);
        $this->app->instance(PluginFolders::class, $stale);
        $this->app->forgetInstance(PluginRegistry::class);

        $this->workCalls($plugin->id);

        $this->assertSame(['new'], $this->script->processed[$plugin->name()] ?? []);
    }

    public function test_a_job_for_a_plugin_no_worker_can_find_is_put_back_to_be_tried_again_later(): void
    {
        $job = (new WorkIncomingWebhooks($this->ids->next()->value, 'r'))->withFakeQueueInteractions();

        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => $this->app->call([$job, 'handle']));

        $job->assertReleased(IncomingWebhookWorker::MISSING_RETRY_SECONDS);
        $job->assertNotFailed();
    }

    public function test_calls_wait_while_their_plugin_does_not_fit_and_go_on_once_it_fits_and_an_admin_gives_it_its_state(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r3', 'id' => 'waited'])->assertStatus(204);
        $manifest = $this->folders->root.'/'.$plugin->name().'/manifest.json';
        $fitting = (string) file_get_contents($manifest);
        file_put_contents($manifest, (string) json_encode([...(array) json_decode($fitting, true), 'contractVersion' => '9']));
        $this->placePlugin();

        $this->workCalls($plugin->id);
        $this->assertSame(['waiting', 0], [$this->rows($plugin)[0]->state, (int) $this->rows($plugin)[0]->attempts], 'A call waits, and does not fail, while its plugin is not handed out.');
        $this->assertSame([], DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->pluck('id')->all());

        file_put_contents($manifest, $fitting);
        $this->placePlugin();
        $this->enable($plugin->name());
        $this->workCalls($plugin->id);

        $this->assertSame(['waited'], $this->script->processed[$plugin->name()]);
    }

    public function test_one_job_works_at_most_its_share_of_a_record_and_hands_the_rest_to_a_fresh_job(): void
    {
        $plugin = $this->receiver();
        for ($call = 1; $call <= IncomingWebhookWorker::MAX_CALLS_PER_JOB + 1; $call++) {
            $this->signed($plugin, ['record' => 'long', 'id' => "c{$call}"])->assertStatus(204);
        }
        DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->delete();
        $this->pushJob($plugin->id->value, 'long');

        $this->assertSame(1, $this->workCalls($plugin->id));
        $this->assertCount(IncomingWebhookWorker::MAX_CALLS_PER_JOB, $this->script->processed[$plugin->name()]);
        $this->assertSame(1, $this->workCalls($plugin->id), 'The rest of the record has a job of its own.');

        $this->assertCount(IncomingWebhookWorker::MAX_CALLS_PER_JOB + 1, $this->script->processed[$plugin->name()]);
    }

    public function test_the_jobs_time_limit_is_above_the_work_it_starts_and_below_the_queues_retry(): void
    {
        $attributes = (new \ReflectionClass(WorkIncomingWebhooks::class))->getAttributes(Timeout::class);
        $this->assertCount(1, $attributes);
        $timeout = $attributes[0]->newInstance()->timeout;
        $worstCase = WorkIncomingWebhooks::LOCK_WAIT_SECONDS + IncomingWebhookWorker::WALK_SECONDS + 2 * IntegrationSettings::DEFAULT_CALL_SECONDS;

        $this->assertGreaterThan($worstCase, $timeout);
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), $timeout);
    }

    public function test_a_job_that_fails_for_good_settles_only_a_call_it_began_a_proven_one_failed_and_an_unproven_one_waiting_to_be_asked_again(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $this->travelTo(CarbonImmutable::now()->setMicrosecond(0));
        $this->signed($plugin, ['record' => 'proven', 'id' => 'p'])->assertStatus(204);
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'unproven', 'id' => 'u', 'unsigned' => true]))->assertStatus(204);
        $this->signed($plugin, ['record' => 'untouched', 'id' => 't'])->assertStatus(204);
        $this->signed($plugin, ['record' => 'another', 'id' => 'a'])->assertStatus(204);
        DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->delete();
        $rows = $this->app->make(IncomingWebhookRows::class);
        $began = [];
        foreach (['proven', 'unproven', 'another'] as $record) {
            $began[$record] = new WorkIncomingWebhooks($plugin->id->value, $this->recordKey($record));
            $row = $rows->next((int) $plugin->recordId, $this->recordKey($record));
            $this->assertNotNull($row);
            // What the worker writes under the work lock as it begins a call, before it asks or processes.
            $rows->markStarted($row, $record === 'another' ? 'another-run' : $began[$record]->run);
        }

        foreach ([...$began, 'untouched' => new WorkIncomingWebhooks($plugin->id->value, $this->recordKey('untouched'))] as $job) {
            $payload = (string) json_encode(['job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'displayName' => WorkIncomingWebhooks::class, 'data' => ['commandName' => WorkIncomingWebhooks::class, 'command' => serialize($job)]]);
            event(new JobFailed('sync', new SyncJob($this->app, $payload, 'sync', 'default'), new \RuntimeException('killed')));
        }

        $rows = $this->rows($plugin);
        $this->assertSame(['failed', 'Its job ended before it was done: it failed with RuntimeException.'], [$rows[0]->state, $rows[0]->last_error], 'A proven call its job began is failed, to be replayed.');
        $this->assertSame(['waiting', 1], [$rows[1]->state, (int) $rows[1]->ask_tries], 'An unproven call its job began is never refused for that: the try is counted and it waits.');
        $this->assertSame([now()->getTimestamp() + IncomingWebhookWorker::ASK_BACK_DELAYS_SECONDS[0]], $this->jobTimes($plugin), 'Its record\'s job is pushed for when its delay has passed.');
        $this->assertSame(['waiting', 0], [$rows[2]->state, (int) $rows[2]->attempts], 'A job that failed before it began a call settles nothing.');
        $this->assertSame(['waiting', 0], [$rows[3]->state, (int) $rows[3]->attempts], 'A job that failed settles nothing another run of a job began.');
    }

    #[Group('slow')]
    public function test_a_job_that_finds_its_record_busy_pushes_a_fresh_job_and_spends_none_of_its_own_tries(): void
    {
        $plugin = $this->receiver();
        $this->freezeSecond();
        $this->signed($plugin, ['record' => 'busy', 'id' => 'waits'])->assertStatus(204);
        DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->delete();
        config(['database.connections.otherWorker' => config('database.connections.'.config('database.default'))]);
        $otherWorker = DB::connection('otherWorker');
        $otherWorker->beginTransaction();
        $this->assertTrue($this->app->make(NamedLock::class)->takeForTransaction(IncomingWebhookLocks::work((int) $plugin->recordId, $this->recordKey('busy')), 0, $otherWorker));
        $job = (new WorkIncomingWebhooks($plugin->id->value, $this->recordKey('busy')))->withFakeQueueInteractions();
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => $this->app->call([$job, 'handle']));
        $otherWorker->rollBack();

        $job->assertNotReleased();
        $job->assertNotFailed();
        $this->assertSame([now()->getTimestamp() + IncomingWebhookWorker::BUSY_RETRY_SECONDS], $this->jobTimes($plugin), 'A fresh job is pushed for a little later.');
        $this->assertSame('waiting', $this->rows($plugin)[0]->state);
    }

    public function test_a_plugin_that_throws_while_processing_fails_its_call_which_holds_its_record_and_the_fault_is_recorded(): void
    {
        $plugin = $this->receiver();
        $this->script->misbehave($plugin->name(), 'process', 'throw');
        $this->signed($plugin, ['record' => 'r4', 'id' => 'throws'])->assertStatus(204);
        $this->signed($plugin, ['record' => 'r4', 'id' => 'held'])->assertStatus(204);

        $this->workCalls($plugin->id);

        $this->assertSame(['failed', 'waiting'], array_map(static fn (\stdClass $row): string => $row->state, $this->rows($plugin)));
        $this->assertSame(['threw'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
        $this->assertSame([], DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->pluck('key')->all());
    }

    public function test_a_call_refused_at_the_door_keeps_nothing_and_is_not_replayed(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $body = (string) json_encode(['record' => 'r5', 'id' => 'replayed']);
        $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => 'made-with-a-secret-since-replaced'])->assertStatus(401);
        $row = $this->rows($plugin)[0];
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay]);
        $this->permissions->reach($adminId, $this->publicId((string) $row->public_id));

        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$row->public_id.'/replays', headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'callNotKept');
        $this->workCalls($plugin->id);

        $this->assertSame(['refused', false], [$this->rows($plugin)[0]->state, (bool) $this->rows($plugin)[0]->proven]);
        $this->assertSame([], $this->script->processed[$plugin->name()] ?? []);
    }

    public function test_a_closing_or_history_only_plugin_still_takes_its_calls(): void
    {
        foreach ([PluginState::Closing, PluginState::HistoryOnly] as $state) {
            $plugin = $this->receiver(state: $state);

            $this->signed($plugin, ['record' => 'past', 'id' => $state->value])->assertStatus(204);
            $this->workCalls($plugin->id);

            $this->assertSame([$state->value], $this->script->processed[$plugin->name()]);
        }
    }

    /**
     * Work the plugin's jobs, each time travelling to when the next is due, until every waiting
     * unproven call of the plugin has been tried at least so often or none waits.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  int  $tries  The tries.
     */
    private function askUntilTried(InstalledPlugin $plugin, int $tries): void
    {
        $this->workDueCalls($plugin);
        for ($round = 0; $round < 2 * $tries; $round++) {
            $waiting = array_filter($this->rows($plugin), static fn (\stdClass $row): bool => $row->state === 'waiting' && ! (bool) $row->proven);
            if ($waiting === [] || min(array_map(static fn (\stdClass $row): int => (int) $row->ask_tries, $waiting)) >= $tries || $this->jobTimes($plugin) === []) {
                return;
            }
            $this->travelTo(CarbonImmutable::createFromTimestamp($this->jobTimes($plugin)[0]));
            $this->workDueCalls($plugin);
        }
    }

    /**
     * The errors that say a plugin's calls wait for a sender that could not be asked, beside the faults
     * its guard records of each try.
     *
     * @param  MemoryLogger  $log  The log.
     * @return list<string>
     */
    private function waitingErrors(MemoryLogger $log): array
    {
        return array_values(array_filter($log->messages('error'), static fn (string $message): bool => $message === 'Incoming calls wait for a sender that could not be asked'));
    }

    /**
     * Push a job for a record, as the door does, by the digest of its key.
     *
     * @param  string  $pluginId  The plugin's public id.
     * @param  string  $recordKey  The record, as the plugin names it.
     */
    private function pushJob(string $pluginId, string $recordKey): void
    {
        dispatch(new WorkIncomingWebhooks($pluginId, $this->recordKey($recordKey)));
    }

    /**
     * A public id from its text.
     *
     * @param  string  $text  The id.
     */
    private function publicId(string $text): PublicId
    {
        $id = PublicId::fromText($text);
        $this->assertInstanceOf(PublicId::class, $id);

        return $id;
    }
}
