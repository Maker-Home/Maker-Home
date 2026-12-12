<?php

declare(strict_types=1);

namespace Tests\Feature\EventCategories;

use App\Contracts\Events\EventCategoryRepository;
use App\Enums\Catalogue\Permission;
use App\Models\EventCategories\EventCategory;
use App\Services\EventCategories\EventCategories;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\ApiTestCase;

/**
 * The operations on categories of event (docs/design.md EVT-29, OPS-9): anyone lists those not retired,
 * by name, each its id and name and nothing else, and every caller is answered the same; an admin who
 * manages them makes one, once for one idempotency key, renames it, retired or not, and retires it, a
 * second time answering as the first. A retired category is on no list and is still found by the parts of
 * events, by its id and by its row. Each operation refuses a field it does not declare.
 */
final class EventCategoryOperationsTest extends EventCategoriesTestCase
{
    public function test_a_category_is_made_once_for_one_key_audited_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->signedIn([Permission::EventsEventCategoryCreate, Permission::EventsEventCategoryDelete, Permission::EventsEventCategoryEdit]);
        $name = 'Category '.bin2hex(random_bytes(4));
        $headers = [...$as, 'Idempotency-Key' => 'category-'.$this->unknownId()->value];

        $response = $this->callOperationFromRead('POST', '/api/v1/eventCategories', ['name' => $name], $headers)->assertStatus(201);
        $again = $this->callOperationFromRead('POST', '/api/v1/eventCategories', ['name' => $name], $headers)->assertStatus(201);

        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'etag', 'name', 'retiredAt', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $this->assertSame($response->json(), $again->json(), 'A repeat is answered with the first answer.');
        $category = $this->stored(EventCategory::class)->where('name', $name)->sole();
        $this->assertSame($category->public_id, $response->json('id'));
        $entry = DB::table('audit_entries')->where('record_type', 'eventCategory')->where('record_public_id', $category->public_id)->sole();
        $this->assertSame(['created', $admin->public_id, 'createEventCategory'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
    }

    public function test_a_category_is_refused_without_a_key_without_a_name_and_with_a_field_it_does_not_take(): void
    {
        [, $as] = $this->signedIn([Permission::EventsEventCategoryCreate, Permission::EventsEventCategoryDelete, Permission::EventsEventCategoryEdit]);
        $name = 'Refused '.bin2hex(random_bytes(4));
        $send = fn (array $body): TestResponse => $this->callOperationFromRead('POST', '/api/v1/eventCategories', $body, [...$as, 'Idempotency-Key' => 'category-'.$this->unknownId()->value]);

        $this->callOperationFromRead('POST', '/api/v1/eventCategories', ['name' => $name], $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $send([])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $send(['name' => ''])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $send(['name' => $name, 'color' => 'red'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['color']]]);

        $this->assertSame(0, $this->stored(EventCategory::class)->where('name', $name)->count());
    }

    public function test_anyone_lists_the_categories_not_retired_by_name_with_their_id_name_and_count_of_coming_events_alone(): void
    {
        $later = $this->categories->category('Category zz');
        $earlier = $this->categories->category('Category aa');
        $retired = $this->categories->retiredCategory();

        $items = $this->listed();

        $ids = array_column($items, 'id');
        $this->assertContains($later->id, $ids);
        $this->assertNotContains($retired->id, $ids);
        $this->assertLessThan(array_search($later->id, $ids, true), array_search($earlier->id, $ids, true), 'The list is by name.');
        foreach ($items as $item) {
            $this->assertSame(['id', 'etag', 'name', 'comingEventCount'], array_keys($item));
        }
        $this->assertContains(['id' => $later->id, 'name' => $later->name, 'comingEventCount' => 0], ApiTestCase::withoutTags($items));
        $this->callOperation('GET', '/api/v1/eventCategories?sort=name')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
    }

    public function test_the_public_list_answers_the_same_with_and_without_a_token(): void
    {
        $this->categories->category();
        [, $member] = $this->signedIn();
        [, $admin] = $this->signedIn([Permission::EventsEventCategoryCreate, Permission::EventsEventCategoryDelete, Permission::EventsEventCategoryEdit]);
        [, $personal] = $this->signedInWithPersonalToken([]);

        $visitor = $this->listed();

        $this->assertSame($visitor, $this->listed($member));
        $this->assertSame($visitor, $this->listed($admin));
        $this->assertSame($visitor, $this->listed($personal));
        $signedIn = $this->callOperation('GET', '/api/v1/eventCategories?limit=1', headers: $member)->assertStatus(200);
        $this->assertSame('no-store', $signedIn->headers->get('Cache-Control'), 'An answer to a signed-in caller is not stored.');
    }

    public function test_a_category_is_renamed_retired_or_not_and_an_unknown_category_is_not_found(): void
    {
        [, $as] = $this->signedIn([Permission::EventsEventCategoryCreate, Permission::EventsEventCategoryDelete, Permission::EventsEventCategoryEdit]);
        $category = $this->categories->category();
        $retired = $this->categories->retiredCategory();

        $this->callOperationFromRead('PATCH', "/api/v1/eventCategories/{$category->id}", ['name' => 'Category renamed'], $as)->assertStatus(200)
            ->assertJsonPath('id', $category->id)->assertJsonPath('name', 'Category renamed')->assertJsonPath('retiredAt', null);
        $this->callOperationFromRead('PATCH', "/api/v1/eventCategories/{$retired->id}", ['name' => 'Retired renamed'], $as)->assertStatus(200)
            ->assertJsonPath('name', 'Retired renamed');
        $this->callOperationFromRead('PATCH', "/api/v1/eventCategories/{$category->id}", ['name' => 'Again', 'order' => 1], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['order']]]);
        $unknown = $this->unknownId()->value;
        $this->callOperationFromRead('PATCH', "/api/v1/eventCategories/{$unknown}", ['name' => 'Nothing'], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('DELETE', "/api/v1/eventCategories/{$unknown}", headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $book = $this->app->make(EventCategoryRepository::class);
        $this->assertSame('Category renamed', $book->find($category->id)?->name);
        $this->assertSame(['Retired renamed', true], [$book->find($retired->id)?->name, $book->find($retired->id)?->retired]);
    }

    public function test_retiring_twice_answers_as_the_first_and_the_book_still_answers_a_retired_category(): void
    {
        [, $as] = $this->signedIn([Permission::EventsEventCategoryCreate, Permission::EventsEventCategoryDelete, Permission::EventsEventCategoryEdit]);
        $category = $this->categories->category();
        $kept = $this->categories->category();

        $first = $this->callOperationFromRead('DELETE', "/api/v1/eventCategories/{$category->id}", headers: $as)->assertStatus(200);
        $this->travel(5)->minutes();
        $second = $this->callOperationFromRead('DELETE', "/api/v1/eventCategories/{$category->id}", headers: $as)->assertStatus(200);

        $this->assertNotNull($first->json('retiredAt'));
        $this->assertSame($first->json(), $second->json(), 'A second retiring answers as the first.');
        $book = $this->app->make(EventCategoryRepository::class);
        $this->assertInstanceOf(EventCategories::class, $book);
        $found = $book->find($category->id);
        $this->assertNotNull($found);
        $this->assertSame([$category->key, $category->id, $category->name, true], [$found->key, $found->id, $found->name, $found->retired]);
        $byKeys = $book->getByKeys([$category->key, $kept->key]);
        $this->assertSame([true, false], [$byKeys[$category->key]->retired, $byKeys[$kept->key]->retired]);
        $this->assertNull($book->find($this->unknownId()->value));
        $this->assertNotContains($category->id, array_column($this->listed(), 'id'));
    }

    public function test_categories_are_managed_only_by_an_admin_who_manages_them_with_a_full_token(): void
    {
        $category = $this->categories->category();
        [, $member] = $this->signedIn();
        $key = ['Idempotency-Key' => 'category-'.$this->unknownId()->value];
        $name = 'Not made '.bin2hex(random_bytes(4));

        $this->callOperationFromRead('POST', '/api/v1/eventCategories', ['name' => $name], [...$member, ...$key])->assertStatus(403)->assertJsonPath('error.permission', 'events.eventCategory.create');
        $this->callOperationFromRead('POST', '/api/v1/eventCategories', ['name' => $name], $key)->assertStatus(401);
        $this->callOperationFromRead('PATCH', "/api/v1/eventCategories/{$category->id}", ['name' => 'Changed'], $member)->assertStatus(403);
        $this->callOperationFromRead('DELETE', "/api/v1/eventCategories/{$category->id}", headers: $member)->assertStatus(403);

        $this->assertSame(0, $this->stored(EventCategory::class)->where('name', $name)->count());
        $stored = $this->stored(EventCategory::class)->whereKey($category->key)->firstOrFail();
        $this->assertSame([$category->name, null], [$stored->name, $stored->retired_at]);
    }
}
