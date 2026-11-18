<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\Capabilities\TextReplies;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\PluginWork;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginGuard;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\PluginStores;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\Greedy\GreedyTransport;

/**
 * What the registry hands out, and to whom (docs/design.md INT-11, INT-15, SEC-25, INT-6): a plugin
 * that faults is rolled back to the call before its fault is kept, a database error it caused included;
 * a plugin being wound down is handed only the work its state takes; a plugin that takes more than
 * its manifest names, or than any plugin may be given, is never made; a folder changed since an admin
 * accepted it is handed to nothing until an admin gives it its state again; and two first changes of one
 * plugin at once answer a refusal, not a failure.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class PluginHandOutTest extends IntegrationsTestCase
{
    public function test_a_plugin_whose_call_aborts_the_transaction_is_rolled_back_to_its_call_and_its_fault_is_kept(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $this->script->misbehave($plugin->name(), 'send', 'databaseError');
        $transport = $this->app->make(PluginRegistry::class)->messageTransport($plugin);
        $this->assertInstanceOf(MessageTransportInterface::class, $transport);

        [$answer, $after] = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): array => DB::transaction(fn (): array => [
            $transport->send($this->message()),
            DB::selectOne('SELECT 1 AS still'),
        ]));

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Unavailable, $answer->code);
        $this->assertSame(1, (int) ($after->still ?? 0), 'The caller\'s transaction is still usable.');
        $this->assertSame(['threw'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
    }

    public function test_nothing_a_plugin_wrote_before_it_faulted_is_kept(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $this->script->misbehave($plugin->name(), 'send', 'writeThenThrow');
        $transport = $this->app->make(PluginRegistry::class)->messageTransport($plugin);
        $this->assertInstanceOf(MessageTransportInterface::class, $transport);

        $answer = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): SentMessage|Refusal => DB::transaction(fn (): SentMessage|Refusal => $transport->send($this->message())));

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame([], DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->pluck('key')->all());
    }

    public function test_a_closing_plugin_takes_on_nothing_new_and_goes_on_with_what_it_has(): void
    {
        $plugin = $this->enable($this->placePlugin(), PluginState::Closing);
        $registry = $this->app->make(PluginRegistry::class);

        $new = $registry->messageTransport($plugin);
        $ongoing = $registry->messageTransport($plugin, PluginWork::Ongoing);

        $this->assertNotContains($plugin->name(), $this->names($registry->ofCapability(Capability::MessageTransportInterface)));
        $this->assertContains($plugin->name(), $this->names($registry->ofCapability(Capability::MessageTransportInterface, PluginWork::Ongoing)));
        $this->assertInstanceOf(Refusal::class, $new);
        $this->assertSame(RefusalCode::Unavailable, $new->code);
        $this->assertInstanceOf(MessageTransportInterface::class, $ongoing);
        $this->assertInstanceOf(SentMessage::class, $this->send($ongoing));
    }

    public function test_a_history_only_plugin_is_asked_about_the_past_and_nothing_that_acts(): void
    {
        $plugin = $this->enable($this->placePlugin(), PluginState::HistoryOnly);
        $registry = $this->app->make(PluginRegistry::class);

        $past = $registry->messageTransport($plugin, PluginWork::Past);

        $this->assertInstanceOf(Refusal::class, $registry->messageTransport($plugin, PluginWork::Ongoing));
        $this->assertNotContains($plugin->name(), $this->names($registry->ofCapability(Capability::MessageTransportInterface, PluginWork::Ongoing)));
        $this->assertContains($plugin->name(), $this->names($registry->ofCapability(Capability::MessageTransportInterface, PluginWork::Past)));
        $this->assertInstanceOf(MessageTransportInterface::class, $past);
        $sent = $this->send($past);
        $this->assertInstanceOf(Refusal::class, $sent);
        $this->assertStringContainsString('history only', $sent->message);
        $this->assertSame([], $this->script->processed[$plugin->name()] ?? []);
    }

    public function test_a_plugin_that_takes_more_than_its_manifest_names_or_any_plugin_may_be_given_is_never_made(): void
    {
        $unnamed = $this->plugin($this->placePlugin(['services' => []]));
        $forbidden = $this->plugin($this->placePlugin(['services' => [ClockInterface::class, PluginStores::class]]));
        $greedy = $this->plugin($this->placePlugin(['class' => GreedyTransport::class, 'webhook' => null, 'services' => []]));
        $fits = $this->plugin($this->placePlugin());

        $this->assertStringContainsString('a part of this server it does not say it needs (Tests\\Support\\Integrations\\ScriptedPlugin, '.ClockInterface::class.')', (string) $unnamed->unfit);
        $this->assertStringContainsString('a part of this server that a plugin may not have ('.PluginStores::class.')', (string) $forbidden->unfit);
        $this->assertStringContainsString('GreedyHelper, '.PluginStores::class, (string) $greedy->unfit, 'A class of its own is read through.');
        $this->assertNull($fits->unfit, 'A class of its own namespace, and a service its manifest names, are what it may take.');
        $this->callOperation('PUT', '/api/v1/plugins/'.$greedy->id->value.'/state', ['state' => 'inUse'], $this->admin($greedy))
            ->assertStatus(422)->assertJsonPath('error.code', 'interfaceVersionMismatch');
    }

    public function test_the_taker_of_text_replies_is_given_only_to_a_message_transport_that_carries_text(): void
    {
        $email = $this->plugin($this->placePlugin(['services' => [ClockInterface::class, TextReplies::class]]));
        $text = $this->plugin($this->placePlugin(['abilities' => ['carriesEmail', 'carriesText'], 'services' => [ClockInterface::class, TextReplies::class]]));

        $this->assertSame('Its manifest names the taker of text replies, which only a message transport that carries text is given.', $email->unfit);
        $this->assertNull($text->unfit);
    }

    public function test_a_folder_changed_since_an_admin_accepted_it_is_handed_to_nothing_until_an_admin_gives_it_its_state_again(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $manifest = $this->folders->root.'/'.$plugin->name().'/manifest.json';
        file_put_contents($manifest, str_replace('"1.0.0"', '"2.0.0"', (string) file_get_contents($manifest)));
        $this->placePlugin();
        $changed = $this->plugin($plugin->name());
        $registry = $this->app->make(PluginRegistry::class);

        $refused = $registry->messageTransport($changed);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::InterfaceVersionMismatch, $refused->code);
        $this->assertStringContainsString('version 1.0.0 before, 2.0.0 now', (string) $changed->unfit);
        $this->assertNotContains($plugin->name(), $this->names($registry->ofCapability(Capability::MessageTransportInterface)));

        $this->callOperation('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'inUse'], $this->admin($plugin))->assertStatus(200);

        $this->assertInstanceOf(MessageTransportInterface::class, $this->app->make(PluginRegistry::class)->messageTransport($this->plugin($plugin->name())));
        $entry = DB::table('audit_entries')->where('record_type', 'pluginRecord')->where('record_public_id', $plugin->id->value)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame('changePluginState', $entry->operation_id, 'Accepting the update is an audited change.');
        $this->assertSame(['2.0.0', hash_file('sha256', $manifest)], DB::table('plugins')->where('id', $plugin->recordId)->first(['manifest_version', 'manifest_hash']) === null ? [] : array_values((array) DB::table('plugins')->where('id', $plugin->recordId)->first(['manifest_version', 'manifest_hash'])));
    }

    #[Group('slow')]
    public function test_two_first_changes_of_one_plugin_at_once_answer_a_refusal(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        config(['database.connections.otherAdmin' => config('database.connections.'.config('database.default'))]);
        $otherAdmin = DB::connection('otherAdmin');
        $otherAdmin->beginTransaction();
        $this->assertTrue($this->app->make(NamedLock::class)->takeForTransaction('plugins.record:'.$plugin->name(), 0, $otherAdmin));

        $answer = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledPlugin|Refusal => DB::transaction(fn (): InstalledPlugin|Refusal => $this->app->make(PluginAdministration::class)->changeState($plugin, PluginState::InUse)));
        $otherAdmin->rollBack();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Unavailable, $answer->code);
        $this->assertNull($this->plugin($plugin->name())->recordId);
    }

    /**
     * The guard the registry uses, so a test reads that it is the one bound.
     */
    public function test_the_guard_is_one_service(): void
    {
        $this->assertSame($this->app->make(PluginGuard::class)::class, PluginGuard::class);
    }

    /**
     * Send a message through a transport, as a part's job would.
     *
     * @param  MessageTransportInterface  $transport  The transport.
     */
    private function send(MessageTransportInterface $transport): SentMessage|Refusal
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): SentMessage|Refusal => DB::transaction(fn (): SentMessage|Refusal => $transport->send($this->message())));
    }

    /**
     * A message for a test, with a key of its own.
     */
    private function message(): OutgoingMessage
    {
        return new OutgoingMessage('key-'.$this->ids->next()->value, MessageChannel::Email, MessageRecipient::person('someone@example.org'), 'Subject', 'Text');
    }

    /**
     * The names of some plugins.
     *
     * @param  list<InstalledPlugin>  $plugins  The plugins.
     * @return list<string>
     */
    private function names(array $plugins): array
    {
        return array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $plugins);
    }

    /**
     * An admin who may manage a plugin, as the header that names them.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return array<string, string>
     */
    private function admin(InstalledPlugin $plugin): array
    {
        [$adminId, $as] = $this->person([Permission::SystemPluginManage]);
        $this->permissions->reach($adminId, $plugin->id);

        return $as;
    }
}
