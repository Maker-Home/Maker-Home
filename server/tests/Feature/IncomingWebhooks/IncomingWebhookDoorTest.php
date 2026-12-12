<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Jobs\IncomingWebhooks\PurgeIncomingWebhooks;
use App\Services\IncomingWebhooks\IncomingWebhookDoor;
use App\Services\IncomingWebhooks\IncomingWebhookLocks;
use App\Services\IncomingWebhooks\IncomingWebhookReplays;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\RateLimits\IpAddress;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\ScriptedPlugin;
use Tests\Support\StaticSettings;

/**
 * The door of the webhook queue against a caller who proves nothing (docs/design.md SEC-26, OPS-13, INT-9,
 * API-3): what it keeps of a refused call, how large a call it takes, what it tells the caller when the
 * plugin cannot tell, the arrival lock that numbers a record's calls in the order they commit, a call
 * never stored for a plugin switched off around it, the plugin's lock on storing calls that a call and a
 * change of the plugin's state each take, the headers a plugin keeps, and the daily purge of the calls that are done with.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class IncomingWebhookDoorTest extends IncomingWebhooksTestCase
{
    public function test_a_refused_call_keeps_nothing_of_its_body_but_its_size(): void
    {
        $plugin = $this->receiver();
        $small = (string) json_encode(['record' => 'r', 'id' => 'small']);
        $large = (string) json_encode(['record' => 'r', 'id' => 'large', 'padding' => str_repeat('x', self::LARGE_PADDING)]);

        $this->sendCall($plugin->id, $small, [ScriptedPlugin::SIGNATURE => 'forged'])->assertStatus(401);
        $this->sendCall($plugin->id, $large, [ScriptedPlugin::SIGNATURE => 'forged'])->assertStatus(401);

        $rows = $this->rows($plugin);
        $this->assertSame([[null, strlen($small)], [null, strlen($large)]], array_map(static fn (\stdClass $row): array => [$row->kept_body, (int) $row->body_bytes], $rows), 'A refused call keeps nothing of its body, however small.');
    }

    public function test_only_what_the_receiver_keeps_of_a_call_is_stored_and_encrypted(): void
    {
        $plugin = $this->receiver();
        $card = '424242-first-six-of-'.$this->ids->next()->value;

        $this->signed($plugin, ['record' => 'r', 'id' => 'kept', 'notKept' => $card])->assertStatus(204);

        $row = $this->rows($plugin)[0];
        $this->assertSame((string) json_encode(['record' => 'r', 'id' => 'kept']), $this->keptBody($row), 'What the receiver keeps of the call is stored in place of its body.');
        $this->assertStringStartsWith('{enc:', (string) $row->kept_body, 'What is kept is encrypted under the master key.');
        $this->assertStringNotContainsString($card, (string) json_encode($row), 'Nothing the receiver left out of what is kept reaches the row.');
        $this->assertSame(strlen((string) json_encode(['record' => 'r', 'id' => 'kept', 'notKept' => $card])), (int) $row->body_bytes, 'The size is the call\'s as it arrived.');
    }

    public function test_a_call_whose_receiver_cannot_say_what_is_kept_now_is_not_stored_and_its_sender_sends_it_again(): void
    {
        $refuses = $this->receiver();
        $throws = $this->receiver();
        $this->script->misbehave($refuses->name(), 'keep', 'refuse');
        $this->script->misbehave($throws->name(), 'keep', 'throw');

        $answers = [$this->signed($refuses, ['record' => 'r', 'id' => 'a']), $this->signed($throws, ['record' => 'r', 'id' => 'b'])];

        foreach ($answers as $response) {
            $response->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        }
        $this->assertSame([[], []], [$this->rows($refuses), $this->rows($throws)]);
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%'.$refuses->id->value.'%')->count(), 'No job is pushed for a call not stored.');
        $this->assertSame(['threw'], DB::table('plugin_faults')->where('plugin_id', $throws->recordId)->pluck('type')->all(), 'A keep that throws on a proven call is its plugin\'s fault.');
    }

    public function test_a_call_nobody_proved_whose_keep_throws_is_stored_refused_with_no_body_counted_against_its_address_and_no_fault_of_its_plugin(): void
    {
        $plugin = $this->receiver(['abilities' => ['carriesEmail', 'verifiesWithSender']]);
        $this->script->misbehave($plugin->name(), 'keep', 'throw');
        $address = '2001:db8:5:'.bin2hex(random_bytes(2)).'::1';
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        $this->sendCall($plugin->id, (string) json_encode(['record' => 'r', 'id' => 'a-stranger-s', 'unsigned' => true]))->assertStatus(401)->assertJsonPath('error.code', 'noCredential');

        $rows = $this->rows($plugin);
        $this->assertSame([['refused', false, null]], array_map(static fn (\stdClass $row): array => [$row->state, (bool) $row->proven, $row->kept_body], $rows), 'It is stored refused, with nothing of its body.');
        $this->assertSame(1, (int) DB::table('security_events')->where('type', 'badCredential')->where('subject', IpAddress::parse($address)?->countedAs())->sum('count'), 'It is counted against the address it came from.');
        $this->assertSame([], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all(), 'A stranger\'s bytes are no fault of the plugin\'s: no error, no alert.');
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%'.$plugin->id->value.'%')->count());
    }

    public function test_a_call_past_the_door_size_is_refused_as_too_large_stored_and_counted_nowhere(): void
    {
        $plugin = $this->receiver();
        $body = (string) json_encode(['record' => 'r', 'id' => 'huge', 'padding' => str_repeat('x', IncomingWebhookSettings::DEFAULT_MAX_BYTES)]);

        $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, self::SECRET)])
            ->assertStatus(413)->assertJsonPath('error.code', 'requestTooLarge');

        $this->assertSame([], $this->rows($plugin));
        $this->assertSame([], $this->script->processed[$plugin->name()] ?? []);
    }

    public function test_when_the_plugin_cannot_tell_the_caller_learns_nothing_of_it(): void
    {
        $refuses = $this->receiver();
        $throws = $this->receiver();
        $this->script->misbehave($refuses->name(), 'prove', 'refuse');
        $this->script->misbehave($throws->name(), 'prove', 'throw');

        $answers = [$this->signed($refuses, ['record' => 'r', 'id' => 'a']), $this->signed($throws, ['record' => 'r', 'id' => 'b'])];

        foreach ($answers as $response) {
            $response->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->assertStringNotContainsString('Scripted', (string) $response->getContent());
        }
        $this->assertSame($answers[0]->json('error'), $answers[1]->json('error'), 'One fixed answer, whatever the plugin said.');
        $this->assertSame([], $this->rows($refuses));
    }

    #[Group('slow')]
    public function test_a_call_waits_for_another_call_about_its_record_being_stored_and_is_refused_when_it_cannot(): void
    {
        $plugin = $this->receiver();
        config(['database.connections.otherDoor' => config('database.connections.'.config('database.default'))]);
        $otherDoor = DB::connection('otherDoor');
        $otherDoor->beginTransaction();
        $this->assertTrue($this->app->make(NamedLock::class)->acquireForTransaction(IncomingWebhookLocks::arrival((int) $plugin->recordId, $this->recordKey('contended')), 0, $otherDoor));

        $blocked = $this->signed($plugin, ['record' => 'contended', 'id' => 'second']);
        $other = $this->signed($plugin, ['record' => 'free', 'id' => 'other']);
        $otherDoor->rollBack();
        $after = $this->signed($plugin, ['record' => 'contended', 'id' => 'third']);

        $blocked->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $other->assertStatus(204);
        $after->assertStatus(204);
        $this->assertSame([$this->recordKey('free'), $this->recordKey('contended')], array_map(static fn (\stdClass $row): ?string => $row->record_key, $this->rows($plugin)), 'A call that cannot take its record\'s arrival lock is not stored.');
    }

    public function test_a_call_whose_plugin_is_switched_off_as_it_arrives_is_not_stored_waiting(): void
    {
        $plugin = $this->receiver();
        // Another transport in use carries email, so email does not depend on this one (INT-13).
        $this->enable($this->placePlugin());
        $this->enable($plugin->name(), PluginState::Off);
        $body = (string) json_encode(['record' => 'late', 'id' => 'late']);
        $call = new IncomingWebhook($body, 'application/json', [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, self::SECRET)], CarbonImmutable::now());

        // The plugin as the door read it before the change committed: still in use.
        $response = DB::transaction(fn (): mixed => $this->app->make(IncomingWebhookDoor::class)->receive($plugin, $call, '2001:db8:2:9::1'));

        $this->assertInstanceOf(Refusal::class, $response);
        $this->assertSame(RefusalCode::NotFound, $response->code);
        $this->assertSame([], $this->rows($plugin), 'Nothing waits for a plugin that is off, where nothing would work it.');
    }

    #[Group('slow')]
    public function test_while_another_holds_the_plugins_lock_on_storing_calls_a_proven_call_and_a_change_of_its_state_are_answered_unavailable(): void
    {
        $plugin = $this->receiver();
        $this->enable($this->placePlugin());
        config(['database.connections.otherChange' => config('database.connections.'.config('database.default'))]);
        $otherChange = DB::connection('otherChange');
        $otherChange->beginTransaction();
        $this->assertTrue($this->app->make(NamedLock::class)->acquireForTransaction(PluginAdministration::storingCallsLock((int) $plugin->recordId), 0, $otherChange));

        $call = $this->signed($plugin, ['record' => 'held', 'id' => 'held']);
        $change = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledPlugin|Refusal => DB::transaction(fn (): InstalledPlugin|Refusal => $this->app->make(PluginAdministration::class)->changeState($this->plugin($plugin->name()), PluginState::Off)));
        $otherChange->rollBack();
        $after = $this->signed($plugin, ['record' => 'held', 'id' => 'after']);

        $call->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->assertInstanceOf(Refusal::class, $change);
        $this->assertSame(RefusalCode::Unavailable, $change->code);
        $this->assertSame(PluginState::InUse, $this->plugin($plugin->name())->state, 'The change of state waited for the lock and made nothing.');
        $after->assertStatus(204);
        $this->assertSame([$this->recordKey('held')], array_map(static fn (\stdClass $row): ?string => $row->record_key, $this->rows($plugin)), 'The call that met the lock is not stored; the one after it is.');
    }

    public function test_a_stored_call_is_handed_the_headers_its_manifest_keeps_and_its_own_id_as_its_key(): void
    {
        $plugin = $this->receiver(['webhook' => ['contractVersion' => WebhookReceiver::RECEIVER_VERSION, 'headers' => ['x-test-type'], 'resendDays' => 1]]);
        $body = (string) json_encode(['record' => 'r', 'id' => 'type']);

        $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, self::SECRET), 'X-Test-Type' => 'refund', 'X-Not-Kept' => 'no'])->assertStatus(204);
        $this->workCalls($plugin->id);

        $row = $this->rows($plugin)[0];
        $this->assertSame(['x-test-type' => 'refund'], ApiTestCase::withoutTags(json_decode((string) $row->headers, true)));
        $this->assertSame([['idempotencyKey' => $row->public_id, 'headers' => ['x-test-type' => 'refund']]], ApiTestCase::withoutTags($this->script->handed[$plugin->name()]));
    }

    public function test_the_daily_purge_removes_the_calls_that_are_done_with_past_the_days_kept_and_nothing_else(): void
    {
        $plugin = $this->receiver();
        $this->script->failProcessing($plugin->name(), 'fails');
        $this->signed($plugin, ['record' => 'done', 'id' => 'done'])->assertStatus(204);
        $this->signed($plugin, ['record' => 'held', 'id' => 'fails'])->assertStatus(204);
        $this->sendCall($plugin->id, '{"record":"x"}', [ScriptedPlugin::SIGNATURE => 'forged'])->assertStatus(401);
        $this->workCalls($plugin->id);
        $this->signed($plugin, ['record' => 'later', 'id' => 'waits'])->assertStatus(204);
        $this->assertSame(['processed', 'failed', 'refused', 'waiting'], array_map(static fn (\stdClass $row): string => $row->state, $this->rows($plugin)));

        $this->travel(IncomingWebhookSettings::DEFAULT_KEEP_DAYS - 1)->days();
        $this->app->call([new PurgeIncomingWebhooks, 'handle']);
        $kept = count($this->rows($plugin));
        $this->travel(2)->days();
        $this->app->call([new PurgeIncomingWebhooks, 'handle']);

        $this->assertSame(4, $kept);
        $this->assertSame(['failed', 'waiting'], array_map(static fn (\stdClass $row): string => $row->state, $this->rows($plugin)));
        $scheduled = array_filter($this->app->make(Schedule::class)->events(), static fn (object $event): bool => $event instanceof CallbackEvent && str_contains((string) $event->description, PurgeIncomingWebhooks::class));
        $this->assertCount(1, $scheduled);
        $this->assertSame('0 0 * * *', array_values($scheduled)[0]->expression);
    }

    public function test_past_the_days_kept_a_call_naming_its_sender_s_id_is_cleared_and_its_id_still_stops_a_replay(): void
    {
        $plugin = $this->receiver();
        $call = ['record' => 'replayed', 'id' => 'once', 'senderId' => 'evt-'.$this->ids->next()->value, 'payer' => 'payer-of-the-replayed-call'];
        $this->signed($plugin, $call)->assertStatus(204);
        $this->workCalls($plugin->id);

        $this->travel(IncomingWebhookSettings::DEFAULT_KEEP_DAYS + 1)->days();
        $this->app->call([new PurgeIncomingWebhooks, 'handle']);
        $cleared = $this->rows($plugin);
        $again = $this->signed($plugin, $call);
        $this->workCalls($plugin->id);

        $this->assertCount(1, $cleared, 'The row of a call that names its sender\'s id outlives the days a call is kept.');
        $this->assertSame([null, null, $call['senderId']], [$cleared[0]->kept_body, $cleared[0]->headers, $cleared[0]->sender_call_id]);
        $this->assertNotNull($cleared[0]->body_cleared_at, 'A cleared call says so.');
        $again->assertStatus(204);
        $this->assertCount(1, $this->rows($plugin), 'The same call posted after the purge is taken as arrived before and not stored again.');
        $this->assertSame(['once'], $this->script->processed[$plugin->name()], 'Nor is it worked again.');
        $row = $this->app->make(IncomingWebhookRows::class)->find((string) $cleared[0]->public_id);
        $this->assertNotNull($row);
        $replayed = $this->app->make(IncomingWebhookReplays::class)->replay($row);
        $this->assertInstanceOf(Refusal::class, $replayed, 'A cleared call cannot be replayed.');
        $this->assertSame(RefusalCode::CallNotKept, $replayed->code);

        $this->travel(IncomingWebhookSettings::DEFAULT_SENDER_ID_KEEP_DAYS)->days();
        $this->app->call([new PurgeIncomingWebhooks, 'handle']);
        $this->assertSame([], $this->rows($plugin), 'Past the days a sender\'s id is kept, its row goes too.');
    }

    public function test_the_purge_keeps_a_sender_s_id_past_a_setting_below_a_receiver_s_resend_days(): void
    {
        $plugin = $this->receiver(['webhook' => ['contractVersion' => WebhookReceiver::RECEIVER_VERSION, 'resendDays' => 200]]);
        $senderId = 'evt-'.$this->ids->next()->value;
        $this->signed($plugin, ['record' => 'resent-late', 'id' => 'late', 'senderId' => $senderId])->assertStatus(204);
        $this->workCalls($plugin->id);
        $settings = new StaticSettings([IncomingWebhookSettings::KEEP_DAYS => IncomingWebhookSettings::DEFAULT_KEEP_DAYS, IncomingWebhookSettings::SENDER_ID_KEEP_DAYS => 1]);

        $this->travel(IncomingWebhookSettings::DEFAULT_KEEP_DAYS + 100)->days();
        $this->app->call([new PurgeIncomingWebhooks, 'handle'], ['settings' => $settings]);

        $rows = $this->rows($plugin);
        $this->assertCount(1, $rows, 'The sender may send the call again for 200 days, so its row outlives a setting of one day.');
        $this->assertSame([$senderId, null], [$rows[0]->sender_call_id, $rows[0]->kept_body]);
    }

    public function test_the_days_a_sender_s_id_is_kept_are_held_above_the_longest_any_installed_receiver_says_its_sender_resends(): void
    {
        $this->receiver(['webhook' => ['contractVersion' => WebhookReceiver::RECEIVER_VERSION, 'resendDays' => 200]]);
        $registry = $this->app->make(PluginRegistry::class);

        $this->assertSame(201, PurgeIncomingWebhooks::senderIdKeepDays(30, $registry), 'A setting below a sender\'s resend window is held above it.');
        $this->assertSame(300, PurgeIncomingWebhooks::senderIdKeepDays(300, $registry), 'A setting above every window stands.');
    }
}
