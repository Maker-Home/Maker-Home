<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\Catalogue\HookName;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\SignIn\SignInSession;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\MailingLists\MailingListRecipients;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * Managing an address's subscriptions from the link sent to it: the link's token reaches its address's record and
 * nothing else, a press chooses lists, and the answers hold no field of any person (MSG-5, SEC-32, API-19).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
 */
final class AddressSubscriptionsTest extends MailingListsTestCase
{
    public function test_a_token_with_no_person_reaches_its_address_s_record_and_nothing_else(): void
    {
        $address = $this->lists->address();
        $other = $this->lists->address();
        $token = $this->exchanged($this->lists->manageSecret($address));
        $session = (new SignInSession)->newQuery()->orderByDesc('id')->firstOrFail();
        $this->assertNull($session->person_id, 'The token names no person.');
        $this->assertSame($address->address, $session->address);
        $person = $this->people->person();

        $read = $this->callOperation('GET', '/api/v1/addressSubscriptions', headers: $token)->assertStatus(200);
        $read->assertJsonPath('address', $address->address);
        $this->assertSame(['address', 'unsubscribedFromEveryList', 'items', 'nextCursor', 'previousCursor'], array_keys((array) $read->json()));
        $sent = (array) $this->callOperation('GET', '/api/v1/addressSubscriptions?subscribed=true', headers: $token)->assertStatus(200)->assertJsonPath('address', $address->address)->json('items');
        $this->assertSame([], array_values(array_filter($sent, static fn (array $list): bool => $list['subscribed'] !== true)), 'The filter keeps the lists the address is sent.');
        $this->callOperation('GET', '/api/v1/addressSubscriptions?limit=1', headers: $token)->assertStatus(200)->assertJsonCount(min(1, count((array) $read->json('items'))), 'items');

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/mailingListSubscriptions', headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', '/api/v1/addressSubscriptions/confirm', [], $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/mailingLists/'.$this->lists->subscribed()->public_id, headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/addressSubscriptions?address='.$other->address, headers: $token)->assertStatus(400);
        $this->callOperation('GET', '/api/v1/addressSubscriptions')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        [, $member] = $this->signedIn();
        $this->callOperation('GET', '/api/v1/addressSubscriptions', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_opening_the_page_changes_nothing_and_a_press_chooses(): void
    {
        $joined = $this->lists->subscribed();
        $other = $this->lists->subscribed();
        $address = $this->lists->subscribedTo($joined);
        $token = $this->exchanged($this->lists->manageSecret($address));
        $writes = DB::table('audit_entries')->count();

        $read = $this->callOperation('GET', '/api/v1/addressSubscriptions', headers: $token)->assertStatus(200);
        $shown = $this->shown((array) $read->json('items'));
        $this->assertTrue($shown[$joined->public_id]);
        $this->assertFalse($shown[$other->public_id]);
        $this->assertSame($writes, DB::table('audit_entries')->count(), 'Reading writes nothing.');

        $this->callOperation('PUT', '/api/v1/addressSubscriptions', ['subscribed' => [$other->public_id]], $token)->assertStatus(204);

        $after = $this->shown((array) $this->callOperation('GET', '/api/v1/addressSubscriptions', headers: $token)->assertStatus(200)->json('items'));
        $this->assertFalse($after[$joined->public_id], 'A list shown and not named is left.');
        $this->assertTrue($after[$other->public_id]);
        $subscriptions = $this->app->make(ListSubscriptions::class);
        $this->assertFalse($subscriptions->isOn($joined, $address));
        $this->assertTrue($subscriptions->isOn($other, $address));
        $this->assertSame(1, DB::table('list_unsubscribes')->where('message_address_id', $address->id)->where('mailing_list_id', $joined->id)->where('way', 'link')->count());
        $entry = DB::table('audit_entries')->where('record_type', 'listUnsubscribe')->orderByDesc('id')->first();
        $this->assertSame(['link', 'link', null, 'setAddressSubscriptions'], [$entry?->actor_type, $entry?->credential_type, $entry?->actor_person_id, $entry?->operation_id], 'The change names the link and no person.');

        $again = DB::table('audit_entries')->count();
        $this->callOperation('PUT', '/api/v1/addressSubscriptions', ['subscribed' => [$other->public_id]], $token)->assertStatus(204);
        $this->assertSame($again, DB::table('audit_entries')->count(), 'A choice that changes nothing writes nothing.');
    }

    #[Group('slow')]
    public function test_leaving_every_list_wins_over_a_computed_list_and_a_later_choice_brings_one_back(): void
    {
        [$member, $known] = $this->knownMember();
        $computed = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $newsletter = $this->lists->subscribed();
        $this->assertSame($known, $this->app->make(MailingListRecipients::class)->addressOf($member));
        $address = $this->app->make(ListSubscriptions::class)->address($known);
        $this->lists->subscribedTo($newsletter, $address);
        $token = $this->exchanged($this->lists->manageSecret($address));
        $this->assertTrue($this->shown((array) $this->callOperation('GET', '/api/v1/addressSubscriptions', headers: $token)->json('items'))[$computed->public_id], 'A member is sent the members\' list.');

        $this->callOperation('PUT', '/api/v1/addressSubscriptions', ['subscribed' => [], 'unsubscribedFromEveryList' => true], $token)->assertStatus(204);
        $left = $this->callOperation('GET', '/api/v1/addressSubscriptions', headers: $token)->assertStatus(200);

        $left->assertJsonPath('unsubscribedFromEveryList', true);
        $this->assertSame([$computed->public_id => false, $newsletter->public_id => false], array_intersect_key($this->shown((array) $left->json('items')), [$computed->public_id => true, $newsletter->public_id => true]));
        $recipients = $this->app->make(MailingListRecipients::class);
        $this->assertNotContains($address->address, $this->addressesOf($recipients->of([$computed, $newsletter])));
        $this->assertNotSame([], array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0] === HookName::MailingListUnsubscribed && $hook[1]['mailingListId'] === null));

        $this->travel(1)->seconds();
        $this->callOperation('PUT', '/api/v1/addressSubscriptions', ['subscribed' => [$newsletter->public_id]], $token)->assertStatus(204);
        $this->callOperation('GET', '/api/v1/addressSubscriptions', headers: $token)->assertStatus(200)->assertJsonPath('unsubscribedFromEveryList', false);
        $this->assertSame([$address->address], $this->addressesOf($recipients->of([$newsletter])), 'The owner\'s own later choice brings that list back.');
        $this->assertNotContains($address->address, $this->addressesOf($recipients->of([$computed])), 'And no other.');
    }

    public function test_a_choice_naming_a_list_not_shown_or_leaving_every_list_while_naming_one_is_refused(): void
    {
        $hidden = $this->lists->subscribed(openToPublic: false);
        $shown = $this->lists->subscribed();
        $address = $this->lists->address();
        $token = $this->exchanged($this->lists->manageSecret($address));
        $before = DB::table('list_subscriptions')->count();

        $this->callOperation('PUT', '/api/v1/addressSubscriptions', ['subscribed' => [$hidden->public_id]], $token)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['subscribed']]]);
        $this->callOperation('PUT', '/api/v1/addressSubscriptions', ['subscribed' => [$shown->public_id], 'unsubscribedFromEveryList' => true], $token)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['unsubscribedFromEveryList']]]);
        $this->callOperation('PUT', '/api/v1/addressSubscriptions', ['subscribed' => [], 'address' => 'other@example.org'], $token)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['address']]]);

        $this->assertSame($before, DB::table('list_subscriptions')->count());
    }

    public function test_a_list_the_import_source_is_in_charge_of_is_shown_and_not_changed_here(): void
    {
        $imported = $this->lists->inSourceCharge();
        $address = $this->lists->subscribedTo($imported);
        $token = $this->exchanged($this->lists->manageSecret($address));

        $read = $this->callOperation('GET', '/api/v1/addressSubscriptions', headers: $token)->assertStatus(200);
        $entry = collect((array) $read->json('items'))->firstWhere('mailingListId', $imported->public_id);
        $this->assertIsArray($entry);
        $this->assertSame([true, false], [$entry['subscribed'], $entry['changeable']]);

        $this->callOperation('PUT', '/api/v1/addressSubscriptions', ['subscribed' => []], $token)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $this->assertTrue($this->app->make(ListSubscriptions::class)->isOn($imported, $address));
        $this->callOperation('PUT', '/api/v1/addressSubscriptions', ['subscribed' => [], 'unsubscribedFromEveryList' => true], $token)->assertStatus(204);
        $this->assertFalse($this->app->make(ListSubscriptions::class)->isOn($imported, $address), 'Leaving every list may always be chosen.');
    }

    /**
     * Whether each list shown is sent, by its id.
     *
     * @param  array<array-key, mixed>  $lists  The answer's lists, as decoded.
     * @return array<string, bool>
     */
    private function shown(array $lists): array
    {
        $shown = [];
        foreach ($lists as $entry) {
            $this->assertIsArray($entry);
            $shown[(string) $entry['mailingListId']] = $entry['subscribed'] === true;
        }

        return $shown;
    }
}
