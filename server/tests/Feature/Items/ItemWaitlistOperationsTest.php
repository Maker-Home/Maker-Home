<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Models\Items\ItemWaitlistEntry;

/**
 * The operations of the waitlists of extra items (docs/design.md SVC-10): joinItemWaitlist answers
 * the entry it made, or the one that stands, and refuses as joining does; a person's entries and a
 * item's are listed, the item's for admins with the offers each let run out; an entry is read and
 * left; and each answers another person's entry or person as one that does not exist, refuses a field it
 * does not declare and marks its answer not to be stored.
 */
final class ItemWaitlistOperationsTest extends ItemWaitlistsTestCase
{
    public function test_a_member_joins_a_full_item_once_and_reads_where_they_stand(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $item = $this->fullItem();
        $path = '/api/v1/people/'.$member->public_id.'/itemWaitlistEntries';

        $joined = $this->callOperation('POST', $path, ['itemId' => $item->public_id], $as)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('item.id', $item->public_id)->assertJsonPath('person.id', $member->public_id)->assertJsonPath('state', 'waiting')
            ->assertJsonPath('position', 1)->assertJsonPath('offerExpiresAt', null)->assertJsonPath('endedAt', null)->assertJsonPath('recurringItemId', null)->assertJsonPath('offersMissed', null);
        $this->callOperation('POST', $path, ['itemId' => $item->public_id], $as)->assertStatus(201)->assertJsonPath('id', $joined->json('id'));

        $this->assertSame(1, $this->stored(ItemWaitlistEntry::class)->where('person_id', $member->id)->count());
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('items.0.id', $joined->json('id'))->assertJsonPath('nextCursor', null);
        $this->callOperation('GET', '/api/v1/itemWaitlistEntries/'.$joined->json('id'), headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('position', 1);
        $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->assertJsonPath('waitlistLength', 1)->assertJsonPath('freeUnits', 0);
    }

    public function test_joining_is_refused_as_the_waitlist_says(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $open = $this->items->item();
        $this->items->unit($open);
        $plain = $this->items->item(numbered: false);
        $path = '/api/v1/people/'.$member->public_id.'/itemWaitlistEntries';

        $this->callOperation('POST', $path, ['itemId' => $open->public_id], $as)->assertStatus(409)->assertJsonPath('error.code', 'itemNotFull');
        $this->callOperation('POST', $path, ['itemId' => $plain->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'itemNotNumbered');
        $this->callOperation('POST', $path, ['itemId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')
            ->assertJsonStructure(['error' => ['fields' => ['itemId']]]);
        $this->callOperation('POST', $path, ['itemId' => $open->public_id, 'unitId' => 'x'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['unitId']]]);
        $this->callOperation('POST', $path, [], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['itemId']]]);
        $this->assertSame(0, $this->stored(ItemWaitlistEntry::class)->where('person_id', $member->id)->count());
    }

    public function test_another_person_and_their_entry_are_answered_as_ones_that_do_not_exist(): void
    {
        $member = $this->member();
        $item = $this->fullItem();
        $entry = $this->joined($item, $member);
        [, $other] = $this->signedIn();

        $notFound = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/itemWaitlistEntries', ['itemId' => $item->public_id], $other)->assertStatus(404);
        $this->assertSame($notFound->getContent(), $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/itemWaitlistEntries', ['itemId' => $item->public_id], $other)->assertStatus(404)->getContent());
        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/itemWaitlistEntries', headers: $other)->assertStatus(404);
        $read = $this->callOperation('GET', '/api/v1/itemWaitlistEntries/'.$entry->public_id, headers: $other)->assertStatus(404);
        $this->assertSame($read->getContent(), $this->callOperation('GET', '/api/v1/itemWaitlistEntries/'.$this->unknownId()->value, headers: $other)->assertStatus(404)->getContent());
        $this->callOperationFromRead('DELETE', '/api/v1/itemWaitlistEntries/'.$entry->public_id, headers: $other)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/waitlistEntries', headers: $other)->assertStatus(403);

        $this->assertNull($this->fresh($entry)->ended_at);
    }

    public function test_the_payer_joins_and_leaves_for_the_person_they_pay_for(): void
    {
        $family = $this->fixture->family();
        [, $asPayer] = $this->signedIn(person: $family['payer']);
        $item = $this->fullItem();

        $joined = $this->callOperation('POST', '/api/v1/people/'.$family['adult']->public_id.'/itemWaitlistEntries', ['itemId' => $item->public_id], $asPayer)
            ->assertStatus(201)->assertJsonPath('person.id', $family['adult']->public_id);
        $this->callOperationFromRead('DELETE', '/api/v1/itemWaitlistEntries/'.$joined->json('id'), headers: $asPayer)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('state', 'left')->assertJsonPath('position', null);
        $this->callOperationFromRead('DELETE', '/api/v1/itemWaitlistEntries/'.$joined->json('id'), headers: $asPayer)->assertStatus(200)->assertJsonPath('state', 'left');
    }

    public function test_an_admin_lists_an_item_s_waitlist_in_line_order_with_the_offers_missed(): void
    {
        $item = $this->fullItem();
        $first = $this->joined($item, $this->member());
        $second = $this->joined($item, $this->member());
        $this->items->unit($item);
        [, $admin] = $this->signedIn([Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $path = '/api/v1/items/'.$item->public_id.'/waitlistEntries';

        $this->callOperation('GET', $path, headers: $admin)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('items.0.id', $first->public_id)->assertJsonPath('items.0.state', 'offered')->assertJsonPath('items.0.offersMissed', 0)
            ->assertJsonPath('items.1.id', $second->public_id)->assertJsonPath('items.1.state', 'waiting')->assertJsonPath('items.1.position', 2);
        $this->callOperation('GET', $path.'?state=waiting', headers: $admin)->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $second->public_id);
        $this->callOperation('GET', $path.'?state=nothing', headers: $admin)->assertStatus(400);
        $this->callOperation('GET', $path.'?sort=name', headers: $admin)->assertStatus(400);

        $this->callOperationFromRead('DELETE', '/api/v1/itemWaitlistEntries/'.$first->public_id, headers: $admin)->assertStatus(404);
        [, $editor] = $this->signedIn([Permission::MembersItemWaitlistEntryDelete, Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $this->callOperationFromRead('DELETE', '/api/v1/itemWaitlistEntries/'.$first->public_id, headers: $editor)->assertStatus(200)->assertJsonPath('state', 'left')->assertJsonPath('offersMissed', 0);
        $this->assertNotNull($this->fresh($second)->offer_expires_at, 'The unit the admin removed it from passes on.');
    }

    public function test_a_personal_token_reads_its_own_entries_and_leaves_one_as_its_person_may(): void
    {
        $member = $this->member();
        $item = $this->fullItem();
        $entry = $this->joined($item, $member);
        [, $token] = $this->signedInWithPersonalToken(person: $member);

        $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/itemWaitlistEntries', headers: $token)->assertStatus(200)->assertJsonPath('items.0.id', $entry->public_id);
        $this->callOperation('GET', '/api/v1/itemWaitlistEntries/'.$entry->public_id, headers: $token)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/itemWaitlistEntries/'.$entry->public_id, headers: $token)->assertSuccessful();
        $this->assertNotNull($this->fresh($entry)->ended_at);
    }
}
