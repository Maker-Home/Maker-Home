<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Services\MailingLists\ListSubscriptions;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Support\Facades\DB;

/**
 * A person's own subscriptions (docs/design.md MSG-5, POR-9, SEC-10): read and chosen by the person, signed
 * in or by their personal token, for the address known to be theirs, with no email to confirm; anyone
 * else's is answered as an id that names nobody; a list the import source is in charge of is not changed;
 * and a person with no address known to be theirs can choose nothing.
 */
final class PersonSubscriptionsTest extends MailingListsTestCase
{
    public function test_a_person_reads_and_chooses_their_own_lists_with_no_email_to_confirm(): void
    {
        [$member, $address] = $this->knownMember();
        [, $as] = $this->signedIn(person: $member);
        $members = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $newsletter = $this->lists->subscribed();

        $read = $this->callOperation('GET', "/api/v1/people/{$member->public_id}/listSubscriptions", headers: $as)->assertStatus(200);
        $this->assertSame(['etag', 'addressKnown', 'unsubscribedFromEveryList', 'lists'], array_keys((array) $read->json()));
        $read->assertJsonPath('addressKnown', true);
        $this->assertSame(['mailingListId', 'name', 'description', 'type', 'subscribed', 'changeable'], array_keys((array) $read->json('lists.0')));
        $shown = array_column((array) $read->json('lists'), 'subscribed', 'mailingListId');
        $this->assertTrue($shown[$members->public_id]);
        $this->assertFalse($shown[$newsletter->public_id]);
        $this->assertSame(0, DB::table('message_addresses')->where('address', $address)->count(), 'Reading writes nothing.');

        $this->callOperationFromRead('PUT', "/api/v1/people/{$member->public_id}/listSubscriptions/{$newsletter->public_id}", ['subscribed' => true], $as)
            ->assertStatus(200)->assertJsonPath('subscribed', true)->assertJsonPath('mailingListId', $newsletter->public_id);
        $this->travel(1)->seconds();
        $this->callOperationFromRead('PUT', "/api/v1/people/{$member->public_id}/listSubscriptions/{$members->public_id}", ['subscribed' => false], $as)
            ->assertStatus(200)->assertJsonPath('subscribed', false);

        $record = $this->app->make(ListSubscriptions::class)->findAddress($address);
        $this->assertNotNull($record);
        $this->assertSame(1, DB::table('list_subscriptions')->where('message_address_id', $record->id)->where('way', 'portal')->count());
        $this->assertSame(1, DB::table('list_unsubscribes')->where('message_address_id', $record->id)->where('way', 'portal')->count());
        $this->assertSame([], $this->outbox->to($address), 'No email asks to confirm an address known to be the person\'s.');
    }

    public function test_a_personal_token_reaches_its_own_person_and_another_person_is_answered_as_nobody(): void
    {
        [$member] = $this->knownMember();
        [$other] = $this->knownMember();
        [, $personal] = $this->signedInWithPersonalToken(person: $member);
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MessagesMailingListCreate, Permission::MessagesMailingListEdit, Permission::MessagesMailingListView]);
        $newsletter = $this->lists->subscribed();

        $this->callOperation('GET', "/api/v1/people/{$member->public_id}/listSubscriptions", headers: $personal)->assertStatus(200);
        $this->callOperation('GET', "/api/v1/people/{$other->public_id}/listSubscriptions", headers: $personal)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', "/api/v1/people/{$this->unknownId()->value}/listSubscriptions", headers: $personal)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PUT', "/api/v1/people/{$other->public_id}/listSubscriptions/{$newsletter->public_id}", ['subscribed' => true], $personal)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', "/api/v1/people/{$other->public_id}/listSubscriptions", headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PUT', "/api/v1/people/{$other->public_id}/listSubscriptions/{$newsletter->public_id}", ['subscribed' => true], $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame(0, DB::table('list_subscriptions')->where('mailing_list_id', $newsletter->id)->count());
    }

    public function test_a_choice_of_a_list_not_shown_a_list_kept_elsewhere_or_with_no_known_address_is_refused(): void
    {
        [$member, $address] = $this->knownMember();
        [, $as] = $this->signedIn(person: $member);
        $hidden = $this->lists->subscribed(openToPublic: false);
        $imported = $this->lists->inSourceCharge();
        $this->lists->subscribedTo($imported, $this->app->make(ListSubscriptions::class)->address($address));
        $path = "/api/v1/people/{$member->public_id}/listSubscriptions/";

        $this->callOperationFromRead('PUT', $path.$hidden->public_id, ['subscribed' => true], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PUT', $path.$imported->public_id, ['subscribed' => false], $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $this->callOperationFromRead('PUT', $path.$imported->public_id, ['subscribed' => true], $as)->assertStatus(200)->assertJsonPath('changeable', false);
        $this->callOperationFromRead('PUT', $path.$this->unknownId()->value, ['subscribed' => true], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PUT', $path.$hidden->public_id, ['subscribed' => 'yes'], $as)->assertStatus(400);
        $this->callOperationFromRead('PUT', $path.$hidden->public_id, ['subscribed' => true, 'address' => 'x@example.org'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['address']]]);

        [$typed, $typedAs] = $this->signedIn(person: $this->people->person());
        $this->callOperation('GET', "/api/v1/people/{$typed->public_id}/listSubscriptions", headers: $typedAs)->assertStatus(200)
            ->assertJsonPath('addressKnown', false)->assertJsonPath('lists', []);
        $open = $this->lists->subscribed();
        $this->callOperationFromRead('PUT', "/api/v1/people/{$typed->public_id}/listSubscriptions/{$open->public_id}", ['subscribed' => true], $typedAs)
            ->assertStatus(422)->assertJsonPath('error.code', 'channelNeeded');
    }
}
