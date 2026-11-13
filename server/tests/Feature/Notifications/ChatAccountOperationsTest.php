<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\TiedBy;
use App\Models\Notifications\ChatAccount;
use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Tying a person to their account at a chat transport by hand, and untying it (docs/design.md SLK-2,
 * D149, R78): the answer is the person, whose contact points carry the account; a provider that does
 * not carry chat, a person the caller does not reach and an account not tied are not found; an account
 * another person holds is refused, and nothing is tied to a record a merge took away.
 */
final class ChatAccountOperationsTest extends NotificationsTestCase
{
    public function test_an_admin_ties_an_account_by_hand_and_the_person_shows_it(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountTie]);
        $person = $this->people->personWithEveryDetail();
        $this->permissions->reach($admin->publicId(), $person->public_id);
        $path = '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value;

        $response = $this->callOperation('PUT', $path, ['account' => 'U0001SAMPLE'], $as);

        $response->assertStatus(200)->assertJsonPath('id', $person->public_id)->assertJsonPath('name', $person->name)
            ->assertJsonPath('email', $this->emailOf($person))->assertJsonPath('suspended', false)->assertJsonPath('postalAddress.country', 'US')
            ->assertJsonPath('emergencyContact.relationship', 'Friend');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertContains(['channel' => 'chatDirectMessage', 'providerId' => $chat->id->value, 'address' => 'U0001SAMPLE', 'working' => true, 'notWorkingReason' => null, 'tiedBy' => 'hand'], (array) $response->json('contactPoints'));
        $this->assertContains(['channel' => 'email', 'providerId' => null, 'address' => $this->emailOf($person), 'working' => true, 'notWorkingReason' => null, 'tiedBy' => null], (array) $response->json('contactPoints'));
        $entry = DB::table('audit_entries')->where('record_kind', 'chatAccount')->orderByDesc('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$admin->public_id, 'tieChatAccount'], [$entry->actor_person_id, $entry->operation_id]);

        $this->callOperation('PUT', $path, ['account' => 'U0002SAMPLE'], $as)->assertStatus(200);
        $this->assertSame(['U0002SAMPLE'], (new ChatAccount)->newQuery()->where('person_id', $person->id)->pluck('account')->all(), 'A new tie takes the place of the one before.');
    }

    public function test_an_account_is_untied_once_and_then_there_is_none_to_untie(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountTie]);
        $person = $this->people->person();
        $this->permissions->reach($admin->publicId(), $person->public_id);
        $this->tieChat($person, $chat);
        $path = '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value;

        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(204)->assertContent('');
        $this->assertSame(0, (new ChatAccount)->newQuery()->where('person_id', $person->id)->count());
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(404);
    }

    public function test_a_provider_that_carries_no_chat_another_persons_record_and_bad_input_are_refused(): void
    {
        $email = $this->transport(['carriesEmail']);
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountTie]);
        [, $plain] = $this->signedIn();
        $person = $this->people->person();
        $stranger = $this->people->person();
        $this->permissions->reach($admin->publicId(), $person->public_id);

        $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$email->id->value, ['account' => 'U1'], $as)->assertStatus(404);
        $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$this->unknownId()->value, ['account' => 'U1'], $as)->assertStatus(404);
        $notTheirs = $this->callOperation('PUT', '/api/v1/people/'.$stranger->public_id.'/chatAccounts/'.$chat->id->value, ['account' => 'U1'], $as);
        $missing = $this->callOperation('PUT', '/api/v1/people/'.$this->unknownId()->value.'/chatAccounts/'.$chat->id->value, ['account' => 'U1'], $as);
        $notTheirs->assertStatus(404);
        $this->assertSame($missing->json('error'), $notTheirs->json('error'));
        $this->callOperation('DELETE', '/api/v1/people/'.$stranger->public_id.'/chatAccounts/'.$chat->id->value, headers: $as)->assertStatus(404);
        $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value, ['account' => 'U1'], $plain)->assertStatus(403);
        $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value, ['account' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['account']]]);
        $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value, ['account' => 'U1', 'tiedBy' => 'match'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['tiedBy']]]);
        $this->callOperation('DELETE', '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value.'?force=1', headers: $as)->assertStatus(400);
        $this->assertSame(0, (new ChatAccount)->newQuery()->whereIn('person_id', [$person->id, $stranger->id])->count());
    }

    public function test_an_account_another_person_holds_is_refused_by_hand_and_by_a_match_without_saying_who(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountTie]);
        $holder = $this->people->person();
        $person = $this->people->person();
        $this->permissions->reach($admin->publicId(), $person->public_id);
        $account = $this->tieChat($holder, $chat);

        $refused = $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value, ['account' => $account], $as);
        $matched = $this->app->make(ChatAccounts::class)->tie($person, $chat, $account, TiedBy::Match);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'chatAccountTaken');
        $this->assertStringNotContainsString($holder->name, (string) $refused->getContent());
        $this->assertStringNotContainsString($holder->public_id, (string) $refused->getContent());
        $this->assertInstanceOf(Refusal::class, $matched);
        $this->assertSame(RefusalCode::ChatAccountTaken, $matched->code);
        $this->assertSame([$holder->id], array_map('intval', (new ChatAccount)->newQuery()->where('account', $account)->pluck('person_id')->all()), 'The account stays with the one who holds it.');
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(ChatAccounts::class)->tie($holder, $chat, $account, TiedBy::Hand), 'Its holder ties it again.');
    }

    public function test_an_account_is_never_tied_to_a_record_a_merge_took_away(): void
    {
        $chat = $this->transport(['carriesChat']);
        $kept = $this->people->person();
        $merged = $this->people->person();
        $loadedBefore = (new Person)->newQuery()->whereKey($merged->id)->firstOrFail();
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($kept, $merged)));

        try {
            $this->app->make(ChatAccounts::class)->tie($loadedBefore, $chat, 'U'.strtoupper(bin2hex(random_bytes(5))), TiedBy::Hand);
            $this->fail('A tie to a merged record is refused.');
        } catch (RecordGone) {
        }
        $this->assertSame(0, (new ChatAccount)->newQuery()->where('person_id', $merged->id)->count());
    }
}
