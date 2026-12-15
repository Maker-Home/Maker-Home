<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Permission;
use App\Models\Items\Item;
use App\Services\Items\Items;
use App\Support\Items\ItemChange;
use Database\Fixtures\ItemFixture;

/**
 * The Store items a program lists for every session of it (docs/design.md EVT-45, SVC-13): a program's list is
 * set whole and answered in its order, a session answers its program's and is refused one of its own, and
 * listItems kept to a program answers the items listed in that order, one the Store does not show among them,
 * to anyone, as an item's place in it does (readItemNeighbors).
 */
final class ListedItemsTest extends SessionsTestCase
{
    public function test_a_program_lists_items_that_its_class_answers_and_a_class_is_refused_a_list_of_its_own(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        [, $sessions] = $this->admin();
        [$blades, $kit] = [$this->item(), $this->item(shown: false)];
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $session = $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['programId' => $program->id]);

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['itemIds' => [$kit->public_id, $blades->public_id]], $as)->assertStatus(200)
            ->assertJsonPath('itemIds', [$kit->public_id, $blades->public_id]);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['itemIds' => [$this->unknownId()->value]], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['itemIds.0']]]);

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonPath('itemIds', [$kit->public_id, $blades->public_id]);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['itemIds' => [$blades->public_id]], $sessions)->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['itemIds' => [$blades->public_id]], $as)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonPath('itemIds', [$blades->public_id]);
    }

    public function test_the_store_kept_to_a_program_answers_its_items_in_order_those_not_shown_among_them_and_an_item_s_place_follows_it(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramEdit, Permission::EventsProgramView]);
        [$first, $hidden, $last, $unlisted] = [$this->item(), $this->item(shown: false), $this->item(), $this->item()];
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['itemIds' => [$last->public_id, $hidden->public_id, $first->public_id]], $as)->assertStatus(200);
        $ids = fn (string $path): array => array_column((array) $this->callOperation('GET', $path)->assertStatus(200)->json('items'), 'id');

        $this->assertNotContains($hidden->public_id, $ids('/api/v1/items?limit=200'), 'The Store leaves out an item it does not show.');
        $this->assertSame([$last->public_id, $hidden->public_id, $first->public_id], $ids('/api/v1/items?programId='.$program->id), 'In the order the program lists them, the one not shown among them.');
        $this->assertSame([$hidden->public_id], $ids('/api/v1/items?limit=1&programId='.$program->id.'&cursor='.$this->callOperation('GET', '/api/v1/items?limit=1&programId='.$program->id)->json('nextCursor')));
        $this->callOperation('GET', '/api/v1/items/'.$hidden->public_id.'/neighbors?programId='.$program->id)->assertStatus(200)
            ->assertJsonPath('previous.id', $last->public_id)->assertJsonPath('next.id', $first->public_id)->assertJsonPath('place', 2)->assertJsonPath('totalSize', 3)->assertJsonPath('inList', true);
        $this->callOperation('GET', '/api/v1/items/'.$unlisted->public_id.'/neighbors?programId='.$program->id)->assertStatus(200)
            ->assertJsonPath('place', null)->assertJsonPath('inList', false);
    }

    /**
     * An item sold once, made by the items part, and taken out of the Store where asked.
     *
     * @param  bool  $shown  Whether the Store shows it.
     */
    private function item(bool $shown = true): Item
    {
        $item = $this->app->make(ItemFixture::class)->soldOnce();
        if (! $shown) {
            $this->app->make(Items::class)->change($item, new ItemChange(shownInStore: false));
        }

        return $item;
    }
}
