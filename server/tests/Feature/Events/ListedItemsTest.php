<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Models\Items\Item;
use App\Services\Items\Items;
use App\Support\Items\ItemChange;
use Database\Fixtures\ItemFixture;

/**
 * The Store items a course and a general event list (docs/design.md EVT-45, SVC-13): a course's list is
 * set whole and answered in its order, a class answers its course's and is refused one of its own, a
 * general event takes its own when it is made and changed, and listItems kept to a course or to an event
 * answers the items listed in that order, one the Store does not show among them, to anyone, as an item's place
 * in it does (readItemNeighbors).
 */
final class ListedItemsTest extends EventsTestCase
{
    public function test_a_course_lists_items_that_its_class_answers_and_a_class_is_refused_a_list_of_its_own(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        [, $events] = $this->admin();
        [$blades, $kit] = [$this->item(), $this->item(shown: false)];
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $class = $this->events->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['courseId' => $course->id]);

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['itemIds' => [$kit->public_id, $blades->public_id]], $as)->assertStatus(200)
            ->assertJsonPath('itemIds', [$kit->public_id, $blades->public_id]);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['itemIds' => [$this->unknownId()->value]], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['itemIds.0']]]);

        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertStatus(200)->assertJsonPath('itemIds', [$kit->public_id, $blades->public_id]);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$class->public_id, ['itemIds' => [$blades->public_id]], $events)->assertStatus(422)
            ->assertJsonPath('error.code', 'setOnTheCourse')->assertJsonStructure(['error' => ['fields' => ['itemIds']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['itemIds' => [$blades->public_id]], $as)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertStatus(200)->assertJsonPath('itemIds', [$blades->public_id]);
    }

    public function test_a_general_event_lists_its_own_items_when_it_is_made_and_changed(): void
    {
        [, $as] = $this->admin();
        [$tool, $spare] = [$this->item(), $this->item(shown: false)];

        $made = $this->callOperationFromRead('POST', '/api/v1/events', [...$this->timesBody(),
            'title' => 'Open build night',
            'categoryIds' => [$this->ground->category()->id],
            'itemIds' => [$spare->public_id, $tool->public_id],
        ], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('itemIds', [$spare->public_id, $tool->public_id]);
        $id = (string) $made->json('id');

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$id, ['itemIds' => [$tool->public_id]], $as)->assertStatus(200)->assertJsonPath('itemIds', [$tool->public_id]);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$id, ['title' => 'Open build night again'], $as)->assertStatus(200)->assertJsonPath('itemIds', [$tool->public_id]);
    }

    public function test_the_store_kept_to_a_course_or_an_event_answers_its_items_in_order_those_not_shown_among_them(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseEdit, Permission::EventsCourseView]);
        [, $events] = $this->admin();
        [$shown, $hidden] = [$this->item(), $this->item(shown: false)];
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $class = $this->events->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['courseId' => $course->id]);
        $general = $this->events->event('A meetup', [$this->ground->category()], self::elsewhere(), $this->at(6), publish: false);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['itemIds' => [$hidden->public_id, $shown->public_id]], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$general->public_id, ['itemIds' => [$hidden->public_id]], $events)->assertStatus(200);

        $this->assertNotContains($hidden->public_id, $this->ids('/api/v1/items?limit=200'), 'The Store leaves out an item it does not show.');
        $this->assertSame([$hidden->public_id, $shown->public_id], $this->ids('/api/v1/items?courseId='.$course->id));
        $this->assertSame([$hidden->public_id, $shown->public_id], $this->ids('/api/v1/items?eventId='.$class->public_id), 'A class answers its course\'s.');
        $this->assertSame([$hidden->public_id], $this->ids('/api/v1/items?eventId='.$general->public_id));
        $this->assertSame([$shown->public_id], $this->ids('/api/v1/items?limit=1&courseId='.$course->id.'&cursor='.$this->callOperation('GET', '/api/v1/items?limit=1&courseId='.$course->id)->json('nextCursor')));
        $this->assertSame([], $this->ids('/api/v1/items?courseId='.$this->unknownId()->value));
        $this->callOperation('GET', '/api/v1/items?courseId='.$course->id.'&eventId='.$general->public_id)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['eventId']]]);
    }

    public function test_an_items_place_in_the_store_kept_to_a_course_or_an_event_follows_the_order_it_lists_them(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseEdit, Permission::EventsCourseView]);
        [, $events] = $this->admin();
        [$first, $hidden, $last, $unlisted] = [$this->item(), $this->item(shown: false), $this->item(), $this->item()];
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $general = $this->events->event('A meetup', [$this->ground->category()], self::elsewhere(), $this->at(6), publish: false);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['itemIds' => [$last->public_id, $hidden->public_id, $first->public_id]], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$general->public_id, ['itemIds' => [$hidden->public_id, $first->public_id]], $events)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/items/'.$hidden->public_id.'/neighbors?courseId='.$course->id)->assertStatus(200)
            ->assertJsonPath('previous.id', $last->public_id)->assertJsonPath('next.id', $first->public_id)->assertJsonPath('previous.name', $last->name)
            ->assertJsonPath('place', 2)->assertJsonPath('totalSize', 3)->assertJsonPath('inList', true);
        $this->callOperation('GET', '/api/v1/items/'.$first->public_id.'/neighbors?eventId='.$general->public_id)->assertStatus(200)
            ->assertJsonPath('previous.id', $hidden->public_id)->assertJsonPath('next', null)->assertJsonPath('place', 2)->assertJsonPath('totalSize', 2);
        $this->callOperation('GET', '/api/v1/items/'.$unlisted->public_id.'/neighbors?courseId='.$course->id)->assertStatus(200)
            ->assertJsonPath('previous', null)->assertJsonPath('next', null)->assertJsonPath('place', null)->assertJsonPath('totalSize', 3)->assertJsonPath('inList', false);
        $this->callOperation('GET', '/api/v1/items/'.$first->public_id.'/neighbors?courseId='.$course->id.'&eventId='.$general->public_id)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['eventId']]]);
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

    /**
     * The ids of the items a list answers a visitor, in order.
     *
     * @param  string  $uri  The list's address.
     * @return list<string>
     */
    private function ids(string $uri): array
    {
        return array_values(array_map(strval(...), collect((array) $this->callOperation('GET', $uri)->assertStatus(200)->json('items'))->pluck('id')->all()));
    }
}
