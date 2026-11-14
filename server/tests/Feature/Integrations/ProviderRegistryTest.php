<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\ProviderState;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\ScriptedProvider;

/**
 * The provider registry (docs/design.md INT-2, INT-4, INT-11, INT-12, INT-15): it lists the provider
 * folders, refuses one built for another version, hands the core a provider only inside its guard and
 * only when it is not off, and records a provider that throws, takes too long or answers nonsense as a
 * fault that outlasts the rollback of the call it happened in.
 */
final class ProviderRegistryTest extends IntegrationsTestCase
{
    public function test_the_tiny_provider_of_the_support_folder_is_listed_from_its_manifest_and_off_until_enabled(): void
    {
        $tiny = $this->provider('TinyEcho');

        $this->assertSame(Capability::MessageTransport, $tiny->manifest->capability);
        $this->assertSame(MessageTransport::VERSION, $tiny->manifest->contractVersion);
        $this->assertTrue($tiny->can(MessageTransportAbility::CarriesEmail));
        $this->assertFalse($tiny->can(MessageTransportAbility::CarriesText));
        $this->assertNull($tiny->unfit);
        $this->assertFalse($tiny->receivesCalls());
        $this->assertSame($tiny->id->value, $this->provider('TinyEcho')->id->value, 'Its id is the same each time it is read.');
    }

    public function test_a_provider_built_for_another_version_of_its_contract_is_listed_and_refused(): void
    {
        $name = $this->placeProvider(['contractVersion' => '0']);
        $provider = $this->provider($name);
        $registry = $this->app->make(ProviderRegistry::class);

        $this->assertStringContainsString('version 0 of the messageTransport contract', (string) $provider->unfit);
        $this->assertNotContains($name, array_map(static fn (InstalledProvider $one): string => $one->name(), $registry->ofCapability(Capability::MessageTransport)));
        $refused = $registry->messageTransport($provider);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::InterfaceVersionMismatch, $refused->code);
    }

    public function test_a_provider_whose_webhook_contract_or_class_does_not_fit_is_refused_with_why(): void
    {
        $oldWebhook = $this->placeProvider(['webhook' => ['contractVersion' => '0']]);
        $noClass = $this->placeProvider(['class' => 'Providers\\Nowhere\\Missing']);
        $noContract = $this->placeProvider(['capability' => 'paymentProvider', 'abilities' => []]);

        $this->assertStringContainsString('webhook receiver contract', (string) $this->provider($oldWebhook)->unfit);
        $this->assertSame('Its class cannot be found.', $this->provider($noClass)->unfit);
        $this->assertStringContainsString('has no contract', (string) $this->provider($noContract)->unfit);
    }

    public function test_a_folder_whose_manifest_cannot_be_read_is_not_listed(): void
    {
        $broken = $this->folders->place([], '{not json');
        $wrongName = $this->folders->place(['name' => 'SomeoneElse']);
        $unknownAbility = $this->folders->place(['abilities' => ['flies']]);
        $this->placeProvider();
        $names = array_map(static fn (InstalledProvider $one): string => $one->name(), $this->app->make(ProviderRegistry::class)->installed());

        $this->assertNotContains($broken, $names);
        $this->assertNotContains($wrongName, $names);
        $this->assertNotContains($unknownAbility, $names);
    }

    public function test_a_provider_that_is_off_is_handed_to_nothing_and_one_in_use_is_handed_inside_its_guard(): void
    {
        $name = $this->placeProvider();
        $registry = $this->app->make(ProviderRegistry::class);
        $this->enable($name, ProviderState::Off);

        $off = $registry->messageTransport($this->provider($name));
        $this->enable($name);
        $inUse = $registry->messageTransport($this->provider($name));

        $this->assertInstanceOf(Refusal::class, $off);
        $this->assertSame(RefusalCode::Unavailable, $off->code);
        $this->assertInstanceOf(MessageTransport::class, $inUse);
        $this->assertNotInstanceOf(ScriptedProvider::class, $inUse, 'The core is handed the guard, never the provider itself.');
        $this->assertInstanceOf(SentMessage::class, $inUse->send($this->message(MessageChannel::Email)));
        $refused = $inUse->send($this->message(MessageChannel::Text));
        $this->assertInstanceOf(Refusal::class, $refused, 'A channel the provider does not declare is refused before it is asked.');
        $this->assertSame(RefusalCode::NoWorkingChannel, $refused->code);
    }

    public function test_a_provider_that_throws_is_recorded_as_a_fault_kept_through_the_rollback_and_the_caller_is_refused(): void
    {
        $name = $this->placeProvider();
        $provider = $this->enable($name);
        $this->script->misbehave($name, 'send', 'throw');
        $transport = $this->app->make(ProviderRegistry::class)->messageTransport($provider);
        $this->assertInstanceOf(MessageTransport::class, $transport);

        $answer = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static function () use ($transport): SentMessage|Refusal {
            DB::beginTransaction();
            $answer = $transport->send(new OutgoingMessage('fault-key', MessageChannel::Email, MessageRecipient::person('someone@example.org'), null, 'Text'));
            DB::rollBack();

            return $answer;
        });

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Unavailable, $answer->code);
        $fault = DB::table('provider_faults')->where('provider_id', $provider->recordId)->first();
        $this->assertNotNull($fault, 'The fault outlasts the rollback of the call it happened in.');
        $this->assertSame('threw', $fault->kind);
        $this->assertSame('messageTransport.send: It threw RuntimeException.', $fault->summary);
        $this->assertSame(1, DB::table('provider_faults')->where('provider_id', $provider->recordId)->count(), 'It is kept once.');
    }

    public function test_a_provider_that_takes_too_long_or_answers_nonsense_is_a_fault_of_that_kind(): void
    {
        $slowName = $this->placeProvider();
        $slowProvider = $this->enable($slowName);
        $name = $this->placeProvider();
        $provider = $this->enable($name);
        $this->script->misbehave($slowName, 'selfTest', 'slow');
        $this->script->misbehave($name, 'selfTest', 'nonsense');
        $registry = $this->app->make(ProviderRegistry::class);

        $slow = $registry->selfTest($slowProvider);
        $nonsense = $registry->selfTest($provider);

        $this->assertInstanceOf(Refusal::class, $slow, 'An answer that came too late is not used.');
        $this->assertInstanceOf(Refusal::class, $nonsense);
        $this->assertSame(['timedOut'], DB::table('provider_faults')->where('provider_id', $slowProvider->recordId)->pluck('kind')->all());
        $this->assertSame(['nonsense'], DB::table('provider_faults')->where('provider_id', $provider->recordId)->pluck('kind')->all());
    }

    public function test_a_message_taken_by_a_send_that_ran_past_its_time_is_answered_as_sent_and_the_time_is_a_fault(): void
    {
        $name = $this->placeProvider();
        $provider = $this->enable($name);
        $this->script->misbehave($name, 'send', 'slow');
        $transport = $this->app->make(ProviderRegistry::class)->messageTransport($provider);
        $this->assertInstanceOf(MessageTransport::class, $transport);
        $message = $this->message(MessageChannel::Email);

        $sent = $transport->send($message);

        $this->assertInstanceOf(SentMessage::class, $sent, 'The outside system took it, so it is recorded sent and never sent again.');
        $this->assertSame('scripted-'.$message->idempotencyKey, $sent->providerMessageId);
        $this->assertSame(['timedOut'], DB::table('provider_faults')->where('provider_id', $provider->recordId)->pluck('kind')->all());
    }

    public function test_a_provider_is_handed_its_secret_settings_decrypted_and_its_own_store(): void
    {
        $first = $this->enable('TinyEcho', ProviderState::InUse, ['apiKey' => 'tiny-key', 'greeting' => 'Hello']);
        $registry = $this->app->make(ProviderRegistry::class);

        $outcome = $registry->selfTest($first);
        $transport = $registry->messageTransport($first);
        $this->assertInstanceOf(MessageTransport::class, $transport);
        $sent = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): SentMessage|Refusal => DB::transaction(fn (): SentMessage|Refusal => $transport->send($this->message(MessageChannel::Email))));

        $this->assertNotInstanceOf(Refusal::class, $outcome);
        $this->assertTrue($outcome->passed);
        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertStringStartsWith('{enc:', (string) DB::table('provider_settings')->where('provider_id', $first->recordId)->where('key', 'apiKey')->value('encrypted_value'));
        $this->assertNotNull(DB::table('provider_store_entries')->where('provider_id', $first->recordId)->where('key', 'count')->value('value'));
    }

    /**
     * A message for a test, with a key of its own.
     *
     * @param  MessageChannel  $channel  Its channel.
     */
    private function message(MessageChannel $channel): OutgoingMessage
    {
        return new OutgoingMessage('key-'.$this->ids->next()->value, $channel, MessageRecipient::person('someone@example.org'), 'Subject', 'Text');
    }
}
