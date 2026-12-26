<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\LinkedBy;
use App\Models\Notifications\ChatAccount;
use App\Models\People\Person;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Audit\RecordGone;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\ChatAccountLink;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;

/**
 * Tying a person to their account at a chat transport by hand, and untying it, answered with the person, whose contact
 * points carry the account (SLK-2).
 */
final class ChatAccountOperationsTest extends NotificationsTestCase
{
    public function test_an_admin_ties_an_account_by_hand_and_the_person_shows_it(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $person = $this->people->personWithEveryDetail();
        $this->permissions->authorize($admin->publicId(), $person->public_id);
        $path = '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value;
        $tie = '/api/v1/people/'.$person->public_id.'/chatAccounts';

        $tied = $this->callOperation('POST', $tie, ['pluginId' => $chat->id->value, 'account' => 'U0001SAMPLE'], $as);
        $response = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as);

        $tied->assertCreated();
        $this->assertSame(['plugin' => ['id' => $chat->id->value, 'name' => $chat->name()], 'account' => 'U0001SAMPLE'], ApiTestCase::withoutTags((array) $tied->json()), 'It answers the account tied.');
        $this->assertSame('no-store', $tied->headers->get('Cache-Control'));
        $response->assertOk()->assertJsonPath('id', $person->public_id)->assertJsonPath('displayName', $person->display_name)
            ->assertJsonPath('email', $this->emailOf($person))->assertJsonPath('suspended', false)->assertJsonPath('postalAddress.country', 'US')
            ->assertJsonPath('emergencyContact.relationship', 'Friend');
        $this->assertContains(['channel' => 'chatDirectMessage', 'plugin' => ['id' => $chat->id->value, 'name' => $chat->name()], 'address' => 'U0001SAMPLE', 'working' => true, 'suppressionReason' => null, 'linkedBy' => 'hand'], ApiTestCase::withoutTags((array) $response->json('contactPoints')));
        $this->assertContains(['channel' => 'email', 'plugin' => null, 'address' => $this->emailOf($person), 'working' => true, 'suppressionReason' => null, 'linkedBy' => null], ApiTestCase::withoutTags((array) $response->json('contactPoints')));
        $entry = DB::table('audit_entries')->where('record_type', 'chatAccount')->orderByDesc('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$admin->public_id, 'tieChatAccount'], [$entry->actor_person_id, $entry->operation_id]);

        $this->callOperation('POST', $tie, ['pluginId' => $chat->id->value, 'account' => 'U0002SAMPLE'], $as)->assertCreated();
        $this->assertSame(['U0002SAMPLE'], (new ChatAccount)->newQuery()->where('person_id', $person->id)->pluck('account')->all(), 'A new tie takes the place of the one before.');
    }

    public function test_the_person_s_answer_carries_the_accounts_untied_by_hand_until_one_is_tied_by_hand_again(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $person = $this->people->person();
        $this->permissions->authorize($admin->publicId(), $person->public_id);
        $path = '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value;
        $tie = '/api/v1/people/'.$person->public_id.'/chatAccounts';
        $read = '/api/v1/people/'.$person->public_id;
        $this->callOperation('POST', $tie, ['pluginId' => $chat->id->value, 'account' => 'U0003SAMPLE'], $as)->assertCreated();
        $this->callOperation('GET', $read, headers: $as)->assertOk()->assertJsonPath('unlinkedChatAccounts', []);
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(204);

        $this->callOperation('POST', $tie, ['pluginId' => $chat->id->value, 'account' => 'U0004SAMPLE'], $as)->assertCreated();
        $other = $this->callOperation('GET', $read, headers: $as)->assertOk();

        $this->assertSame([['plugin' => ['id' => $chat->id->value, 'name' => $chat->name()], 'account' => 'U0003SAMPLE']], ApiTestCase::withoutTags($other->json('unlinkedChatAccounts')));
        $this->callOperation('POST', $tie, ['pluginId' => $chat->id->value, 'account' => 'U0003SAMPLE'], $as)->assertCreated();
        $this->callOperation('GET', $read, headers: $as)->assertOk()->assertJsonPath('unlinkedChatAccounts', []);
        [, $stranger] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);
        $this->callOperation('POST', $tie, ['pluginId' => $chat->id->value, 'account' => 'U0005SAMPLE'], $stranger)->assertStatus(403);
    }

    public function test_an_account_is_untied_once_and_then_there_is_none_to_untie(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);
        $person = $this->people->person();
        $this->permissions->authorize($admin->publicId(), $person->public_id);
        $this->tieChat($person, $chat);
        $path = '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value;
        $tie = '/api/v1/people/'.$person->public_id.'/chatAccounts';

        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(204)->assertContent('');
        $this->assertSame(0, (new ChatAccount)->newQuery()->where('person_id', $person->id)->count());
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(404);
    }

    public function test_a_plugin_that_carries_no_chat_another_persons_record_and_bad_input_are_refused(): void
    {
        $email = $this->transport(['carriesEmail']);
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);
        [, $plain] = $this->signedIn();
        $person = $this->people->person();
        $stranger = $this->people->person();
        $this->permissions->authorize($admin->publicId(), $person->public_id);

        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/chatAccounts', ['pluginId' => $email->id->value, 'account' => 'U1'], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/chatAccounts', ['pluginId' => $this->unknownId()->value, 'account' => 'U1'], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $notTheirs = $this->callOperation('POST', '/api/v1/people/'.$stranger->public_id.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => 'U1'], $as);
        $missing = $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => 'U1'], $as);
        $notTheirs->assertStatus(403);
        $this->assertSame($missing->json('error'), $notTheirs->json('error'));
        $this->callOperation('DELETE', '/api/v1/people/'.$stranger->public_id.'/chatAccounts/'.$chat->id->value, headers: $as)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => 'U1'], $plain)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['account']]]);
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => 'U1', 'linkedBy' => 'match'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['linkedBy']]]);
        $this->callOperation('DELETE', '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value.'?force=1', headers: $as)->assertStatus(400);
        $this->assertSame(0, (new ChatAccount)->newQuery()->whereIn('person_id', [$person->id, $stranger->id])->count());
    }

    public function test_an_account_another_person_holds_is_refused_by_hand_and_by_a_match_without_saying_who(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);
        $holder = $this->people->person();
        $person = $this->people->person();
        $this->permissions->authorize($admin->publicId(), $person->public_id);
        $account = $this->tieChat($holder, $chat);

        $refused = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => $account], $as);
        $matched = $this->app->make(ChatAccounts::class)->link($person, $chat, $account, LinkedBy::Match);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'chatAccountTaken');
        $this->assertStringNotContainsString($holder->display_name, (string) $refused->getContent());
        $this->assertStringNotContainsString($holder->public_id, (string) $refused->getContent());
        $this->assertInstanceOf(Refusal::class, $matched);
        $this->assertSame(RefusalCode::ChatAccountTaken, $matched->code);
        $this->assertSame([$holder->id], array_map('intval', (new ChatAccount)->newQuery()->where('account', $account)->pluck('person_id')->all()), 'The account stays with the one who holds it.');
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ChatAccounts::class)->link($holder, $chat, $account, LinkedBy::Hand), 'Its holder ties it again.');
    }

    public function test_an_import_takes_an_account_another_person_holds_by_a_match_and_not_one_held_by_hand_or_by_import(): void
    {
        $chat = $this->transport(['carriesChat']);
        $accounts = $this->app->make(ChatAccounts::class);
        $matched = $this->people->person();
        $imported = $this->people->person();
        $account = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $matchTie = $accounts->link($matched, $chat, $account, LinkedBy::Match);
        $this->assertInstanceOf(ChatAccountLink::class, $matchTie);
        $held = $matchTie->chatAccount;

        $answer = DB::transaction(static fn (): mixed => $accounts->link($imported, $chat, $account, LinkedBy::Import));

        $this->assertInstanceOf(ChatAccountLink::class, $answer);
        $this->assertTrue($answer->tookFromAnother, 'The answer says it ended another person\'s tie.');
        $this->assertFalse($matchTie->tookFromAnother);
        $taken = $answer->chatAccount;
        $this->assertSame([$imported->id, LinkedBy::Import], [$taken->person_id, $taken->linked_by]);
        $this->assertSame([], $accounts->getAccounts($matched));
        $this->assertSame(['created', 'deleted'], DB::table('audit_entries')->where('record_type', 'chatAccount')->where('record_public_id', $held->public_id)->orderBy('sequence')->pluck('action')->all(), 'The holder\'s record shows the tie ended.');
        $this->assertSame(['created'], DB::table('audit_entries')->where('record_type', 'chatAccount')->where('record_public_id', $taken->public_id)->pluck('action')->all());

        foreach ([LinkedBy::Hand, LinkedBy::Import] as $kept) {
            $holder = $this->people->person();
            $other = $this->people->person();
            $keptAccount = 'U'.strtoupper(bin2hex(random_bytes(5)));
            $this->assertNotInstanceOf(Refusal::class, $accounts->link($holder, $chat, $keptAccount, $kept));

            $refused = $accounts->link($other, $chat, $keptAccount, LinkedBy::Import);

            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::ChatAccountTaken, $refused->code);
            $this->assertSame([$holder->id], array_map('intval', (new ChatAccount)->newQuery()->where('account', $keptAccount)->pluck('person_id')->all()));
        }
    }

    public function test_an_import_s_tie_never_replaces_one_made_by_hand_and_answers_that_tie_unchanged(): void
    {
        $chat = $this->transport(['carriesChat']);
        $accounts = $this->app->make(ChatAccounts::class);
        $person = $this->people->person();
        $byHand = $this->tieChat($person, $chat);
        $entries = DB::table('audit_entries')->where('record_type', 'chatAccount')->count();

        $answer = DB::transaction(static fn (): mixed => $accounts->link($person, $chat, 'U'.strtoupper(bin2hex(random_bytes(5))), LinkedBy::Import));

        $this->assertInstanceOf(ChatAccountLink::class, $answer);
        $this->assertSame([$byHand, LinkedBy::Hand, false], [$answer->chatAccount->account, $answer->chatAccount->linked_by, $answer->tookFromAnother]);
        $this->assertSame($entries, DB::table('audit_entries')->where('record_type', 'chatAccount')->count(), 'Nothing is written.');
    }

    public function test_a_merge_keeps_a_tie_by_hand_over_the_kept_person_s_match_and_drops_a_mark_against_an_account_they_hold(): void
    {
        $chat = $this->transport(['carriesChat']);
        $accounts = $this->app->make(ChatAccounts::class);
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->assertNotInstanceOf(Refusal::class, $accounts->link($kept, $chat, 'U'.strtoupper(bin2hex(random_bytes(5))), LinkedBy::Match));
        $byHand = $this->tieChat($merged, $chat);

        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept)));

        $this->assertSame([[$byHand, LinkedBy::Hand]], array_map(static fn (ChatAccount $tie): array => [$tie->account, $tie->linked_by], $accounts->getAccounts($kept)), 'A tie by hand outranks a match.');

        $keeper = $this->people->person();
        $leaving = $this->people->person();
        $shared = 'U'.strtoupper(bin2hex(random_bytes(5)));
        $this->assertNotInstanceOf(Refusal::class, $accounts->link($leaving, $chat, $shared, LinkedBy::Hand));
        $this->assertTrue(DB::transaction(static fn (): bool => $accounts->unlink($leaving, $chat)));
        $this->assertNotInstanceOf(Refusal::class, $accounts->link($keeper, $chat, $shared, LinkedBy::Hand));

        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($keeper, $leaving, $keeper)));

        $this->assertSame([[$shared, LinkedBy::Hand]], array_map(static fn (ChatAccount $tie): array => [$tie->account, $tie->linked_by], $accounts->getAccounts($keeper)));
        $this->assertFalse($accounts->wasUnlinkedManually($keeper, (int) $chat->recordId, $shared), 'The moved mark would stand against the kept person\'s own account, so it is gone.');
    }

    public function test_a_tie_at_a_transport_that_was_on_and_is_now_off_is_refused_by_a_rule_of_its_own(): void
    {
        $chat = $this->transport(['carriesChat']);
        $this->changeState($chat, PluginState::Off);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);
        $person = $this->people->person();
        $this->permissions->authorize($admin->publicId(), $person->public_id);

        $response = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => 'U1WINDING'], $as);

        $response->assertStatus(422)->assertJsonPath('error.code', 'chatTransportOff');
        $this->assertSame([], $this->app->make(ChatAccounts::class)->getAccounts($person));
    }

    public function test_an_off_transport_takes_a_tie_only_while_it_was_never_in_use(): void
    {
        $accounts = $this->app->make(ChatAccounts::class);
        $retired = $this->transport(['carriesChat']);
        $this->changeState($retired, PluginState::Off);
        $neverOff = $this->transport(['carriesChat'], PluginState::Off);
        $person = $this->people->person();

        $refused = DB::transaction(fn (): mixed => $accounts->link($person, $this->plugin($retired->name()), 'U'.strtoupper(bin2hex(random_bytes(5))), LinkedBy::Hand));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::ChatTransportOff, $refused->code);
        $this->assertSame([], $accounts->getAccounts($person));
        $this->assertSame(PluginState::Off, $neverOff->state);
        $this->assertInstanceOf(ChatAccountLink::class, DB::transaction(static fn (): mixed => $accounts->link($person, $neverOff, 'U'.strtoupper(bin2hex(random_bytes(5))), LinkedBy::Hand)), 'A transport never yet in use takes a tie, as the import makes before it is put in use.');
    }

    public function test_a_holder_of_the_tie_permission_reads_the_chat_transports_and_whether_each_takes_a_tie(): void
    {
        $email = $this->transport(['carriesEmail']);
        $chat = $this->transport(['carriesChat', 'findsAccountByEmail']);
        $off = $this->transport(['carriesChat']);
        $this->changeState($off, PluginState::Off);
        [, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);
        [, $plain] = $this->signedIn([Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);

        $response = $this->callOperation('GET', '/api/v1/chatTransports?limit=200', headers: $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $listed = [];
        foreach ((array) $response->json('items') as $item) {
            $this->assertIsArray($item);
            $listed[$item['pluginId']] = $item;
        }
        $this->assertArrayNotHasKey($email->id->value, $listed, 'A transport that carries no chat is not listed.');
        $this->assertSame(['pluginId' => $chat->id->value, 'name' => $chat->name(), 'state' => 'inUse', 'takesTies' => true, 'findsAccounts' => true], ApiTestCase::withoutTags($listed[$chat->id->value]));
        $this->assertSame(['off', false, false], [$listed[$off->id->value]['state'], $listed[$off->id->value]['takesTies'], $listed[$off->id->value]['findsAccounts']]);
        $this->assertArrayNotHasKey('settings', $listed[$chat->id->value], 'Nothing of a transport\'s settings is told.');
        $this->callOperation('GET', '/api/v1/chatTransports', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/chatTransports?state=inUse', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
        $this->callOperation('GET', '/api/v1/chatTransports?cursor=notACursor', headers: $as)->assertStatus(400);
    }

    public function test_the_list_of_chat_transports_reads_page_by_page_to_its_end(): void
    {
        $one = $this->transport(['carriesChat']);
        $two = $this->transport(['carriesChat']);
        [, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);

        $first = $this->callOperation('GET', '/api/v1/chatTransports?limit=1', headers: $as)->assertStatus(200);
        $cursor = $first->json('nextCursor');
        $this->assertIsString($cursor);
        $second = $this->callOperation('GET', '/api/v1/chatTransports?limit=1&cursor='.urlencode($cursor), headers: $as)->assertStatus(200);

        $names = [$one->name(), $two->name()];
        sort($names);
        $this->assertSame([$names[0]], array_column((array) $first->json('items'), 'name'));
        $this->assertSame([$names[1]], array_column((array) $second->json('items'), 'name'));
        $this->assertNull($second->json('nextCursor'), 'The second page is the end.');
    }

    public function test_the_list_and_the_tie_give_one_answer_for_a_transport_whose_code_does_not_fit(): void
    {
        $chat = $this->transport(['carriesChat']);
        $manifest = $this->folders->root.'/'.$chat->name().'/manifest.json';
        file_put_contents($manifest, (string) json_encode([...(array) json_decode((string) file_get_contents($manifest), true), 'contractVersion' => '99']));
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->log));
        $this->app->forgetInstance(PluginRegistry::class);
        $unfit = $this->plugin($chat->name());
        $this->assertNotNull($unfit->unfit);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);
        $person = $this->people->person();
        $this->permissions->authorize($admin->publicId(), $person->public_id);

        $listed = $this->callOperation('GET', '/api/v1/chatTransports?limit=200', headers: $as)->assertStatus(200);
        $tie = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => 'U'.strtoupper(bin2hex(random_bytes(5)))], $as);

        $item = array_values(array_filter((array) $listed->json('items'), static fn (mixed $item): bool => is_array($item) && $item['pluginId'] === $chat->id->value));
        $this->assertSame([true], array_column($item, 'takesTies'));
        $tie->assertCreated();
    }

    public function test_an_account_is_never_tied_to_a_record_a_merge_took_away(): void
    {
        $chat = $this->transport(['carriesChat']);
        $kept = $this->people->person();
        $merged = $this->people->person();
        $loadedBefore = (new Person)->newQuery()->whereKey($merged->id)->firstOrFail();
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($kept, $merged)));

        try {
            $this->app->make(ChatAccounts::class)->link($loadedBefore, $chat, 'U'.strtoupper(bin2hex(random_bytes(5))), LinkedBy::Hand);
            $this->fail('A tie to a merged record is refused.');
        } catch (RecordGone) {
        }
        $this->assertSame(0, (new ChatAccount)->newQuery()->where('person_id', $merged->id)->count());
    }

    /**
     * Give a plugin a state as an admin would.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginState  $state  The state.
     */
    private function changeState(InstalledPlugin $plugin, PluginState $state): InstalledPlugin
    {
        $administration = $this->app->make(PluginAdministration::class);
        $changed = $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($plugin, $state)));
        $this->assertInstanceOf(InstalledPlugin::class, $changed);

        return $changed;
    }
}
