<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\IncomingWebhooks\IncomingWebhookWorker;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\IntegrationSettings;
use App\Support\PublicId;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Integrations\ScriptedPlugin;

/**
 * The webhook queue's job when things go wrong (docs/design.md OPS-13, PAY-54, SEC-26, INT-2, INT-11):
 * a call nobody proved never holds its record for good; a plugin placed after the worker started is
 * found; calls wait while their plugin cannot be handed out and go on once an admin accepts it; one job
 * works a bounded share of a record within a time limit; a job that fails for good leaves its call
 * settled; a plugin that throws while processing fails its call and is recorded; and a call refused at
 * the door is proven by asking back when it is replayed.
 */
final class IncomingWebhookWorkerFailuresTest extends IncomingWebhooksTestCase
{
    public function test_an_unproven_call_whose_sender_cannot_be_asked_waits_is_asked_again_later_and_is_refused_after_its_tries(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $this->script->misbehave($plugin->name(), 'askBack', 'throw');
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'r1', 'id' => 'unreached', 'unsigned' => true]))->assertStatus(204);
        $this->signed($plugin, ['record' => 'r1', 'id' => 'genuine'])->assertStatus(204);
        DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->delete();
        $this->pushJob($plugin->id->value, 'r1');
        // Taken before the work, so a second that turns over while it runs is not counted against it.
        $before = now()->getTimestamp();

        $this->workCalls($plugin->id);
        $first = $this->rows($plugin)[0];
        $later = DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->value('available_at');
        $this->assertSame(['waiting', 1], [$first->state, (int) $first->attempts], 'A call whose sender could not be asked goes on waiting.');
        $this->assertGreaterThanOrEqual($before + IncomingWebhookWorker::ASK_BACK_DELAYS_SECONDS[0], (int) $later, 'It is asked again later.');
        for ($try = 2; $try <= IncomingWebhookWorker::ASK_BACK_TRIES; $try++) {
            $this->workCalls($plugin->id);
        }

        $rows = $this->rows($plugin);
        $this->assertSame('refused', $rows[0]->state);
        $this->assertStringContainsString('could not be asked in '.IncomingWebhookWorker::ASK_BACK_TRIES.' tries', (string) $rows[0]->last_error);
        $this->assertSame('processed', $rows[1]->state, 'The call after it is not held.');
        $this->assertSame(['genuine'], $this->script->processed[$plugin->name()]);
        $this->assertNotContains('failed', array_map(static fn (\stdClass $row): string => $row->state, $rows));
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

    public function test_a_job_for_a_plugin_no_worker_can_find_is_tried_again_later(): void
    {
        $this->assertSame(IncomingWebhookWorker::MISSING_RETRY_SECONDS, $this->app->make(IncomingWebhookWorker::class)->work($this->ids->next()->value, 'r', 0.0));
    }

    public function test_calls_wait_while_their_plugins_folder_is_not_the_one_accepted_and_go_on_once_an_admin_accepts_it(): void
    {
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r3', 'id' => 'waited'])->assertStatus(204);
        $manifest = $this->folders->root.'/'.$plugin->name().'/manifest.json';
        file_put_contents($manifest, str_replace('"1.0.0"', '"1.1.0"', (string) file_get_contents($manifest)));
        $this->placePlugin();

        $this->workCalls($plugin->id);
        $this->assertSame(['waiting', 0], [$this->rows($plugin)[0]->state, (int) $this->rows($plugin)[0]->attempts], 'A call waits, and does not fail, while its plugin is not handed out.');
        $this->assertSame([], DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->pluck('id')->all());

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

    public function test_a_job_that_fails_for_good_leaves_a_proven_call_failed_and_an_unproven_one_refused(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $this->signed($plugin, ['record' => 'proven', 'id' => 'p'])->assertStatus(204);
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'unproven', 'id' => 'u', 'unsigned' => true]))->assertStatus(204);

        foreach (['proven', 'unproven'] as $record) {
            $payload = (string) json_encode(['job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'displayName' => WorkIncomingWebhooks::class, 'data' => ['commandName' => WorkIncomingWebhooks::class, 'command' => serialize(new WorkIncomingWebhooks($plugin->id->value, $record))]]);
            event(new JobFailed('sync', new SyncJob($this->app, $payload, 'sync', 'default'), new \RuntimeException('killed')));
        }

        $rows = $this->rows($plugin);
        $this->assertSame(['failed', 'Its job ended before it was done: it failed with RuntimeException.'], [$rows[0]->state, $rows[0]->last_error]);
        $this->assertSame('refused', $rows[1]->state);
    }

    public function test_a_plugin_that_throws_while_processing_fails_its_call_which_holds_its_record_and_the_fault_is_recorded(): void
    {
        $plugin = $this->receiver();
        $this->script->misbehave($plugin->name(), 'process', 'throw');
        $this->signed($plugin, ['record' => 'r4', 'id' => 'throws'])->assertStatus(204);
        $this->signed($plugin, ['record' => 'r4', 'id' => 'held'])->assertStatus(204);

        $this->workCalls($plugin->id);

        $this->assertSame(['failed', 'waiting'], array_map(static fn (\stdClass $row): string => $row->state, $this->rows($plugin)));
        $this->assertSame(['threw'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('kind')->all());
        $this->assertSame([], DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->pluck('key')->all());
    }

    public function test_a_call_refused_at_the_door_is_proven_by_asking_back_when_it_is_replayed(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'asksBack']]);
        $body = (string) json_encode(['record' => 'r5', 'id' => 'replayed']);
        $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => 'made-with-a-secret-since-replaced'])->assertStatus(401);
        $row = $this->rows($plugin)[0];
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookReplay]);
        $this->permissions->reach($adminId, $this->publicId((string) $row->public_id));

        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$row->public_id.'/replays', headers: $as)->assertStatus(202);
        $this->workCalls($plugin->id);

        $this->assertSame(['processed', true], [$this->rows($plugin)[0]->state, (bool) $this->rows($plugin)[0]->proven]);
        $this->assertSame(['replayed'], $this->script->processed[$plugin->name()]);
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
     * Push a job for a record, as the door does.
     *
     * @param  string  $pluginId  The plugin's public id.
     * @param  string  $recordKey  The record.
     */
    private function pushJob(string $pluginId, string $recordKey): void
    {
        dispatch(new WorkIncomingWebhooks($pluginId, $recordKey));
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
