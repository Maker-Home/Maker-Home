<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SentMessage;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\GuardedMessageTransportPlugin;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;

/**
 * The plugin registry (docs/design.md INT-2, INT-4, INT-11, INT-12, INT-15): it lists the plugin
 * folders, refuses one built for another version, hands the core a plugin only inside its guard and
 * only when it is not off, and records a plugin that throws, takes too long or answers nonsense as a
 * fault that outlasts the rollback of the call it happened in.
 */
final class PluginRegistryTest extends IntegrationsTestCase
{
    public function test_the_tiny_plugin_of_the_support_folder_is_listed_from_its_manifest_and_off_until_enabled(): void
    {
        $tiny = $this->plugin('TinyEcho');

        $this->assertSame(Capability::MessageTransportInterface, $tiny->manifest->capability);
        $this->assertSame(MessageTransportInterface::VERSION, $tiny->manifest->contractVersion);
        $this->assertTrue($tiny->can(MessageTransportAbility::CarriesEmail));
        $this->assertFalse($tiny->can(MessageTransportAbility::CarriesText));
        $this->assertNull($tiny->unfit);
        $this->assertFalse($tiny->receivesCalls());
        $this->assertSame($tiny->id->value, $this->plugin('TinyEcho')->id->value, 'Its id is the same each time it is read.');
    }

    public function test_a_plugin_built_for_another_version_of_its_contract_is_listed_and_refused(): void
    {
        $name = $this->placePlugin(['contractVersion' => '0']);
        $plugin = $this->plugin($name);
        $registry = $this->app->make(PluginRegistry::class);

        $this->assertSame('It was built for another version of this server: it is of version 0 of its type, and this server takes version '.MessageTransportInterface::VERSION.'. Install the version of the plugin built for this server.', $plugin->unfit);
        $this->assertNotContains($name, array_map(static fn (InstalledPlugin $one): string => $one->name(), $registry->ofCapability(Capability::MessageTransportInterface)));
        $refused = $registry->messageTransport($plugin);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::InterfaceVersionMismatch, $refused->code);
        $this->assertSame("The plugin {$name} was built for another version of this server, and cannot be used until it is updated.", $refused->message);
        $this->assertSame($plugin->unfit, $refused->devMessage);
    }

    public function test_the_reason_a_plugin_does_not_fit_is_in_plain_words_and_its_capability_key_is_in_the_log_alone(): void
    {
        $oldVersion = $this->placePlugin(['contractVersion' => '0']);
        $noContract = $this->placePlugin(['capability' => 'learningInterface', 'abilities' => []]);
        $notImplemented = $this->placePlugin(['capability' => 'challengeInterface', 'contractVersion' => ChallengeInterface::VERSION, 'abilities' => []]);
        $log = new MemoryLogger;

        $found = [];
        foreach ((new PluginFolders([$this->folders->root], $log))->found() as $folder) {
            $found[$folder->manifest->name] = $folder->unfit;
        }

        $this->assertSame('It was built for another version of this server: it is of version 0 of its type, and this server takes version '.MessageTransportInterface::VERSION.'. Install the version of the plugin built for this server.', $found[$oldVersion] ?? null);
        $this->assertSame('This version of the server cannot do the type of work this plugin is for. Update the server to a version that can, or remove the plugin.', $found[$noContract] ?? null);
        $this->assertSame('Its code does not do the work it says it is for. Ask its developer for a version that works with this server.', $found[$notImplemented] ?? null);
        foreach ($found as $reason) {
            $this->assertStringNotContainsString('Interface', (string) $reason, 'A reason an admin reads names no capability by its key.');
        }
        $logged = [];
        foreach ($log->entries() as $entry) {
            if ($entry['message'] === 'Plugin folder does not fit') {
                $logged[(string) $entry['context']['plugin']] = [$entry['level'], $entry['context']['capability'], $entry['context']['reason']];
            }
        }
        $this->assertSame(['debug', 'messageTransportInterface', $found[$oldVersion]], $logged[$oldVersion] ?? null);
        $this->assertSame(['debug', 'learningInterface', $found[$noContract]], $logged[$noContract] ?? null);
        $this->assertSame(['debug', 'challengeInterface', $found[$notImplemented]], $logged[$notImplemented] ?? null);
    }

    public function test_a_plugin_whose_webhook_contract_or_class_does_not_fit_is_refused_with_why(): void
    {
        $oldWebhook = $this->placePlugin(['webhook' => ['contractVersion' => '0']]);
        $noClass = $this->placePlugin(['class' => 'Plugins\\Nowhere\\Missing']);
        $noContract = $this->placePlugin(['capability' => 'learningInterface', 'abilities' => []]);

        $this->assertStringContainsString('it takes calls from its outside system the way version', (string) $this->plugin($oldWebhook)->unfit);
        $this->assertSame('Its code is not all there. Install the plugin again, or ask its developer for a version that works.', $this->plugin($noClass)->unfit);
        $this->assertSame('This version of the server cannot do the type of work this plugin is for. Update the server to a version that can, or remove the plugin.', $this->plugin($noContract)->unfit);
    }

    public function test_a_plugin_whose_class_cannot_be_loaded_does_not_fit_and_every_other_folder_is_still_read(): void
    {
        $class = 'Tests\\Support\\Integrations\\Unparsable'.bin2hex(random_bytes(6));
        $file = $this->folders->root.'/unparsable.php';
        file_put_contents($file, "<?php\n\nnamespace Tests\\Support\\Integrations;\n\nfinal class ".substr($class, strrpos($class, '\\') + 1)." {\n    public function (\n");
        $loader = static function (string $name) use ($class, $file): void {
            if ($name === $class) {
                require $file;
            }
        };
        spl_autoload_register($loader);
        try {
            $broken = $this->placePlugin(['class' => $class]);
            $good = $this->placePlugin();
            $log = new MemoryLogger;
            $found = [];
            foreach ((new PluginFolders([$this->folders->root], $log))->found() as $folder) {
                $found[$folder->manifest->name] = $folder->unfit;
            }
        } finally {
            spl_autoload_unregister($loader);
        }

        $this->assertSame(PluginFolders::CODE_NOT_LOADED, $found[$broken] ?? 'not listed');
        $this->assertArrayHasKey($good, $found);
        $this->assertNull($found[$good], 'The folder beside it is read and fits.');
        $warned = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['message'] === 'Plugin code could not be loaded'));
        $this->assertCount(1, $warned);
        $this->assertSame([$broken, \ParseError::class], [$warned[0]['context']['plugin'] ?? null, $warned[0]['context']['fault'] ?? null], 'What failed is in the log alone.');
    }

    public function test_a_folder_whose_manifest_cannot_be_read_is_not_listed(): void
    {
        $broken = $this->folders->place([], '{not json');
        $wrongName = $this->folders->place(['name' => 'SomeoneElse']);
        $unknownAbility = $this->folders->place(['abilities' => ['flies']]);
        $this->placePlugin();
        $names = array_map(static fn (InstalledPlugin $one): string => $one->name(), $this->app->make(PluginRegistry::class)->installed());

        $this->assertNotContains($broken, $names);
        $this->assertNotContains($wrongName, $names);
        $this->assertNotContains($unknownAbility, $names);
    }

    public function test_a_plugin_that_is_off_is_handed_to_nothing_and_one_in_use_is_handed_inside_its_guard(): void
    {
        $name = $this->placePlugin();
        $registry = $this->app->make(PluginRegistry::class);
        $this->enable($name, PluginState::Off);

        $off = $registry->messageTransport($this->plugin($name));
        $this->enable($name);
        $inUse = $registry->messageTransport($this->plugin($name));

        $this->assertInstanceOf(Refusal::class, $off);
        $this->assertSame(RefusalCode::Unavailable, $off->code);
        $this->assertInstanceOf(GuardedMessageTransportPlugin::class, $inUse, 'The core is handed the guard, never the plugin itself.');
        $this->assertInstanceOf(SentMessage::class, $inUse->send($this->message(MessageChannel::Email)));
        $refused = $inUse->send($this->message(MessageChannel::Text));
        $this->assertInstanceOf(Refusal::class, $refused, 'A channel the plugin does not declare is refused before it is asked.');
        $this->assertSame(RefusalCode::NoWorkingChannel, $refused->code);
    }

    public function test_a_plugin_that_throws_is_recorded_as_a_fault_kept_through_the_rollback_and_the_caller_is_refused(): void
    {
        $name = $this->placePlugin();
        $plugin = $this->enable($name);
        $this->script->misbehave($name, 'send', 'throw');
        $transport = $this->app->make(PluginRegistry::class)->messageTransport($plugin);
        $this->assertInstanceOf(MessageTransportInterface::class, $transport);

        $answer = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static function () use ($transport): SentMessage|Refusal {
            DB::beginTransaction();
            $answer = $transport->send(new OutgoingMessage('fault-key', MessageChannel::Email, MessageRecipient::person('someone@example.org'), null, 'Text'));
            DB::rollBack();

            return $answer;
        });

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Unavailable, $answer->code);
        $fault = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->first();
        $this->assertNotNull($fault, 'The fault outlasts the rollback of the call it happened in.');
        $this->assertSame('threw', $fault->type);
        $this->assertSame('It threw RuntimeException.', $fault->summary, 'The summary holds the words alone.');
        $this->assertSame('messageTransportInterface.send', $fault->action, 'What it was asked to do is kept in a field of its own.');
        $this->assertSame(1, DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count(), 'It is kept once.');
    }

    public function test_a_plugin_that_takes_too_long_or_answers_nonsense_is_a_fault_of_that_type(): void
    {
        $slowName = $this->placePlugin();
        $slowPlugin = $this->enable($slowName);
        $name = $this->placePlugin();
        $plugin = $this->enable($name);
        $this->script->misbehave($slowName, 'selfTest', 'slow');
        $this->script->misbehave($name, 'selfTest', 'nonsense');
        $registry = $this->app->make(PluginRegistry::class);

        $slow = $registry->selfTest($slowPlugin);
        $nonsense = $registry->selfTest($plugin);

        $this->assertInstanceOf(Refusal::class, $slow, 'An answer that came too late is not used.');
        $this->assertInstanceOf(Refusal::class, $nonsense);
        $this->assertSame(['timedOut'], DB::table('plugin_faults')->where('plugin_id', $slowPlugin->recordId)->pluck('type')->all());
        $this->assertSame(['nonsense'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
    }

    public function test_a_message_taken_by_a_send_that_ran_past_its_time_is_answered_as_sent_and_the_time_is_a_fault(): void
    {
        $name = $this->placePlugin();
        $plugin = $this->enable($name);
        $this->script->misbehave($name, 'send', 'slow');
        $transport = $this->app->make(PluginRegistry::class)->messageTransport($plugin);
        $this->assertInstanceOf(MessageTransportInterface::class, $transport);
        $message = $this->message(MessageChannel::Email);

        $sent = $transport->send($message);

        $this->assertInstanceOf(SentMessage::class, $sent, 'The outside system took it, so it is recorded sent and never sent again.');
        $this->assertSame('scripted-'.$message->idempotencyKey, $sent->outsideMessageId);
        $this->assertSame(['timedOut'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
    }

    public function test_a_plugin_is_handed_its_secret_settings_decrypted_and_its_own_store(): void
    {
        $first = $this->enable('TinyEcho', PluginState::InUse, ['apiKey' => 'tiny-key', 'greeting' => 'Hello']);
        $registry = $this->app->make(PluginRegistry::class);

        $outcome = $registry->selfTest($first);
        $transport = $registry->messageTransport($first);
        $this->assertInstanceOf(MessageTransportInterface::class, $transport);
        $sent = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): SentMessage|Refusal => DB::transaction(fn (): SentMessage|Refusal => $transport->send($this->message(MessageChannel::Email))));

        $this->assertNotInstanceOf(Refusal::class, $outcome);
        $this->assertTrue($outcome->passed);
        $this->assertInstanceOf(SentMessage::class, $sent);
        $this->assertStringStartsWith('{enc:', (string) DB::table('plugin_settings')->where('plugin_id', $first->recordId)->where('key', 'apiKey')->value('encrypted_value'));
        $this->assertNotNull(DB::table('plugin_store_entries')->where('plugin_id', $first->recordId)->where('key', 'count')->value('value'));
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
