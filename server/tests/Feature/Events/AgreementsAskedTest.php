<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Courses\Course;
use Illuminate\Support\Facades\DB;

/**
 * The on/off for whether an event asks the agreements its place requires, `agreementsAsked` (docs/design.md
 * EVT-1, AGR-5): on a course for its classes, and on a general event for itself. A course and a general event
 * take it, and its old name `waiverAsked` alone, and refuse the two sent with different values; both answer it
 * under both names. An instructor of the course cannot change it: the course's text takes the description
 * alone. A class is never sent it, under either name. A change of it is announced by its new name.
 */
final class AgreementsAskedTest extends InstructorClassActsTestCase
{
    public function test_a_course_takes_it_under_either_name_answers_both_and_refuses_the_two_differing(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseManage, Permission::EventsCourseView]);

        $made = $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Asks nothing', 'agreementsAsked' => false], $this->keyed($as))->assertStatus(201);
        $this->assertSame([false, false], [$made->json('agreementsAsked'), $made->json('waiverAsked')]);
        $changed = $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$made->json('id'), ['agreementsAsked' => true], $as)->assertStatus(200);
        $this->assertSame([true, true], [$changed->json('agreementsAsked'), $changed->json('waiverAsked')]);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$made->json('id'), ['waiverAsked' => false], $as)->assertStatus(200)->assertJsonPath('agreementsAsked', false);

        $old = $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Old name', 'waiverAsked' => false], $this->keyed($as))->assertStatus(201);
        $this->assertSame([false, false], [$old->json('agreementsAsked'), $old->json('waiverAsked')], 'The old name alone is taken.');

        $before = DB::table('courses')->count();
        $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Both', 'agreementsAsked' => true, 'waiverAsked' => false], $this->keyed($as))
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['waiverAsked']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$made->json('id'), ['agreementsAsked' => true, 'waiverAsked' => false], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['waiverAsked']]]);
        $this->assertSame($before, DB::table('courses')->count());
        $this->assertFalse((bool) $this->stored(Course::class)->where('public_id', (string) $made->json('id'))->sole()->agreements_asked, 'Neither refused write changed it.');
    }

    public function test_an_instructor_of_the_course_cannot_change_it(): void
    {
        [$class, $teacher] = $this->taughtClass();
        $course = $this->courseOf($class);
        $asked = (bool) $course->agreements_asked;
        [, $as] = $this->signedIn(person: $teacher);

        foreach (['agreementsAsked', 'waiverAsked'] as $field) {
            $this->changeCourseText($course, ['description' => 'New words.', $field => ! $asked], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
            $this->changeCourseText($course, [$field => ! $asked], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
            $this->assertNotSame(200, $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->public_id, [$field => ! $asked], $as)->status(), 'Changing the course is not theirs.');
        }
        $this->assertSame($asked, (bool) $this->stored(Course::class)->whereKey($course->id)->sole()->agreements_asked, 'It is as it was.');
    }

    public function test_a_general_event_takes_it_and_a_class_is_refused_it_under_either_name(): void
    {
        [, $as] = $this->signedIn([Permission::EventsEventManage, Permission::EventsEventViewAll]);
        $category = $this->ground->category();
        $made = $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'Open evening', 'categoryIds' => [$category->id], 'agreementsAsked' => false], $this->keyed($as))->assertStatus(201);
        $this->assertSame([false, false], [$made->json('agreementsAsked'), $made->json('waiverAsked')]);
        $old = $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'Open evening', 'categoryIds' => [$category->id], 'waiverAsked' => false], $this->keyed($as))->assertStatus(201);
        $this->assertFalse($old->json('agreementsAsked'), 'The old name alone is taken.');

        $course = $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0));
        foreach (['agreementsAsked', 'waiverAsked'] as $field) {
            $this->callOperationFromRead('POST', '/api/v1/events', ['courseId' => $course->id, $field => false], $this->keyed($as))
                ->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse')->assertJsonStructure(['error' => ['fields' => ['agreementsAsked']]]);
        }
    }

    public function test_a_change_of_it_is_announced_by_its_new_name(): void
    {
        $general = $this->eventWithAgeLines([], $this->at(10), agreementsAsked: true);
        [, $as] = $this->signedIn([Permission::EventsEventManage, Permission::EventsEventViewAll]);
        $before = DB::table('hook_outbox')->where('name', HookName::EventChanged->value)->max('id') ?? 0;

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$general->public_id, ['waiverAsked' => false], $as)->assertStatus(200)->assertJsonPath('agreementsAsked', false);

        $row = DB::table('hook_outbox')->where('name', HookName::EventChanged->value)->where('id', '>', $before)->orderBy('id')->first();
        $this->assertNotNull($row);
        $this->assertSame(['agreementsAsked'], array_values((array) json_decode((string) $row->changed_fields, true)));
    }

    /**
     * A caller's headers with a new idempotency key.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, string>
     */
    private function keyed(array $as): array
    {
        return [...$as, 'Idempotency-Key' => 'asked-'.$this->unknownId()->value];
    }
}
