<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;

/**
 * Whether the Store shows an item (docs/design.md SVC-13): an item is shown unless it is made or changed
 * not to be; one not shown is left out of the Store's list to anyone who may not manage items, is still
 * read by its own id, and is listed whole to an admin who manages items.
 */
final class ItemShownInStoreTest extends ItemsTestCase
{
    public function test_an_item_not_shown_is_left_out_of_the_store_and_still_read_by_its_id(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        [, $member] = $this->signedIn();
        $body = ['name' => 'Spare blade', 'prices' => [['term' => 'once', 'price' => 800]], 'numbered' => false, 'takenBy' => 'anyone', 'gracePeriodSeconds' => 0];

        $this->callOperation('POST', '/api/v1/items', $body, $admin)->assertStatus(201)->assertJsonPath('shownInStore', true);
        $id = (string) $this->callOperation('POST', '/api/v1/items', [...$body, 'shownInStore' => false], $admin)->assertStatus(201)->assertJsonPath('shownInStore', false)->json('id');

        foreach ([[], $member] as $as) {
            $this->assertNotContains($id, $this->listed($as));
            $this->callOperation('GET', '/api/v1/items/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('shownInStore', false);
        }
        $this->assertContains($id, $this->listed($admin));

        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$id, ['shownInStore' => true], $admin)->assertStatus(200)->assertJsonPath('shownInStore', true);
        $this->assertContains($id, $this->listed($member));
    }

    /**
     * The ids the Store's list gives a caller, every page of it, since the run's other items come first.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<mixed>
     */
    private function listed(array $as): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/items?limit=200'.($cursor === null ? '' : '&cursor='.rawurlencode($cursor)), headers: $as)->assertStatus(200);
            array_push($ids, ...collect((array) $page->json('items'))->pluck('id')->all());
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }
}
