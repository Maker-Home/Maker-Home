<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\Events\EventInstructors;
use App\Support\EventGround\CourseFacts;

/**
 * A class's instructors are always from its course's list (docs/design.md CERT-11, EVT-11, SEC-10): a
 * draft given a course, or another course, is refused while anyone named on it is not on that course's
 * list, in words that name them only to a caller who may see their names; and a person whose holding has
 * expired is not on the list a class is set from.
 */
final class ClassCourseInstructorsTest extends EventsTestCase
{
    public function test_a_draft_with_no_course_is_not_given_one_past_the_people_named_on_it(): void
    {
        [, $as] = $this->namingAdmin();
        $draft = $this->events->event('A draft meetup', [$this->ground->category()], self::elsewhere(), $this->at(3), publish: false);
        $host = $this->people->person(name: 'Dana Ruiz');
        $this->assertTrue($this->app->make(EventInstructors::class)->set($draft, [$host]));
        $course = $this->aCourse();

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$draft->public_id, ['courseId' => $course->id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'notCourseInstructor')
            ->assertJsonPath('error.message', "Dana Ruiz is not an instructor of {$course->name}.")
            ->assertJsonPath('error.fields', ['courseId' => "Every instructor of the event must be an instructor of {$course->name}."]);
        $this->assertNull($this->stored(Event::class)->whereKey($draft->id)->value('course_id'));

        $this->onList($course, [$host]);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$draft->public_id, ['courseId' => $course->id], $as)->assertStatus(200);
        $this->assertSame($course->key, $this->stored(Event::class)->whereKey($draft->id)->value('course_id'));
    }

    public function test_a_draft_class_is_not_given_another_course_past_its_instructors_and_a_caller_who_may_not_name_them_is_told_no_name(): void
    {
        [, $as] = $this->namingAdmin();
        $first = $this->aCourse();
        $second = $this->aCourse();
        $draft = $this->events->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(3), ['courseId' => $first->id], publish: false);
        $teacher = $this->people->person(name: 'Dana Ruiz');
        $this->onList($first, [$teacher]);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($draft, [$teacher]));

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$draft->public_id, ['courseId' => $second->id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'notCourseInstructor')->assertJsonPath('error.message', "Dana Ruiz is not an instructor of {$second->name}.");
        [, $blind] = $this->admin();
        $hidden = $this->callOperationFromRead('PATCH', '/api/v1/events/'.$draft->public_id, ['courseId' => $second->id], $blind)
            ->assertStatus(422)->assertJsonPath('error.code', 'notCourseInstructor')->assertJsonPath('error.message', "An instructor of this event is not an instructor of {$second->name}.");
        $this->assertStringNotContainsString('Dana Ruiz', (string) $hidden->getContent());
        $this->assertSame($first->key, $this->stored(Event::class)->whereKey($draft->id)->value('course_id'));

        $this->onList($second, [$teacher]);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$draft->public_id, ['courseId' => $second->id], $as)->assertStatus(200);
    }

    public function test_a_person_whose_holding_has_expired_is_not_named_on_a_class(): void
    {
        $course = $this->aCourse();
        $class = $this->events->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(40), ['courseId' => $course->id]);
        $expired = $this->people->person(name: 'Dana Ruiz');
        $this->onList($course, [$expired]);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($course->key)->value('instructor_certification_id'))->firstOrFail();
        [, $certifier] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView]);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['validityDays' => 10, 'renewalOpensDays' => 0], $certifier)->assertStatus(200);
        $this->travelTo(now()->addDays(12));
        [, $as] = $this->namingAdmin();

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$class->public_id.'/instructors', ['personIds' => [$expired->public_id]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'notCourseInstructor')->assertJsonPath('error.fields', ['personIds.0' => "Not an instructor of {$course->name}."]);
        $this->travelBack();
    }

    /**
     * An admin who manages events and may see people's names.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function namingAdmin(): array
    {
        return $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * A course open to everyone.
     */
    private function aCourse(): CourseFacts
    {
        return $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
    }

    /**
     * Put some people on a course's list of instructors, as the courses part adds them.
     *
     * @param  CourseFacts  $course  The course.
     * @param  list<Person>  $people  Who is added.
     */
    private function onList(CourseFacts $course, array $people): void
    {
        $stored = $this->stored(Course::class)->whereKey($course->key)->firstOrFail();
        foreach ($people as $person) {
            $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $stored, $person));
        }
    }
}
