<?php

declare(strict_types=1);

namespace Tests\Feature\Rooms;

use App\Contracts\EventGround\RoomBook;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Rooms\Room;
use App\Services\Rooms\Rooms;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * The operations on rooms (docs/design.md EVT-25, OPS-9): an admin who may view rooms lists those not
 * retired, by name; an admin who manages them makes one, once for one idempotency key, renames it,
 * retired or not, and retires it, a second time answering as the first. A retired room is on no list and
 * is still found by the parts of events, by its id and by its row. Each operation refuses a field it does
 * not declare, and a room states no capacity.
 */
final class RoomOperationsTest extends RoomsTestCase
{
    public function test_a_room_is_made_once_for_one_key_audited_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->signedIn([Permission::EventsRoomManage]);
        $name = 'Room '.bin2hex(random_bytes(4));
        $headers = [...$as, 'Idempotency-Key' => 'room-'.$this->unknownId()->value];

        $response = $this->callOperation('POST', '/api/v1/rooms', ['name' => $name], $headers)->assertStatus(201);
        $again = $this->callOperation('POST', '/api/v1/rooms', ['name' => $name], $headers)->assertStatus(201);

        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'name', 'retiredAt', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $this->assertSame([$name, null], [$response->json('name'), $response->json('retiredAt')]);
        $this->assertSame($response->json(), $again->json(), 'A repeat is answered with the first answer.');
        $room = $this->stored(Room::class)->where('name', $name)->sole();
        $this->assertSame($room->public_id, $response->json('id'));
        $entry = DB::table('audit_entries')->where('record_kind', 'room')->where('record_public_id', $room->public_id)->sole();
        $this->assertSame(['created', $admin->public_id, 'createRoom'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
    }

    public function test_a_room_is_refused_without_a_key_without_a_name_and_with_a_field_it_does_not_take(): void
    {
        [, $as] = $this->signedIn([Permission::EventsRoomManage]);
        $name = 'Refused '.bin2hex(random_bytes(4));
        $send = fn (array $body): TestResponse => $this->callOperation('POST', '/api/v1/rooms', $body, [...$as, 'Idempotency-Key' => 'room-'.$this->unknownId()->value]);

        $this->callOperation('POST', '/api/v1/rooms', ['name' => $name], $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $send([])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $send(['name' => ''])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $send(['name' => str_repeat('x', 201)])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $send(['name' => $name, 'capacity' => 12])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['capacity']]]);

        $this->assertSame(0, $this->stored(Room::class)->where('name', $name)->count());
    }

    public function test_the_list_holds_the_rooms_not_retired_by_name_and_a_retired_room_is_on_none(): void
    {
        [, $as] = $this->signedIn([Permission::EventsRoomView]);
        $later = $this->rooms->room('Room zz');
        $earlier = $this->rooms->room('Room aa');
        $retired = $this->rooms->retiredRoom();

        $ids = $this->listedIds($as);

        $this->assertContains($later->id, $ids);
        $this->assertNotContains($retired->id, $ids);
        $this->assertLessThan(array_search($later->id, $ids, true), array_search($earlier->id, $ids, true), 'The list is by name.');
        $first = $this->callOperation('GET', '/api/v1/rooms?limit=1', headers: $as)->assertStatus(200);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $this->assertCount(1, (array) $first->json('items'));
        $this->callOperation('GET', '/api/v1/rooms?sort=name', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
    }

    public function test_a_room_is_renamed_retired_or_not_and_an_unknown_room_is_not_found(): void
    {
        [, $as] = $this->signedIn([Permission::EventsRoomManage]);
        $room = $this->rooms->room();
        $retired = $this->rooms->retiredRoom();

        $this->callOperation('PATCH', "/api/v1/rooms/{$room->id}", ['name' => 'Room renamed'], $as)->assertStatus(200)
            ->assertJsonPath('id', $room->id)->assertJsonPath('name', 'Room renamed')->assertJsonPath('retiredAt', null);
        $this->callOperation('PATCH', "/api/v1/rooms/{$retired->id}", ['name' => 'Retired renamed'], $as)->assertStatus(200)
            ->assertJsonPath('name', 'Retired renamed');
        $this->callOperation('PATCH', "/api/v1/rooms/{$room->id}", ['name' => 'Again', 'capacity' => 3], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['capacity']]]);
        $this->callOperation('PATCH', "/api/v1/rooms/{$room->id}", [], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $unknown = $this->unknownId()->value;
        $this->callOperation('PATCH', "/api/v1/rooms/{$unknown}", ['name' => 'Nobody'], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('DELETE', "/api/v1/rooms/{$unknown}", headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $book = $this->app->make(RoomBook::class);
        $this->assertSame('Room renamed', $book->find($room->id)?->name);
        $this->assertSame(['Retired renamed', true], [$book->find($retired->id)?->name, $book->find($retired->id)?->retired]);
    }

    public function test_retiring_twice_answers_as_the_first_and_the_book_still_answers_a_retired_room(): void
    {
        [, $as] = $this->signedIn([Permission::EventsRoomManage]);
        $room = $this->rooms->room();
        $kept = $this->rooms->room();

        $first = $this->callOperation('DELETE', "/api/v1/rooms/{$room->id}", headers: $as)->assertStatus(200);
        $this->travel(5)->minutes();
        $second = $this->callOperation('DELETE', "/api/v1/rooms/{$room->id}", headers: $as)->assertStatus(200);

        $this->assertNotNull($first->json('retiredAt'));
        $this->assertSame($first->json(), $second->json(), 'A second retiring answers as the first.');
        $book = $this->app->make(RoomBook::class);
        $this->assertInstanceOf(Rooms::class, $book);
        $found = $book->find($room->id);
        $this->assertNotNull($found);
        $this->assertSame([$room->key, $room->id, $room->name, true], [$found->key, $found->id, $found->name, $found->retired]);
        $byKeys = $book->byKeys([$room->key, $kept->key, $room->key]);
        $this->assertSame([$room->key, $kept->key], array_keys($byKeys));
        $this->assertSame([true, false], [$byKeys[$room->key]->retired, $byKeys[$kept->key]->retired]);
        $this->assertNull($book->find($this->unknownId()->value));
        $this->assertSame([], $book->byKeys([]));
        $this->assertSame(1, $this->stored(Room::class)->whereKey($room->key)->count(), 'A retired room is kept.');
    }

    public function test_rooms_are_managed_only_by_an_admin_who_manages_them_with_a_full_token(): void
    {
        $room = $this->rooms->room();
        [, $member] = $this->signedIn();
        [, $viewer] = $this->signedIn([Permission::EventsRoomView]);
        [, $personal] = $this->signedIn([Permission::EventsRoomManage], TokenScope::PersonalToken);
        $key = ['Idempotency-Key' => 'room-'.$this->unknownId()->value];
        $name = 'Not made '.bin2hex(random_bytes(4));

        $this->callOperation('GET', '/api/v1/rooms', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/rooms')->assertStatus(401);
        $this->callOperation('POST', '/api/v1/rooms', ['name' => $name], [...$viewer, ...$key])->assertStatus(403)->assertJsonPath('error.permission', 'events.room.manage');
        $this->callOperation('POST', '/api/v1/rooms', ['name' => $name], [...$personal, ...$key])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', '/api/v1/rooms', ['name' => $name], $key)->assertStatus(401);
        $this->callOperation('PATCH', "/api/v1/rooms/{$room->id}", ['name' => 'Changed'], $viewer)->assertStatus(403);
        $this->callOperation('DELETE', "/api/v1/rooms/{$room->id}", headers: $member)->assertStatus(403);

        $this->assertSame(0, $this->stored(Room::class)->where('name', $name)->count());
        $stored = $this->stored(Room::class)->whereKey($room->key)->firstOrFail();
        $this->assertSame([$room->name, null], [$stored->name, $stored->retired_at]);
    }
}
