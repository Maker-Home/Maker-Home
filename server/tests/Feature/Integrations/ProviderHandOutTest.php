<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageChannel;
use App\Enums\Integrations\ProviderState;
use App\Enums\Integrations\ProviderWork;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderGuard;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Integrations\ProviderStores;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\Greedy\GreedyTransport;

/**
 * What the registry hands out, and to whom (docs/design.md INT-11, INT-15, SEC-25, INT-6): a provider
 * that faults is rolled back to the call before its fault is kept, a database error it caused included;
 * a provider being wound down is handed only the work its state takes; a provider that takes more than
 * its manifest names, or than any provider may be given, is never made; a folder changed since an admin
 * accepted it is handed to nothing until an admin gives it its state again; and two first changes of one
 * provider at once answer a refusal, not a failure.
 */
final class ProviderHandOutTest extends IntegrationsTestCase
{
    public function test_a_provider_whose_call_aborts_the_transaction_is_rolled_back_to_its_call_and_its_fault_is_kept(): void
    {
        $provider = $this->enable($this->placeProvider());
        $this->script->misbehave($provider->name(), 'send', 'databaseError');
        $transport = $this->app->make(ProviderRegistry::class)->messageTransport($provider);
        $this->assertInstanceOf(MessageTransport::class, $transport);

        [$answer, $after] = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): array => DB::transaction(fn (): array => [
            $transport->send($this->message()),
            DB::selectOne('SELECT 1 AS still'),
        ]));

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Unavailable, $answer->code);
        $this->assertSame(1, (int) ($after->still ?? 0), 'The caller\'s transaction is still usable.');
        $this->assertSame(['threw'], DB::table('provider_faults')->where('provider_id', $provider->recordId)->pluck('kind')->all());
    }

    public function test_nothing_a_provider_wrote_before_it_faulted_is_kept(): void
    {
        $provider = $this->enable($this->placeProvider());
        $this->script->misbehave($provider->name(), 'send', 'writeThenThrow');
        $transport = $this->app->make(ProviderRegistry::class)->messageTransport($provider);
        $this->assertInstanceOf(MessageTransport::class, $transport);

        $answer = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): SentMessage|Refusal => DB::transaction(fn (): SentMessage|Refusal => $transport->send($this->message())));

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame([], DB::table('provider_store_entries')->where('provider_id', $provider->recordId)->pluck('key')->all());
    }

    public function test_a_closing_provider_takes_on_nothing_new_and_goes_on_with_what_it_has(): void
    {
        $provider = $this->enable($this->placeProvider(), ProviderState::Closing);
        $registry = $this->app->make(ProviderRegistry::class);

        $new = $registry->messageTransport($provider);
        $ongoing = $registry->messageTransport($provider, ProviderWork::Ongoing);

        $this->assertNotContains($provider->name(), $this->names($registry->ofCapability(Capability::MessageTransport)));
        $this->assertContains($provider->name(), $this->names($registry->ofCapability(Capability::MessageTransport, ProviderWork::Ongoing)));
        $this->assertInstanceOf(Refusal::class, $new);
        $this->assertSame(RefusalCode::Unavailable, $new->code);
        $this->assertInstanceOf(MessageTransport::class, $ongoing);
        $this->assertInstanceOf(SentMessage::class, $this->send($ongoing));
    }

    public function test_a_history_only_provider_is_asked_about_the_past_and_nothing_that_acts(): void
    {
        $provider = $this->enable($this->placeProvider(), ProviderState::HistoryOnly);
        $registry = $this->app->make(ProviderRegistry::class);

        $past = $registry->messageTransport($provider, ProviderWork::Past);

        $this->assertInstanceOf(Refusal::class, $registry->messageTransport($provider, ProviderWork::Ongoing));
        $this->assertNotContains($provider->name(), $this->names($registry->ofCapability(Capability::MessageTransport, ProviderWork::Ongoing)));
        $this->assertContains($provider->name(), $this->names($registry->ofCapability(Capability::MessageTransport, ProviderWork::Past)));
        $this->assertInstanceOf(MessageTransport::class, $past);
        $sent = $this->send($past);
        $this->assertInstanceOf(Refusal::class, $sent);
        $this->assertStringContainsString('history only', $sent->message);
        $this->assertSame([], $this->script->processed[$provider->name()] ?? []);
    }

    public function test_a_provider_that_takes_more_than_its_manifest_names_or_any_provider_may_be_given_is_never_made(): void
    {
        $unnamed = $this->provider($this->placeProvider(['services' => []]));
        $forbidden = $this->provider($this->placeProvider(['services' => [ClockInterface::class, ProviderStores::class]]));
        $greedy = $this->provider($this->placeProvider(['class' => GreedyTransport::class, 'webhook' => null, 'services' => []]));
        $fits = $this->provider($this->placeProvider());

        $this->assertStringContainsString('takes '.ClockInterface::class.', which its manifest does not name', (string) $unnamed->unfit);
        $this->assertStringContainsString(ProviderStores::class.', which is not a service a provider may be given', (string) $forbidden->unfit);
        $this->assertStringContainsString('GreedyHelper takes '.ProviderStores::class, (string) $greedy->unfit, 'A class of its own is read through.');
        $this->assertNull($fits->unfit, 'A class of its own namespace, and a service its manifest names, are what it may take.');
        $this->callOperation('PUT', '/api/v1/providers/'.$greedy->id->value.'/state', ['state' => 'inUse'], $this->admin($greedy))
            ->assertStatus(422)->assertJsonPath('error.code', 'interfaceVersionMismatch');
    }

    public function test_a_folder_changed_since_an_admin_accepted_it_is_handed_to_nothing_until_an_admin_gives_it_its_state_again(): void
    {
        $provider = $this->enable($this->placeProvider());
        $manifest = $this->folders->root.'/'.$provider->name().'/manifest.json';
        file_put_contents($manifest, str_replace('"1.0.0"', '"2.0.0"', (string) file_get_contents($manifest)));
        $this->placeProvider();
        $changed = $this->provider($provider->name());
        $registry = $this->app->make(ProviderRegistry::class);

        $refused = $registry->messageTransport($changed);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::InterfaceVersionMismatch, $refused->code);
        $this->assertStringContainsString('version 1.0.0 then, 2.0.0 now', (string) $changed->unfit);
        $this->assertNotContains($provider->name(), $this->names($registry->ofCapability(Capability::MessageTransport)));

        $this->callOperation('PUT', '/api/v1/providers/'.$provider->id->value.'/state', ['state' => 'inUse'], $this->admin($provider))->assertStatus(200);

        $this->assertInstanceOf(MessageTransport::class, $this->app->make(ProviderRegistry::class)->messageTransport($this->provider($provider->name())));
        $entry = DB::table('audit_entries')->where('record_kind', 'providerRecord')->where('record_public_id', $provider->id->value)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame('changeProviderState', $entry->operation_id, 'Accepting the update is an audited change.');
        $this->assertSame(['2.0.0', hash_file('sha256', $manifest)], DB::table('providers')->where('id', $provider->recordId)->first(['manifest_version', 'manifest_hash']) === null ? [] : array_values((array) DB::table('providers')->where('id', $provider->recordId)->first(['manifest_version', 'manifest_hash'])));
    }

    public function test_two_first_changes_of_one_provider_at_once_answer_a_refusal(): void
    {
        $provider = $this->provider($this->placeProvider());
        config(['database.connections.otherAdmin' => config('database.connections.'.config('database.default'))]);
        $otherAdmin = DB::connection('otherAdmin');
        $otherAdmin->beginTransaction();
        $this->assertTrue($this->app->make(NamedLock::class)->takeForTransaction('providers.record:'.$provider->name(), 0, $otherAdmin));

        $answer = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledProvider|Refusal => DB::transaction(fn (): InstalledProvider|Refusal => $this->app->make(ProviderAdministration::class)->changeState($provider, ProviderState::InUse)));
        $otherAdmin->rollBack();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Unavailable, $answer->code);
        $this->assertNull($this->provider($provider->name())->recordId);
    }

    /**
     * The guard the registry uses, so a test reads that it is the one bound.
     */
    public function test_the_guard_is_one_service(): void
    {
        $this->assertSame($this->app->make(ProviderGuard::class)::class, ProviderGuard::class);
    }

    /**
     * Send a message through a transport, as a part's job would.
     *
     * @param  MessageTransport  $transport  The transport.
     */
    private function send(MessageTransport $transport): SentMessage|Refusal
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
     * The names of some providers.
     *
     * @param  list<InstalledProvider>  $providers  The providers.
     * @return list<string>
     */
    private function names(array $providers): array
    {
        return array_map(static fn (InstalledProvider $provider): string => $provider->name(), $providers);
    }

    /**
     * An admin who may manage a provider, as the header that names them.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return array<string, string>
     */
    private function admin(InstalledProvider $provider): array
    {
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $provider->id);

        return $as;
    }
}
