<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageReplies;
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
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginGuard;
use App\Services\Integrations\PluginRecords;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\PluginStores;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\Greedy\GreedyTransport;
use Tests\Support\Integrations\ScriptedPlugin;

/**
 * What the registry hands out, and to whom (docs/design.md INT-11, INT-15, SEC-25, INT-6): a plugin
 * that faults is rolled back to the call before its fault is kept, a database error it caused included;
 * a plugin that is off is handed to nothing and has no address for incoming calls; a plugin that takes more than
 * its manifest names, or than any plugin may be given, is never made; a plugin whose manifest an update
 * changed is handed out as before, with no act of an admin, and the change is in the audit trail once, by
 * the system; and two first changes of one plugin at once answer a refusal, not a failure.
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

        [$result, $after] = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): array => DB::transaction(fn (): array => [
            $transport->send($this->message()),
            DB::selectOne('SELECT 1 AS still'),
        ]));

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::Unavailable, $result->code);
        $this->assertSame(1, (int) ($after->still ?? 0), 'The caller\'s transaction is still usable.');
        $this->assertSame(['threw'], DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->pluck('type')->all());
    }

    public function test_nothing_a_plugin_wrote_before_it_faulted_is_kept(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $this->script->misbehave($plugin->name(), 'send', 'writeThenThrow');
        $transport = $this->app->make(PluginRegistry::class)->messageTransport($plugin);
        $this->assertInstanceOf(MessageTransportInterface::class, $transport);

        $result = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): SentMessage|Refusal => DB::transaction(fn (): SentMessage|Refusal => $transport->send($this->message())));

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame([], DB::table('plugin_store_entries')->where('plugin_id', $plugin->recordId)->pluck('key')->all());
    }

    public function test_a_plugin_that_is_off_is_handed_to_nothing_and_its_incoming_calls_have_no_address(): void
    {
        $this->enable($this->placePlugin());
        $plugin = $this->enable($this->placePlugin(), settings: ['signingSecret' => 'off-secret']);
        $plugin = $this->enable($plugin->name(), PluginState::Off);
        $registry = $this->app->make(PluginRegistry::class);
        $body = (string) json_encode(['record' => 'r1', 'id' => 'off']);

        $transport = $registry->messageTransport($plugin);
        $receiver = $registry->webhookReceiver($plugin);
        $call = $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, 'off-secret')]);

        $this->assertNotContains($plugin->name(), $this->names($registry->ofCapability(Capability::MessageTransportInterface)));
        $this->assertInstanceOf(Refusal::class, $transport);
        $this->assertSame(RefusalCode::Unavailable, $transport->code);
        $this->assertSame("The {$plugin->name()} plugin is off.", $transport->message);
        $this->assertInstanceOf(Refusal::class, $receiver);
        $this->assertFalse($plugin->hasUrl());
        $call->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame([], $this->script->processed[$plugin->name()] ?? [], 'The plugin was never asked.');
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
        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$greedy->id->value.'/enable', null, $this->admin($greedy))
            ->assertStatus(422)->assertJsonPath('error.code', 'interfaceVersionMismatch');
    }

    public function test_the_taker_of_text_replies_is_given_only_to_a_message_transport_that_carries_text(): void
    {
        $email = $this->plugin($this->placePlugin(['services' => [ClockInterface::class, TextReplies::class]]));
        $text = $this->plugin($this->placePlugin(['abilities' => ['carriesEmail', 'carriesText'], 'services' => [ClockInterface::class, TextReplies::class]]));

        $this->assertSame('Its manifest names the taker of text replies, which only a message transport that carries text is given.', $email->unfit);
        $this->assertNull($text->unfit);
    }

    public function test_the_taker_of_replies_to_messages_is_given_only_to_a_message_transport_that_receives_replies(): void
    {
        $email = $this->plugin($this->placePlugin(['services' => [ClockInterface::class, MessageReplies::class]]));
        $replying = $this->plugin($this->placePlugin(['abilities' => ['carriesEmail', 'receivesReplies'], 'services' => [ClockInterface::class, MessageReplies::class]]));

        $this->assertSame('Its manifest names the handler of replies to messages, which only a message transport that receives replies is given.', $email->unfit);
        $this->assertNull($replying->unfit);
    }

    public function test_a_plugin_in_use_whose_manifest_an_update_changed_is_handed_out_and_does_its_work_with_no_act_of_an_admin(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $this->updateManifest($plugin->name(), ['version' => '2.0.0', 'abilities' => ['carriesEmail', 'carriesText']]);
        $changed = $this->plugin($plugin->name());
        $registry = $this->app->make(PluginRegistry::class);

        $transport = $registry->messageTransport($changed);

        $this->assertSame([PluginState::InUse, null, '2.0.0'], [$changed->state, $changed->unfit, $changed->manifest->version]);
        $this->assertContains($plugin->name(), $this->names($registry->ofCapability(Capability::MessageTransportInterface)));
        $this->assertInstanceOf(MessageTransportInterface::class, $transport);
        $this->assertInstanceOf(SentMessage::class, $this->send($transport));
    }

    public function test_a_changed_manifest_is_in_the_audit_trail_once_by_the_system_and_a_second_change_makes_a_second(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $enabled = (int) DB::table('audit_entries')->max('sequence');

        $this->updateManifest($plugin->name(), ['version' => '2.0.0', 'abilities' => ['carriesEmail', 'carriesText'], 'services' => []]);
        $this->plugin($plugin->name());
        foreach ([1, 2] as $boot) {
            $this->readFolders();
            $this->plugin($plugin->name());
        }
        $once = $this->entriesSince($plugin, $enabled);
        $this->updateManifest($plugin->name(), ['version' => '2.1.0']);
        $this->plugin($plugin->name());
        $this->readFolders();
        $this->plugin($plugin->name());
        $twice = $this->entriesSince($plugin, $enabled);

        $this->assertCount(1, $once, 'Two more boots record nothing more.');
        $this->assertSame(['system', PluginRecords::MANIFEST_CHANGED_CAUSE, null, null], [$once[0]->actor_type, $once[0]->cause, $once[0]->actor_person_id, $once[0]->operation_id]);
        $changes = array_column((array) json_decode((string) $once[0]->changes, true), null, 'field');
        $this->assertSame(['1.0.0', '2.0.0'], [$changes['manifestVersion']['before'] ?? null, $changes['manifestVersion']['after'] ?? null]);
        $this->assertSame(['carriesEmail', 'carriesEmail, carriesText'], [$changes['manifestAbilities']['before'] ?? null, $changes['manifestAbilities']['after'] ?? null]);
        $this->assertSame([ClockInterface::class, ''], [$changes['manifestServices']['before'] ?? null, $changes['manifestServices']['after'] ?? null]);
        $this->assertArrayNotHasKey('state', $changes, 'The update pauses nothing, so its state is as it was.');
        $this->assertCount(2, $twice, 'A second change is a second entry.');
        $this->assertSame(PluginState::InUse, $this->plugin($plugin->name())->state);
    }

    #[Group('slow')]
    public function test_two_first_changes_of_one_plugin_at_once_answer_a_refusal(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        config(['database.connections.otherAdmin' => config('database.connections.'.config('database.default'))]);
        $otherAdmin = DB::connection('otherAdmin');
        $otherAdmin->beginTransaction();
        $this->assertTrue($this->app->make(NamedLock::class)->acquireForTransaction('plugins.record:'.$plugin->name(), 0, $otherAdmin));

        $result = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledPlugin|Refusal => DB::transaction(fn (): InstalledPlugin|Refusal => $this->app->make(PluginAdministration::class)->changeState($plugin, PluginState::InUse)));
        $otherAdmin->rollBack();

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::Unavailable, $result->code);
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
     * The audit entries of a plugin's record after a point in the trail, oldest first.
     *
     * @param  InstalledPlugin  $plugin  The plugin, with a record.
     * @param  int  $after  The sequence they come after.
     * @return list<object{actor_type: string, cause: ?string, actor_person_id: ?string, operation_id: ?string, changes: string}>
     */
    private function entriesSince(InstalledPlugin $plugin, int $after): array
    {
        /** @var list<object{actor_type: string, cause: ?string, actor_person_id: ?string, operation_id: ?string, changes: string}> */
        return DB::table('audit_entries')->where('record_type', 'pluginRecord')->where('record_public_id', $plugin->id->value)
            ->where('sequence', '>', $after)->orderBy('sequence')->get(['actor_type', 'cause', 'actor_person_id', 'operation_id', 'changes'])->all();
    }

    /**
     * An admin who may manage a plugin, as the header that names them.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return array<string, string>
     */
    private function admin(InstalledPlugin $plugin): array
    {
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable]);
        $this->permissions->authorize($adminId, $plugin->id);

        return $as;
    }
}
