<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Services\MailingLists\ListSubscriptions;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Support\Facades\DB;

/**
 * A person's own subscriptions: listed a page at a time, kept to those sent where asked, and chosen by the person for
 * the address known to be theirs, with no email to confirm, and anyone else's answered as an id that names nobody (MSG-5,
 * POR-9, SEC-10).
 */
final class PersonSubscriptionsTest extends MailingListsTestCase
{
    public function test_a_person_reads_and_chooses_their_own_lists_with_no_email_to_confirm(): void
    {
        [$member, $address] = $this->knownMember();
        [, $as] = $this->signedIn(person: $member);
        $members = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $newsletter = $this->lists->subscribed();

        $path = "/api/v1/people/{$member->public_id}/mailingListSubscriptions";
        $read = $this->callOperation('GET', $path.'?limit=200', headers: $as)->assertStatus(200);
        $this->assertSame(['addressKnown', 'unsubscribedFromEveryList', 'items', 'nextCursor', 'previousCursor'], array_keys((array) $read->json()));
        $read->assertJsonPath('addressKnown', true);
        $this->assertSame(['etag', 'mailingListId', 'name', 'description', 'type', 'subscribed', 'changeable'], array_keys((array) $read->json('items.0')));
        $shown = array_column((array) $read->json('items'), 'subscribed', 'mailingListId');
        $this->assertTrue($shown[$members->public_id]);
        $this->assertFalse($shown[$newsletter->public_id]);
        $this->assertSame(0, DB::table('message_addresses')->where('address', $address)->count(), 'Reading writes nothing.');
        $sent = array_column((array) $this->callOperation('GET', $path.'?limit=200&subscribed=true', headers: $as)->assertStatus(200)->json('items'), 'subscribed', 'mailingListId');
        $this->assertSame([true], array_values(array_unique($sent)), 'The filter keeps the lists the person is sent.');
        $this->assertArrayHasKey($members->public_id, $sent);
        $first = $this->callOperation('GET', $path.'?limit=1', headers: $as)->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('addressKnown', true);
        $next = $this->callOperation('GET', $path.'?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->assertNotSame($first->json('items.0.mailingListId'), $next->json('items.0.mailingListId'), 'A page goes on from the one before.');
        [, $other] = $this->signedIn(person: $this->people->person());
        $this->callOperation('GET', $path, headers: $other)->assertStatus(403);

        $this->callOperationFromRead('PUT', "/api/v1/people/{$member->public_id}/mailingListSubscriptions/{$newsletter->public_id}", ['subscribed' => true], $as)
            ->assertStatus(200)->assertJsonPath('subscribed', true)->assertJsonPath('mailingListId', $newsletter->public_id);
        $this->travel(1)->seconds();
        $this->callOperationFromRead('PUT', "/api/v1/people/{$member->public_id}/mailingListSubscriptions/{$members->public_id}", ['subscribed' => false], $as)
            ->assertStatus(200)->assertJsonPath('subscribed', false);

        $record = $this->app->make(ListSubscriptions::class)->findAddress($address);
        $this->assertNotNull($record);
        $this->assertSame(1, DB::table('list_subscriptions')->where('message_address_id', $record->id)->where('way', 'portal')->count());
        $this->assertSame(1, DB::table('list_unsubscribes')->where('message_address_id', $record->id)->where('way', 'portal')->count());
        $this->assertSame([], $this->outbox->to($address), 'No email asks to confirm an address known to be the person\'s.');
    }

    public function test_a_choice_of_a_list_not_shown_a_list_kept_elsewhere_or_with_no_known_address_is_refused(): void
    {
        [$member, $address] = $this->knownMember();
        [, $as] = $this->signedIn(person: $member);
        $hidden = $this->lists->subscribed(openToPublic: false);
        $imported = $this->lists->inSourceCharge();
        $this->lists->subscribedTo($imported, $this->app->make(ListSubscriptions::class)->address($address));
        $path = "/api/v1/people/{$member->public_id}/mailingListSubscriptions/";

        $this->callOperationFromRead('PUT', $path.$hidden->public_id, ['subscribed' => true], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PUT', $path.$imported->public_id, ['subscribed' => false], $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $this->callOperationFromRead('PUT', $path.$imported->public_id, ['subscribed' => true], $as)->assertStatus(200)->assertJsonPath('changeable', false);
        $this->callOperationFromRead('PUT', $path.$this->unknownId()->value, ['subscribed' => true], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PUT', $path.$hidden->public_id, ['subscribed' => 'yes'], $as)->assertStatus(400);
        $this->callOperationFromRead('PUT', $path.$hidden->public_id, ['subscribed' => true, 'address' => 'x@example.org'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['address']]]);

        [$typed, $typedAs] = $this->signedIn(person: $this->people->person());
        $this->callOperation('GET', "/api/v1/people/{$typed->public_id}/mailingListSubscriptions", headers: $typedAs)->assertStatus(200)
            ->assertJsonPath('addressKnown', false)->assertJsonPath('items', []);
        $open = $this->lists->subscribed();
        $this->callOperationFromRead('PUT', "/api/v1/people/{$typed->public_id}/mailingListSubscriptions/{$open->public_id}", ['subscribed' => true], $typedAs)
            ->assertStatus(422)->assertJsonPath('error.code', 'channelNeeded');
    }
}
