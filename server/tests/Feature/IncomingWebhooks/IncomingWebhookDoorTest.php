<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Jobs\IncomingWebhooks\PurgeIncomingWebhooks;
use App\Services\IncomingWebhooks\IncomingWebhookDoor;
use App\Services\IncomingWebhooks\IncomingWebhookLocks;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\Integrations\ScriptedPlugin;
use Tests\Support\StaticSettings;

/**
 * The door of the webhook queue against a caller who proves nothing (docs/design.md SEC-26, OPS-13, INT-9,
 * API-3): what it keeps of a refused call, how large a call it takes, what it tells the caller when the
 * plugin cannot tell, the arrival lock that numbers a record's calls in the order they commit, a call
 * never stored for a plugin switched off around it, the headers a plugin keeps, and the daily purge of the calls that are done with.
 */
final class IncomingWebhookDoorTest extends IncomingWebhooksTestCase
{
    public function test_a_refused_call_keeps_its_body_only_when_it_is_small_and_always_its_size(): void
    {
        $plugin = $this->receiver();
        $small = (string) json_encode(['record' => 'r', 'id' => 'small']);
        $large = (string) json_encode(['record' => 'r', 'id' => 'large', 'padding' => str_repeat('x', IncomingWebhookSettings::DEFAULT_REFUSED_BODY_BYTES)]);

        $this->sendCall($plugin->id, $small, [ScriptedPlugin::SIGNATURE => 'forged'])->assertStatus(401);
        $this->sendCall($plugin->id, $large, [ScriptedPlugin::SIGNATURE => 'forged'])->assertStatus(401);

        $rows = $this->rows($plugin);
        $this->assertSame([$small, strlen($small)], [base64_decode((string) $rows[0]->body_base64, true), (int) $rows[0]->body_bytes]);
        $this->assertSame([null, strlen($large)], [$rows[1]->body_base64, (int) $rows[1]->body_bytes], 'A large body nobody proved is not kept.');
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

        foreach ($answers as $answer) {
            $answer->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->assertStringNotContainsString('Scripted', (string) $answer->getContent());
        }
        $this->assertSame($answers[0]->json('error'), $answers[1]->json('error'), 'One fixed answer, whatever the plugin said.');
        $this->assertSame([], $this->rows($refuses));
    }

    public function test_a_call_waits_for_another_call_about_its_record_being_stored_and_is_refused_when_it_cannot(): void
    {
        $plugin = $this->receiver();
        config(['database.connections.otherDoor' => config('database.connections.'.config('database.default'))]);
        $otherDoor = DB::connection('otherDoor');
        $otherDoor->beginTransaction();
        $this->assertTrue($this->app->make(NamedLock::class)->takeForTransaction(IncomingWebhookLocks::arrival((int) $plugin->recordId, 'contended'), 0, $otherDoor));

        $blocked = $this->signed($plugin, ['record' => 'contended', 'id' => 'second']);
        $other = $this->signed($plugin, ['record' => 'free', 'id' => 'other']);
        $otherDoor->rollBack();
        $after = $this->signed($plugin, ['record' => 'contended', 'id' => 'third']);

        $blocked->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $other->assertStatus(204);
        $after->assertStatus(204);
        $this->assertSame(['free', 'contended'], array_map(static fn (\stdClass $row): ?string => $row->record_key, $this->rows($plugin)), 'A call that cannot take its record\'s arrival lock is not stored.');
    }

    public function test_a_call_whose_plugin_is_switched_off_as_it_arrives_is_not_stored_waiting(): void
    {
        $plugin = $this->receiver();
        // Another transport in use carries email, so email does not depend on this one (INT-13).
        $this->enable($this->placePlugin());
        $this->enable($plugin->name(), PluginState::Off);
        $body = (string) json_encode(['record' => 'late', 'id' => 'late']);
        $call = new IncomingCall($body, 'application/json', [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, self::SECRET)], CarbonImmutable::now());

        // The plugin as the door read it before the change committed: still in use.
        $answer = DB::transaction(fn (): mixed => $this->app->make(IncomingWebhookDoor::class)->receive($plugin, $call, '2001:db8:2:9::1'));

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::NotFound, $answer->code);
        $this->assertSame([], $this->rows($plugin), 'Nothing waits for a plugin that is off, where nothing would work it.');
    }

    public function test_a_stored_call_is_handed_the_headers_its_manifest_keeps_and_its_own_id_as_its_key(): void
    {
        $plugin = $this->receiver(['webhook' => ['contractVersion' => WebhookReceiver::RECEIVER_VERSION, 'headers' => ['x-test-kind']]]);
        $body = (string) json_encode(['record' => 'r', 'id' => 'kind']);

        $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, self::SECRET), 'X-Test-Kind' => 'refund', 'X-Not-Kept' => 'no'])->assertStatus(204);
        $this->workCalls($plugin->id);

        $row = $this->rows($plugin)[0];
        $this->assertSame(['x-test-kind' => 'refund'], json_decode((string) $row->headers, true));
        $this->assertSame([['idempotencyKey' => $row->public_id, 'headers' => ['x-test-kind' => 'refund']]], $this->script->handed[$plugin->name()]);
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

    public function test_how_much_of_a_refused_call_is_kept_is_a_setting(): void
    {
        $plugin = $this->receiver();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->app->instance(SettingsReader::class, new StaticSettings([...$values, IncomingWebhookSettings::REFUSED_BODY_BYTES => 0]));

        $this->sendCall($plugin->id, '{"record":"r"}', [ScriptedPlugin::SIGNATURE => 'forged'])->assertStatus(401);

        $this->assertNull($this->rows($plugin)[0]->body_base64);
    }
}
