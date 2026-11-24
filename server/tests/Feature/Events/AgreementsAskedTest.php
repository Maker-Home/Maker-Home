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
 * take it and answer it. An instructor of the course cannot change it: the course's text takes the description
 * alone. A class is never sent it. A change of it is announced by its name.
 */
final class AgreementsAskedTest extends InstructorClassActsTestCase
{
    public function test_a_course_takes_it_and_answers_it(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);

        $made = $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Asks nothing', 'agreementsAsked' => false], $this->keyed($as))->assertStatus(201);
        $this->assertFalse($made->json('agreementsAsked'));
        $changed = $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$made->json('id'), ['agreementsAsked' => true], $as)->assertStatus(200);
        $this->assertTrue($changed->json('agreementsAsked'));
        $this->assertTrue((bool) $this->stored(Course::class)->where('public_id', (string) $made->json('id'))->sole()->agreements_asked);
    }

    public function test_an_instructor_of_the_course_cannot_change_it(): void
    {
        [$class, $teacher] = $this->taughtClass();
        $course = $this->courseOf($class);
        $asked = (bool) $course->agreements_asked;
        [, $as] = $this->signedIn(person: $teacher);

        $this->changeCourseText($course, ['description' => 'New words.', 'agreementsAsked' => ! $asked], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->changeCourseText($course, ['agreementsAsked' => ! $asked], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertNotSame(200, $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->public_id, ['agreementsAsked' => ! $asked], $as)->status(), 'Changing the course is not theirs.');
        $this->assertSame($asked, (bool) $this->stored(Course::class)->whereKey($course->id)->sole()->agreements_asked, 'It is as it was.');
    }

    public function test_a_general_event_takes_it_and_a_class_is_refused_it(): void
    {
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $category = $this->ground->category();
        $made = $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'Open evening', 'categoryIds' => [$category->id], 'agreementsAsked' => false], $this->keyed($as))->assertStatus(201);
        $this->assertFalse($made->json('agreementsAsked'));

        $course = $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0));
        $this->callOperationFromRead('POST', '/api/v1/events', ['courseId' => $course->id, 'agreementsAsked' => false], $this->keyed($as))
            ->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse')->assertJsonStructure(['error' => ['fields' => ['agreementsAsked']]]);
    }

    public function test_a_change_of_it_is_announced_by_its_name(): void
    {
        $general = $this->eventWithAgeLines([], $this->at(10), agreementsAsked: true);
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $before = DB::table('hook_outbox')->where('name', HookName::EventChanged->value)->max('id') ?? 0;

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$general->public_id, ['agreementsAsked' => false], $as)->assertStatus(200)->assertJsonPath('agreementsAsked', false);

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
