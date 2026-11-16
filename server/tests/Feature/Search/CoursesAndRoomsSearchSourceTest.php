<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;

/**
 * The search sources of the courses part and the rooms part (docs/design.md ADM-13, D212), through the
 * whole API layer and the real records: only an admin who may see them finds them, one retired is past,
 * and the copy follows each change.
 */
final class CoursesAndRoomsSearchSourceTest extends RealSourcesTestCase
{
    public function test_only_an_admin_who_may_see_the_courses_and_the_rooms_finds_them_whatever_the_engine_holds(): void
    {
        [, $member] = $this->signedIn();
        [, $narrowAdmin] = $this->signedIn([Permission::MembersPersonList]);
        [, $admin] = $this->signedIn([Permission::EventsCourseView, Permission::EventsRoomView]);
        $word = $this->word();
        $room = $this->ground->room("Bay {$word}");
        $course = $this->ground->membersCourse($this->eventFixture->money(0));
        $this->drain();
        $this->planted(SearchGroup::Courses, $course->id, ['name' => "Course {$word}", 'description' => '']);

        foreach ([$member, $narrowAdmin] as $caller) {
            $this->assertFindsNothing($word, $caller, SearchGroup::Courses);
            $this->assertFindsNothing($word, $caller, SearchGroup::Rooms);
        }
        $this->assertSame([$room->id], $this->foundIn($word, $admin, SearchGroup::Rooms));
        $this->assertSame([$course->id], $this->foundIn($word, $admin, SearchGroup::Courses));
        $this->assertSame($course->name, $this->lines(SearchGroup::Courses, $word, $admin)->assertStatus(200)->json('items.0.title.text'), 'A line is drawn from the record, never from the copy.');
    }

    public function test_a_course_and_a_room_retired_are_past_and_a_course_is_found_by_its_description(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseManage, Permission::EventsRoomView, Permission::EventsRoomManage]);
        $word = $this->word();
        $offered = $this->callOperation('POST', '/api/v1/courses', ['name' => "Lathe {$word} one"], [...$admin, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])->assertStatus(201)->json('id');
        $retired = $this->callOperation('POST', '/api/v1/courses', ['name' => "Lathe {$word} {$word} two"], [...$admin, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])->assertStatus(201)->json('id');
        $about = $this->word();
        $this->callOperation('PATCH', '/api/v1/courses/'.$offered, ['description' => "Turning {$about}.\n"], $admin)->assertStatus(200);
        $this->callOperation('DELETE', '/api/v1/courses/'.$retired, null, $admin)->assertSuccessful();
        $room = $this->callOperation('POST', '/api/v1/rooms', ['name' => "Lathe {$word} bay"], [...$admin, 'Idempotency-Key' => 'room-'.$this->unknownId()->value])->assertStatus(201)->json('id');
        $this->callOperation('DELETE', '/api/v1/rooms/'.$room, null, $admin)->assertSuccessful();
        $this->drain();

        $courses = $this->lines(SearchGroup::Courses, $word, $admin)->assertStatus(200);
        $rooms = $this->lines(SearchGroup::Rooms, $word, $admin)->assertStatus(200);

        // The retired course's name holds the words twice, so the engine ranks it first: the test fixes the
        // order of the hits, and the lines keep it.
        $this->assertSame([$retired, $offered], array_column((array) $courses->json('items'), 'id'), 'The lines keep the order of the hits.');
        $this->assertSame([$retired => true, $offered => false], array_column((array) $courses->json('items'), 'past', 'id'), 'The retired one is past, so it is drawn greyed and last.');
        $this->assertSame(['Retired', null], array_map(static fn (array $line): mixed => $line['detail']['text'] ?? null, (array) $courses->json('items')));
        $this->assertSame([[$room, true]], array_map(static fn (array $line): array => [$line['id'], $line['past']], (array) $rooms->json('items')));
        $this->assertSame([$offered], $this->foundIn($about, $admin, SearchGroup::Courses));
        foreach ([$offered, $retired] as $id) {
            $this->assertHeldAsRebuilt(SearchGroup::Courses, (string) $id);
        }
        $this->assertHeldAsRebuilt(SearchGroup::Rooms, (string) $room);
    }

    public function test_a_page_of_lines_costs_the_same_statements_however_many_lines_it_holds(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsCourseView, Permission::EventsRoomView]);
        $few = $this->word();
        $many = $this->word();
        foreach (range(1, 2) as $n) {
            $this->ground->room("Few {$few} {$n}");
        }
        foreach (range(1, 6) as $n) {
            $this->ground->room("Many {$many} {$n}");
        }
        $this->drain();
        $this->lines(SearchGroup::Rooms, $few, $admin)->assertStatus(200);

        [$forFew, $fewLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Rooms, $few, $admin)->assertStatus(200)->json('items'));
        [$forMany, $manyLines] = $this->statements(fn (): array => (array) $this->lines(SearchGroup::Rooms, $many, $admin)->assertStatus(200)->json('items'));

        $this->assertCount(2, $fewLines);
        $this->assertCount(6, $manyLines);
        $this->assertSame($forFew, $forMany);
    }
}
