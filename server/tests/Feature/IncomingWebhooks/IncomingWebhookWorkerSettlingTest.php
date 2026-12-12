<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\NamedLock;
use App\Contracts\RandomSource;
use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Jobs\IncomingWebhooks\PurgeIncomingWebhooks;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\IncomingWebhooks\IncomingWebhookWorker;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;

/**
 * How the webhook queue's job settles what it could not finish (docs/design.md OPS-13, INT-9, PAY-54,
 * R354, R355, SEC-20, SEC-64, INT-15): a waiting call whose plugin no longer says that it asks back waits
 * with its body as one whose sender could not be asked; a try is never counted without the job that asks
 * again; a call refused long after it arrived is kept the days from when it was refused; a call whose
 * kept body no key reads is answered, failed alone and given up; a job that fails for good settles the
 * call it was working, and a settling that throws still lets the failed job be recorded; and a count the
 * door made of a call is taken back on a retry only while it can still stand.
 */
final class IncomingWebhookWorkerSettlingTest extends IncomingWebhooksTestCase
{
    public function test_a_waiting_unproven_call_whose_plugin_no_longer_says_it_asks_back_waits_with_its_body_and_is_counted_against_nobody(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);
        $body = (string) json_encode(['record' => 'r1', 'id' => 'genuine-notice', 'unsigned' => true]);
        $this->sendCall($plugin->id, $body)->assertStatus(204);
        $address = (string) DB::table('incoming_webhooks')->where('plugin_id', $plugin->recordId)->value('caller_address');
        $manifest = $this->folders->root.'/'.$plugin->name().'/manifest.json';
        $fields = (array) json_decode((string) file_get_contents($manifest), true);
        file_put_contents($manifest, (string) json_encode([...$fields, 'abilities' => ['carriesEmail']]));
        $this->placePlugin();
        $this->enable($plugin->name());

        $this->workCalls($plugin->id);

        $row = $this->rows($plugin)[0];
        $this->assertSame(['waiting', false, 1], [$row->state, (bool) $row->proven, (int) $row->ask_tries], 'A plugin that no longer says it asks back is neither of the two refusals: the call waits as one whose sender could not be asked.');
        $this->assertSame($body, $this->keptBody($row), 'It keeps what was kept of it.');
        $this->assertSame('Not yet proven: its plugin no longer says that it asks its sender back.', $row->last_error);
        $this->assertSame(0, (int) DB::table('security_events')->where('type', 'badCredential')->where('subject', $address)->sum('count'), 'Its sender is counted no refused credential for the plugin\'s doing.');
    }

    public function test_a_push_that_fails_after_a_try_could_not_reach_the_sender_counts_no_try_and_the_job_tried_again_pushes_one_for_the_due_moment(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);
        $this->script->misbehave($plugin->name(), 'askBack', 'throw');
        $this->travelTo(CarbonImmutable::now()->setMicrosecond(0));
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'pushed', 'id' => 'p', 'unsigned' => true]))->assertStatus(204);
        DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->delete();
        $failing = $this->createStub(Dispatcher::class);
        $failing->method('dispatch')->willThrowException(new \RuntimeException('The job queue could not take the job.'));

        try {
            $this->asJob(fn (): ?int => $this->app->make(IncomingWebhookWorker::class, ['jobs' => $failing])->work($plugin->id->value, $this->recordKey('pushed'), 0.0, 'the-first-run'));
            $this->fail('The push that fails fails the job.');
        } catch (\RuntimeException $thrown) {
            $this->assertSame('The job queue could not take the job.', $thrown->getMessage());
        }
        $this->assertSame([0, null], [(int) $this->rows($plugin)[0]->ask_tries, $this->rows($plugin)[0]->asked_at], 'The try is not counted without the job that asks again, so the call is still due.');
        $this->asJob(fn (): ?int => $this->app->make(IncomingWebhookWorker::class)->work($plugin->id->value, $this->recordKey('pushed'), 0.0, 'the-run-tried-again'));

        $row = $this->rows($plugin)[0];
        $this->assertSame(['waiting', 1], [$row->state, (int) $row->ask_tries], 'The job tried again asks, since the call is due.');
        $this->assertSame([CarbonImmutable::parse((string) $row->asked_at)->getTimestamp() + IncomingWebhookWorker::ASK_BACK_DELAYS_SECONDS[0]], $this->jobTimes($plugin), 'A job is pushed for the due moment, with the try that it follows.');
    }

    public function test_a_call_refused_long_after_it_arrived_is_kept_the_days_from_when_it_was_refused(): void
    {
        $keepDays = IncomingWebhookSettings::DEFAULT_KEEP_DAYS;
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);
        $this->script->misbehave($plugin->name(), 'askBack', 'throw');
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'r2', 'id' => 'forged-long-ago', 'unsigned' => true, 'genuine' => false]))->assertStatus(204);
        $this->workDueCalls($plugin);
        $this->travel($keepDays + 10)->days();
        $this->script->misbehave($plugin->name(), 'askBack', 'none');
        $this->workDueCalls($plugin);
        $this->assertSame('refused', $this->rows($plugin)[0]->state);

        $this->travel(1)->days();
        $this->app->call([new PurgeIncomingWebhooks, 'handle']);

        $this->assertCount(1, $this->rows($plugin), 'A call refused today is listed the days from today, though it arrived long before.');
        $this->assertNull($this->rows($plugin)[0]->kept_body, 'A refused call keeps nothing of its body.');
    }

    public function test_a_call_whose_kept_body_no_key_reads_is_read_and_listed_failed_alone_by_its_job_and_given_up_with_its_body_cleared(): void
    {
        $plugin = $this->receiver();
        $current = MasterKey::fromText((string) config('app.keyring.master_key'));
        $lost = new Keyring(MasterKey::fromText(($current->version + 50).':'.bin2hex(random_bytes(MasterKey::BYTES))), [], $this->app->make(RandomSource::class));
        $rows = $this->app->make(IncomingWebhookRows::class, ['keyring' => $lost]);
        $call = (string) json_encode(['record' => 'r3', 'id' => 'unreadable']);
        $stored = $rows->store((int) $plugin->recordId, $this->recordKey('r3'), new IncomingWebhook($call, 'application/json', [], CarbonImmutable::now()->toDateTimeImmutable()), $call, true, [], 'test');
        $this->signed($plugin, ['record' => 'r3', 'id' => 'held'])->assertStatus(204);
        [$adminId, $as] = $this->person([Permission::SystemIncomingWebhookView, Permission::SystemIncomingWebhookReplay]);
        $this->permissions->authorize($adminId, $stored->publicId);

        $this->callOperation('GET', '/api/v1/incomingWebhooks/'.$stored->publicId->value, headers: $as)->assertStatus(200)
            ->assertJsonPath('body', null)->assertJsonPath('keptUnreadable', true);
        $this->callOperation('GET', '/api/v1/incomingWebhooks?pluginId='.$plugin->id->value, headers: $as)->assertStatus(200)->assertJsonCount(2, 'items');
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$stored->publicId->value.'/replay', headers: $as)->assertStatus(409)->assertJsonPath('error.code', 'callNotKept');
        $this->workCalls($plugin->id);

        $this->assertSame(['failed', 'waiting'], array_column($this->rows($plugin), 'state'), 'The job fails that call alone, and it holds its record as a failed call does.');
        $this->assertSame([], $this->script->processed[$plugin->name()] ?? []);
        $this->callOperation('POST', '/api/v1/incomingWebhooks/'.$stored->publicId->value.'/refuse', headers: $as)->assertStatus(200)->assertJsonPath('state', 'refused');
        $this->assertNull($this->rows($plugin)[0]->kept_body, 'Giving it up clears what no key reads.');
        $this->workCalls($plugin->id);
        $this->assertSame(['held'], $this->script->processed[$plugin->name()], 'The calls it held go on.');
    }

    public function test_a_job_that_throws_while_it_works_a_call_settles_that_call_when_it_fails_for_good(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);
        $this->travelTo(CarbonImmutable::now()->setMicrosecond(0));
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'r4', 'id' => 'worked', 'unsigned' => true]))->assertStatus(204);
        DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->delete();
        $throwing = $this->createStub(FailureLimit::class);
        $throwing->method('decrementUnproven')->willThrowException(new \RuntimeException('The count could not be taken back.'));
        $this->swap(FailureLimit::class, $throwing);
        $job = new WorkIncomingWebhooks($plugin->id->value, $this->recordKey('r4'));

        try {
            $this->asJob(fn (): mixed => $this->app->call([$job, 'handle']));
            $this->fail('The job throws while it works the call.');
        } catch (\RuntimeException) {
        }
        $this->assertSame(['waiting', $job->run], [$this->rows($plugin)[0]->state, $this->rows($plugin)[0]->started_by], 'The walk marks the call it works with its job\'s run.');
        $this->failJob($job);

        $row = $this->rows($plugin)[0];
        $this->assertSame(['waiting', 1, 'Not yet proven: its job ended before its sender answered: it failed with RuntimeException.'], [$row->state, (int) $row->ask_tries, $row->last_error], 'The failed job settles the call it was working.');
        $this->assertSame([now()->getTimestamp() + IncomingWebhookWorker::ASK_BACK_DELAYS_SECONDS[0]], $this->jobTimes($plugin));
    }

    public function test_a_failed_job_whose_call_cannot_be_settled_is_logged_and_still_reaches_the_listeners_after_it(): void
    {
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $plugin = $this->receiver();
        $locks = $this->createStub(NamedLock::class);
        $locks->method('acquireForSession')->willThrowException(new \RuntimeException('The database went away.'));
        $this->swap(NamedLock::class, $locks);
        $after = 0;
        Event::listen(JobFailed::class, static function () use (&$after): void {
            $after++;
        });
        $job = new WorkIncomingWebhooks($plugin->id->value, $this->recordKey('r5'));

        $this->failJob($job);

        $this->assertSame(1, $after, 'The listeners after the one that settles still hear of the failed job.');
        $this->assertContains('The call a failed job left undone could not be settled', $log->messages('error'));
    }

    public function test_a_call_proven_on_a_retry_past_its_count_s_window_takes_back_no_other_call_s_count(): void
    {
        [$plugin, $retried] = $this->countedThenTriedAgain(['record' => 'first', 'id' => 'proven-on-retry', 'unsigned' => true]);
        $others = RateLimitSettings::defaultFailuresPerMinute(RateLimitClass::IncomingNotification) - 1;
        $this->sendUnsigned($plugin, $others);
        $this->script->misbehave($plugin->name(), 'askBack', 'none');

        $this->asJob(fn (): ?int => $this->app->make(IncomingWebhookWorker::class)->work($plugin->id->value, $this->recordKey('first'), 0.0, 'the-retry'));

        $this->assertSame('processed', $this->rows($plugin)[0]->state);
        $this->assertFalse((bool) DB::table('incoming_webhooks')->where('public_id', $retried)->value('counted'), 'Its mark is cleared all the same.');
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'last-below', 'id' => 'last-below', 'unsigned' => true]))->assertStatus(204);
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'past', 'id' => 'past', 'unsigned' => true]))->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_a_call_refused_on_a_retry_past_its_count_s_window_is_counted_and_takes_back_no_other_call_s_count(): void
    {
        [$plugin] = $this->countedThenTriedAgain(['record' => 'first', 'id' => 'refused-on-retry', 'unsigned' => true, 'genuine' => false]);
        $this->sendUnsigned($plugin, RateLimitSettings::defaultFailuresPerMinute(RateLimitClass::IncomingNotification) - 1);
        $this->script->misbehave($plugin->name(), 'askBack', 'none');

        $this->asJob(fn (): ?int => $this->app->make(IncomingWebhookWorker::class)->work($plugin->id->value, $this->recordKey('first'), 0.0, 'the-retry'));

        $this->assertSame('refused', $this->rows($plugin)[0]->state);
        $this->sendCall($plugin->id, (string) json_encode(['record' => 'past', 'id' => 'past', 'unsigned' => true]))->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    /**
     * A call to be asked back, counted against its address as it is stored, whose sender could not be
     * asked on its first try, with the clock moved on to when it is due again: past the window of the
     * door's count of it.
     *
     * @param  array<string, mixed>  $call  The call's fields.
     * @return array{0: InstalledPlugin, 1: string} The plugin, and the call's id.
     */
    private function countedThenTriedAgain(array $call): array
    {
        $this->travelTo(now()->startOfHour()->addMinutes(10));
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);
        $this->script->misbehave($plugin->name(), 'askBack', 'throw');
        $this->sendCall($plugin->id, (string) json_encode($call))->assertStatus(204);
        $this->workDueCalls($plugin);
        $this->assertSame(1, (int) $this->rows($plugin)[0]->ask_tries);
        $this->travel(IncomingWebhookWorker::ASK_BACK_DELAYS_SECONDS[0] + 1)->seconds();

        return [$plugin, (string) $this->rows($plugin)[0]->public_id];
    }

    /**
     * Send calls to be asked back with no signature, each about a record of its own, each counted against
     * the test's address as it is stored.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  int  $calls  How many.
     */
    private function sendUnsigned(InstalledPlugin $plugin, int $calls): void
    {
        for ($call = 1; $call <= $calls; $call++) {
            $this->sendCall($plugin->id, (string) json_encode(['record' => "other{$call}", 'id' => "other{$call}", 'unsigned' => true]))->assertStatus(204);
        }
    }

    /**
     * Run something as the webhook queue's job runs.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function asJob(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), $work);
    }

    /**
     * Say that a job failed for good, as the queue's worker says it.
     *
     * @param  WorkIncomingWebhooks  $job  The job.
     */
    private function failJob(WorkIncomingWebhooks $job): void
    {
        $payload = (string) json_encode(['job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'displayName' => WorkIncomingWebhooks::class, 'data' => ['commandName' => WorkIncomingWebhooks::class, 'command' => serialize($job)]]);
        event(new JobFailed('sync', new SyncJob($this->app, $payload, 'sync', 'default'), new \RuntimeException('killed')));
    }
}
