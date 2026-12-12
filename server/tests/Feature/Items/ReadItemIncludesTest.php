<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Models\Items\Item;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The read of an extra item takes `include` (docs/design.md API-25, R577, R579, SVC-10, SVC-12): its numbered
 * units and the entries on its waitlist, each the first page of its own list under the item, which goes on from its
 * cursor; each given to a caller who holds its list's permission and left out of everything for anyone else; a
 * call without `include` carries none of the three fields; and an answer with them is not stored.
 */
final class ReadItemIncludesTest extends ItemWaitlistsTestCase
{
    /** The item's includes, as a caller names them. */
    private const string ALL = 'units,waitlistEntries';

    public function test_an_admin_is_given_each_include_as_its_lists_first_page_and_a_call_without_include_carries_none_of_the_three_fields(): void
    {
        $item = $this->waited();
        [, $admin] = $this->signedIn([Permission::MembersItemUnitView, Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);

        $plain = $this->read($item, $admin)->assertStatus(200);
        $response = $this->read($item, $admin, self::ALL)->assertStatus(200);

        $this->assertSame(['units', 'waitlistEntries'], $response->json('includable'));
        $this->assertSame([], $response->json('includeWaiting'));
        foreach (['units' => 50, 'waitlistEntries' => 200] as $list => $size) {
            $page = $this->callOperation('GET', '/api/v1/items/'.$item->public_id.'/'.$list.'?returnTotalSize=true&limit='.$size, headers: $admin)->assertStatus(200);
            $this->assertNotSame([], (array) $page->json('items'));
            $this->assertSame([$page->json('items'), $page->json('nextCursor'), $page->json('totalSize')], [$response->json('included.'.$list.'.items'), $response->json('included.'.$list.'.nextCursor'), $response->json('included.'.$list.'.totalSize')], "{$list} is its list's first page, with its total.");
        }
        foreach (['included', 'includable', 'includeWaiting'] as $field) {
            $this->assertArrayNotHasKey($field, (array) $plain->json(), "The read without include carries no {$field}.");
        }
        $this->assertSame((array) $plain->json(), array_diff_key((array) $response->json(), array_flip(['included', 'includable', 'includeWaiting'])), 'The item is the same with includes.');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_each_include_is_given_by_its_own_permission_and_a_member_and_a_visitor_are_offered_none(): void
    {
        $item = $this->waited();
        [, $units] = $this->signedIn([Permission::MembersItemUnitView]);
        [, $member] = $this->signedIn();

        $unitsOnly = $this->read($item, $units, self::ALL)->assertStatus(200);
        $this->assertSame(['units'], $unitsOnly->json('includable'));
        $this->assertSame(['units'], array_keys((array) $unitsOnly->json('included')));
        foreach (['member' => $member, 'visitor' => []] as $who => $headers) {
            $response = $this->read($item, $headers, self::ALL)->assertStatus(200);
            $this->assertSame([[], [], []], [$response->json('includable'), (array) $response->json('included'), $response->json('includeWaiting')], "A {$who} is offered none.");
        }
    }

    public function test_a_name_the_item_does_not_declare_is_malformed(): void
    {
        $this->read($this->waited(), [], 'messages')->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['include']]]);
    }

    /**
     * An item offered with one numbered unit, held, and two people waiting for one.
     */
    private function waited(): Item
    {
        $item = $this->fullItem();
        $this->joined($item, $this->member());
        $this->joined($item, $this->member());

        return $item;
    }

    /**
     * Read an item, with `include` where it is given.
     *
     * @param  Item  $item  The item.
     * @param  array<string, string>  $headers  Who calls; none for a visitor.
     * @param  ?string  $include  What `include` sends; null sends none.
     * @return TestResponse<Response>
     */
    private function read(Item $item, array $headers, ?string $include = null): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/items/'.$item->public_id.($include === null ? '' : '?include='.$include), headers: $headers);
    }
}
