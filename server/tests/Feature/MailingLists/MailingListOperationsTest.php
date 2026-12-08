<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\HoldingLimitRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * The admins' operations on mailing lists (docs/design.md MSG-3, MIG-25, SEC-10): a list is made once under
 * one key, with its set checked; read with its size now and who is in charge of it; a list in the import
 * source's charge is read-only here until it is taken into this system's charge, once and for good, and
 * never handed back; a retired list is changed no more; its members show a person only to a caller who
 * may be given that person; and the sets a computed list may be are listed.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class MailingListOperationsTest extends MailingListsTestCase
{
    public function test_a_list_is_made_once_under_one_key_and_answered_as_declared(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesMailingListCreate, Permission::MessagesMailingListEdit, Permission::MessagesMailingListView]);
        $body = ['name' => 'Newsletter '.$this->unknownId()->value, 'type' => 'subscribed', 'openToPublic' => true];
        $headers = [...$as, 'Idempotency-Key' => 'list-'.$this->unknownId()->value];

        $this->callOperation('POST', '/api/v1/mailingLists', $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $first = $this->callOperation('POST', '/api/v1/mailingLists', $body, $headers)->assertStatus(201);
        $second = $this->callOperation('POST', '/api/v1/mailingLists', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(['id', 'etag', 'name', 'description', 'takesSignUps', 'type', 'openToPublic', 'inCharge', 'size', 'createdAt'], array_keys((array) $first->json()), 'A set and a retirement a list does not have are left out.');
        $first->assertJsonPath('inCharge', 'system')->assertJsonPath('size', 0)->assertJsonPath('description', '')->assertJsonPath('takesSignUps', true);
        $this->assertSame(1, DB::table('mailing_lists')->where('name', $body['name'])->count());
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
    }

    public function test_a_computed_list_names_a_set_on_record_and_only_its_own_fields(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesMailingListCreate, Permission::MessagesMailingListEdit]);
        $plan = $this->fixture->plan();
        $made = fn (array $body): TestResponse => $this->callOperation('POST', '/api/v1/mailingLists', $body, [...$as, 'Idempotency-Key' => 'list-'.$this->unknownId()->value]);
        $before = DB::table('mailing_lists')->count();

        $made(['name' => 'Members', 'type' => 'computed'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['peopleSet']]]);
        $made(['name' => 'Members', 'type' => 'subscribed', 'peopleSet' => ['set' => 'goodStanding']])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['peopleSet']]]);
        $made(['name' => 'Members', 'type' => 'computed', 'peopleSet' => ['set' => 'onPlan']])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['peopleSet']]]);
        $made(['name' => 'Members', 'type' => 'computed', 'peopleSet' => ['set' => 'goodStanding'], 'openToPublic' => true])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['openToPublic']]]);
        $made(['name' => 'Members', 'type' => 'computed', 'peopleSet' => ['set' => 'onPlan', 'recordId' => $this->unknownId()->value]])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $made(['name' => 'Members', 'type' => 'computed', 'size' => 3, 'peopleSet' => ['set' => 'goodStanding']])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['size']]]);
        $made(['name' => "Bell \x07", 'type' => 'subscribed'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        // The people registered for a class of a document's course are a document's audience alone.
        $made(['name' => 'Registered', 'type' => 'computed', 'peopleSet' => ['set' => 'courseRegistrants']])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['peopleSet.set']]]);
        $this->assertSame($before, DB::table('mailing_lists')->count());

        $made(['name' => 'On the plan', 'type' => 'computed', 'peopleSet' => ['set' => 'onPlan', 'recordId' => $plan->public_id]])->assertStatus(201)
            ->assertJsonPath('peopleSet', ['set' => 'onPlan', 'record' => ['id' => $plan->public_id, 'name' => $plan->name]])->assertJsonPath('type', 'computed');
    }

    #[Group('slow')]
    public function test_a_list_shows_its_size_now_and_its_read_needs_its_permission(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesMailingListView]);
        [, $nobody] = $this->signedIn();
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $this->lists->subscribedTo($list);

        $this->callOperation('GET', '/api/v1/mailingLists/'.$list->public_id, headers: $as)->assertStatus(200)->assertJsonPath('size', 2)->assertJsonPath('id', $list->public_id);
        $this->assertContains($list->public_id, array_column((array) $this->callOperation('GET', '/api/v1/mailingLists?limit=200', headers: $as)->assertStatus(200)->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/mailingLists/'.$this->unknownId()->value, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/mailingLists/'.$list->public_id, headers: $nobody)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/mailingLists/'.$list->public_id)->assertStatus(401);
    }

    public function test_a_list_taken_into_this_system_s_charge_is_not_handed_back(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesMailingListCreate, Permission::MessagesMailingListEdit]);
        $imported = $this->lists->inSourceCharge();
        $path = '/api/v1/mailingLists/'.$imported->public_id;

        $this->callOperationFromRead('PATCH', $path, ['name' => 'Renamed'], $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $this->callOperationFromRead('PATCH', $path, ['inCharge' => 'system', 'name' => 'Renamed'], $as)->assertStatus(200)
            ->assertJsonPath('inCharge', 'system')->assertJsonPath('name', 'Renamed');
        $this->callOperationFromRead('PATCH', $path, ['inCharge' => 'source'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['inCharge']]]);

        $this->assertSame('system', DB::table('mailing_lists')->where('id', $imported->id)->value('in_charge'));
        $this->callOperationFromRead('PATCH', $path, [], $as)->assertStatus(400);
    }

    public function test_a_retired_list_is_changed_no_more_and_not_brought_back(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesMailingListCreate, Permission::MessagesMailingListEdit]);
        $list = $this->lists->subscribed();
        $path = '/api/v1/mailingLists/'.$list->public_id;

        $this->callOperationFromRead('PATCH', $path, ['retired' => false], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['retired']]]);
        $this->callOperationFromRead('PATCH', $path, ['name' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->callOperationFromRead('PATCH', $path, ['retired' => true], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', $path, ['description' => 'Later'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['retired']]]);
        $this->assertNotNull(DB::table('mailing_lists')->where('id', $list->id)->value('retired_at'));
        $this->assertNotContains($list->public_id, array_column((array) $this->callOperation('GET', '/api/v1/mailingLists?limit=200')->json('items'), 'id'));
    }

    #[Group('slow')]
    public function test_a_list_s_members_name_each_person_to_a_caller_who_may_view_its_members(): void
    {
        [$member, $address] = $this->knownMember();
        $list = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $subscribedList = $this->lists->subscribed();
        $subscribed = $this->lists->subscribedTo($subscribedList);
        [, $seesPeople] = $this->signedIn([Permission::MessagesMailingListMemberView, Permission::MembersPersonView]);
        [, $viewsMembers] = $this->signedIn([Permission::MessagesMailingListMemberView]);

        $all = $this->members($list->public_id, $seesPeople);
        $this->assertSame($member->public_id, $all[$address] ?? null);
        $named = ['address' => $address, 'person' => ['id' => $member->public_id, 'name' => $member->display_name]];
        $this->assertContains($named, ApiTestCase::withoutTags($this->items($list->public_id, $seesPeople)));
        $this->assertContains($named, ApiTestCase::withoutTags($this->items($list->public_id, $viewsMembers)), 'The permission to view a list\'s members gives each member, named by a reference.');
        $this->assertSame($all, $this->members($list->public_id, $viewsMembers));
        $this->assertCount(count($all), $this->walkedWithTotal('/api/v1/mailingLists/'.$list->public_id.'/members', $viewsMembers, 2));
        $this->assertCount(count($all), $this->walkedWithTotal('/api/v1/mailingLists/'.$list->public_id.'/members', $seesPeople, 2));
        $this->assertSame([$subscribed->address => null], $this->members($subscribedList->public_id, $viewsMembers), 'A subscription names no person.');
        [, $viewer] = $this->signedIn([Permission::MessagesMailingListView]);
        $this->callOperation('GET', '/api/v1/mailingLists/'.$list->public_id.'/members', headers: $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_the_members_are_paged_by_address(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesMailingListMemberView]);
        $list = $this->lists->subscribed();
        $addresses = [];
        foreach (range(1, 3) as $count) {
            $addresses[] = $this->lists->subscribedTo($list)->address;
        }
        sort($addresses);

        $first = $this->callOperation('GET', "/api/v1/mailingLists/{$list->public_id}/members?limit=2", headers: $as)->assertStatus(200);
        $second = $this->callOperation('GET', "/api/v1/mailingLists/{$list->public_id}/members?limit=2&cursor=".urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);

        $this->assertSame($addresses, [...array_column((array) $first->json('items'), 'address'), ...array_column((array) $second->json('items'), 'address')]);
        $this->assertNull($second->json('nextCursor'));
        $this->callOperation('GET', "/api/v1/mailingLists/{$list->public_id}/members?cursor=made-up", headers: $as)->assertStatus(400);
    }

    public function test_the_sets_a_computed_list_may_be_are_listed_under_a_permission_of_their_own(): void
    {
        [, $listsOnly] = $this->signedIn([Permission::MessagesMailingListView]);
        $this->callOperation('GET', '/api/v1/peopleSets', headers: $listsOnly)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        [, $as] = $this->signedIn([Permission::MessagesPeopleSetView]);

        $sets = $this->callOperation('GET', '/api/v1/peopleSets', headers: $as)->assertStatus(200)->json('items');

        $listed = [];
        foreach (PeopleSetKey::cases() as $key) {
            if ($key !== PeopleSetKey::CourseRegistrants && $key !== PeopleSetKey::EventMembers) {
                $listed[] = $key->value;
            }
        }
        $this->assertSame($listed, array_column((array) $sets, 'set'), 'Every set but a document\'s alone and the one events alone follow.');
        $this->assertSame(['set' => 'onPlan', 'recordType' => 'plan', 'words' => 'members on one plan'], ApiTestCase::withoutTags(((array) $sets)[2]));
    }

    public function test_a_holding_can_be_limited_to_a_list_that_is_there(): void
    {
        $list = $this->lists->subscribed();
        $records = $this->app->make(HoldingLimitRecords::class);

        $this->assertTrue($records->exists(new HoldingLimit(HoldingLimitType::MailingList, $list->public_id)));
        $this->assertFalse($records->exists(new HoldingLimit(HoldingLimitType::MailingList, $this->unknownId()->value)));
        $this->assertTrue($list->isUnderLimits([new HoldingLimit(HoldingLimitType::MailingList, $list->public_id)]));
        $this->assertFalse($list->isUnderLimits([new HoldingLimit(HoldingLimitType::MailingList, $this->lists->subscribed()->public_id)]));
    }

    /**
     * The members of a list a caller is given, as answered.
     *
     * @param  string  $listId  The list's public id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<array<string, mixed>>
     */
    private function items(string $listId, array $as): array
    {
        return array_values((array) $this->callOperation('GET', "/api/v1/mailingLists/{$listId}/members?limit=200", headers: $as)->assertStatus(200)->json('items'));
    }

    /**
     * The members of a list a caller is given, by address, each with the person's id or null.
     *
     * @param  string  $listId  The list's public id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, ?string>
     */
    private function members(string $listId, array $as): array
    {
        $members = [];
        foreach ($this->items($listId, $as) as $item) {
            $person = $item['person'];
            $members[(string) $item['address']] = is_array($person) ? (string) $person['id'] : null;
        }

        return $members;
    }
}
