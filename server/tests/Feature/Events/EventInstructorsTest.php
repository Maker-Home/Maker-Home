<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\People\Households;
use App\Enums\Catalogue\Permission;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Events\EventInstructors;
use App\Services\Registrations\AttendanceSubmissions;
use App\Support\ActedBy;
use App\Support\EventGround\EventCategoryFacts;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Who teaches an event (docs/design.md EVT-11, POR-12, EVT-2, CERT-11): an admin who manages events sets
 * them whole, eight at most, a class's from its course's list and an event with no course's from anyone the
 * admin may see; the change is audited and answered on the managed event; a class's
 * page names its instructors to everyone who may read it whole and leaves them out of the short answer; the
 * calendar lists only what one person teaches when asked; each event says whether the caller may take its
 * attendance; and the read of who is calling says whether the person teaches and whether they are on a
 * family account.
 */
final class EventInstructorsTest extends EventsTestCase
{
    public function test_who_teaches_an_event_is_set_whole_answered_on_the_event_audited_and_a_setting_that_changes_nothing_writes_nothing(): void
    {
        [$admin, $as] = $this->namingAdmin();
        $event = $this->aClass();
        $first = $this->people->person(name: 'Avery Example');
        $second = $this->people->person(name: 'Blake Example');
        $this->onCourseList($event, [$first, $second]);
        $path = '/api/v1/events/'.$event->public_id.'/instructors';

        $response = $this->callOperationFromRead('PUT', $path, ['personIds' => [$second->public_id, $first->public_id]], $as)->assertStatus(200);

        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $response->assertJsonPath('id', $event->public_id)
            ->assertJsonPath('instructors', [['id' => $first->public_id, 'name' => 'Avery Example', 'hasPhoto' => false], ['id' => $second->public_id, 'name' => 'Blake Example', 'hasPhoto' => false]]);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->assertJsonPath('instructors', $response->json('instructors'));
        $this->assertSame(2, DB::table('audit_entries')->where('operation_id', 'setEventInstructors')->where('actor_person_id', $admin->public_id)->where('action', 'created')->count());

        $before = DB::table('audit_entries')->count();
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$first->public_id, $second->public_id]], $as)->assertStatus(200);
        $this->assertSame($before, DB::table('audit_entries')->count(), 'The same people in another order write nothing.');

        $this->callOperationFromRead('PUT', $path, ['personIds' => [$second->public_id]], $as)->assertStatus(200)->assertJsonPath('instructors', [['id' => $second->public_id, 'name' => 'Blake Example', 'hasPhoto' => false]]);
        $this->callOperationFromRead('PUT', $path, ['personIds' => []], $as)->assertStatus(200)->assertJsonPath('instructors', []);
        $this->assertSame(0, $this->stored(EventInstructor::class)->where('event_id', $event->id)->count());
    }

    public function test_a_person_not_on_record_more_than_eight_a_canceled_event_and_an_undeclared_field_are_refused_and_nothing_is_written(): void
    {
        [, $as] = $this->namingAdmin();
        $event = $this->aClass();
        $path = '/api/v1/events/'.$event->public_id.'/instructors';
        $someone = $this->people->person();
        $this->onCourseList($event, [$someone]);

        $this->callOperationFromRead('PUT', $path, ['personIds' => [$someone->public_id, $this->unknownId()->value]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields', ['personIds.1' => 'It names no person on record.']);
        $nine = array_map(fn (int $n): string => $this->people->person()->public_id, range(1, 9));
        $this->callOperationFromRead('PUT', $path, ['personIds' => $nine], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$someone->public_id], 'note' => 'x'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertSame(0, $this->stored(EventInstructor::class)->where('event_id', $event->id)->count());

        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/cancel', ['reason' => 'The room flooded.'], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$someone->public_id]], $as)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');
        $this->assertFalse($this->stored(EventInstructor::class)->where('event_id', $event->id)->exists());
    }

    public function test_a_class_takes_a_person_on_its_course_list_refuses_one_not_on_it_keeps_one_named_already_and_an_event_with_no_course_takes_anyone(): void
    {
        [, $as] = $this->namingAdmin();
        $event = $this->aClass();
        $path = '/api/v1/events/'.$event->public_id.'/instructors';
        $listed = $this->people->person(name: 'Avery Example');
        $other = $this->people->person(name: 'Dana Ruiz');
        $this->onCourseList($event, [$listed]);

        $this->callOperationFromRead('PUT', $path, ['personIds' => [$listed->public_id]], $as)->assertStatus(200);
        $course = $this->stored(Course::class)->whereKey($event->course_id)->firstOrFail();
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$listed->public_id, $other->public_id]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'notCourseInstructor')
            ->assertJsonPath('error.message', "Dana Ruiz is not an instructor of {$course->name}.")
            ->assertJsonPath('error.fields', ['personIds.1' => "Not an instructor of {$course->name}."]);
        $this->assertSame([$listed->id], $this->stored(EventInstructor::class)->where('event_id', $event->id)->pluck('person_id')->all());

        [, $courseAdmin] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperationFromRead('DELETE', '/api/v1/courses/'.$course->public_id.'/instructors/'.$listed->public_id, headers: $courseAdmin)->assertStatus(204);
        $this->assertTrue($this->stored(EventInstructor::class)->where('event_id', $event->id)->where('person_id', $listed->id)->exists(), 'Taken off the course, they stay on its class.');
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$listed->public_id, $other->public_id]], $as)->assertStatus(422)->assertJsonPath('error.fields', ['personIds.1' => "Not an instructor of {$course->name}."]);
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$listed->public_id]], $as)->assertStatus(200)->assertJsonPath('instructors.0.id', $listed->public_id);

        $general = $this->events->event('A draft meetup', [$this->ground->category()], self::elsewhere(), $this->at(3), publish: false);
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$general->public_id.'/instructors', ['personIds' => [$other->public_id]], $as)->assertStatus(200);
    }

    public function test_a_person_the_caller_may_not_see_is_answered_as_nobody_unless_they_teach_the_event_already(): void
    {
        [, $as] = $this->admin();
        $event = $this->aClass();
        $path = '/api/v1/events/'.$event->public_id.'/instructors';
        $unseen = $this->people->person(name: 'Hidden Example');
        $this->onCourseList($event, [$unseen]);

        $hidden = $this->callOperationFromRead('PUT', $path, ['personIds' => [$unseen->public_id]], $as)->assertStatus(422);
        $nobody = $this->callOperationFromRead('PUT', $path, ['personIds' => [$this->unknownId()->value]], $as)->assertStatus(422);
        $this->assertSame($nobody->json('error'), $hidden->json('error'));
        $this->assertStringNotContainsString('Hidden Example', (string) $hidden->getContent());
        $this->assertFalse($this->stored(EventInstructor::class)->where('event_id', $event->id)->exists());

        $this->teach($event, [$unseen]);
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$unseen->public_id]], $as)->assertStatus(200);
        $this->assertSame([$unseen->id], $this->stored(EventInstructor::class)->where('event_id', $event->id)->pluck('person_id')->all());
    }

    public function test_the_one_writer_refuses_more_than_eight(): void
    {
        $event = $this->aClass();
        $nine = array_map(fn (int $n): Person => $this->people->person(), range(1, 9));

        $refused = $this->app->make(EventInstructors::class)->set($event, $nine);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('malformed', $refused->code->value);
        $this->assertFalse($this->stored(EventInstructor::class)->where('event_id', $event->id)->exists());
    }

    public function test_a_caller_who_does_not_manage_events_is_refused(): void
    {
        [, $viewer] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $event = $this->aClass();

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/instructors', ['personIds' => [$this->people->person()->public_id]], $viewer)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(EventInstructor::class)->where('event_id', $event->id)->count());
    }

    public function test_a_class_page_names_its_instructors_to_everyone_who_may_read_it_whole_and_the_short_answer_leaves_them_out(): void
    {
        $category = $this->ground->category();
        $open = $this->aClass($category);
        $forMembers = $this->events->membersClass($this->ground->area(), $category, $this->ground->membersCourse($this->money(0)), $this->at(4));
        $teacher = $this->people->person(name: 'Casey Example');
        $this->teach($open, [$teacher]);
        $this->teach($forMembers, [$teacher]);
        [, $nonmember] = $this->signedIn();
        $named = [['id' => $teacher->public_id, 'name' => 'Casey Example', 'hasPhoto' => false]];

        $this->callOperation('GET', '/api/v1/events/'.$open->public_id)->assertStatus(200)->assertJsonPath('instructors', $named);
        $this->callOperation('GET', '/api/v1/events/'.$open->public_id, headers: $nonmember)->assertStatus(200)->assertJsonPath('instructors', $named);
        $short = $this->callOperation('GET', '/api/v1/events/'.$forMembers->public_id, headers: $nonmember)->assertStatus(200)->assertJsonPath('whole', false);
        $this->assertArrayNotHasKey('instructors', (array) $short->json());
        $this->assertStringNotContainsString('Casey Example', (string) $short->getContent());
        $listed = $this->callOperation('GET', '/api/v1/events?'.$this->span($category->id))->assertStatus(200);
        $this->assertSame($named, self::withoutTags($listed->json('items.0.instructors')));
        $this->callOperation('GET', '/api/v1/events/'.$this->aClass($category)->public_id)->assertStatus(200)->assertJsonPath('instructors', []);
    }

    public function test_the_calendar_lists_only_the_events_a_person_teaches_when_asked(): void
    {
        $category = $this->ground->category();
        $first = $this->aClass($category, 2);
        $second = $this->aClass($category, 5);
        $this->aClass($category, 8);
        $teacher = $this->people->person();
        $this->teach($first, [$teacher]);
        $this->teach($second, [$teacher, $this->people->person()]);

        $this->assertSame([$first->public_id, $second->public_id], $this->listed($this->span($category->id).'&instructorId='.$teacher->public_id));
        $this->assertSame([], $this->listed($this->span($category->id).'&instructorId='.$this->people->person()->public_id));
        $this->assertSame([], $this->listed($this->span($category->id).'&instructorId='.$this->unknownId()->value));
    }

    public function test_each_event_says_whether_the_caller_may_take_its_attendance(): void
    {
        $category = $this->ground->category();
        $own = $this->aClass($category, 2);
        $sibling = $this->aClass($category, 5);
        $teacher = $this->people->withSignIn();
        $this->teach($own, [$teacher]);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        [, $asMember] = $this->signedIn();
        [, $asAdmin] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit]);
        $mine = fn (array $headers): array => array_map(static fn (array $item): bool => (bool) $item['yours']['mayTakeAttendance'], (array) $this->callOperation('GET', '/api/v1/events?'.$this->span($category->id), headers: $headers)->assertStatus(200)->json('items'));

        $this->callOperation('GET', '/api/v1/events/'.$own->public_id, headers: $asTeacher)->assertStatus(200)->assertJsonPath('yours.mayTakeAttendance', true);
        $this->callOperation('GET', '/api/v1/events/'.$sibling->public_id, headers: $asTeacher)->assertStatus(200)->assertJsonPath('yours.mayTakeAttendance', false);
        $this->assertSame([true, false], $mine($asTeacher));
        $this->assertSame([false, false], $mine($asMember));
        $this->assertSame([true, true], $mine($asAdmin));
        [, $personal] = $this->signedInWithPersonalToken(person: $teacher);
        $this->callOperation('GET', '/api/v1/events/'.$own->public_id, headers: $personal)->assertStatus(200)->assertJsonPath('yours.mayTakeAttendance', true);
    }

    public function test_the_read_of_who_is_calling_says_whether_they_teach_and_whether_they_are_on_a_family_account(): void
    {
        $teacher = $this->people->withSignIn();
        [, $as] = $this->signedIn(person: $teacher);
        $read = fn (): array => [$this->callOperation('GET', '/api/v1/tokens/current', headers: $as)->assertStatus(200)->json('teaching'), $this->callOperation('GET', '/api/v1/tokens/current', headers: $as)->json('onFamilyAccount')];
        $this->assertSame([false, false], $read());

        $draft = $this->events->event('A draft', [$this->ground->category()], self::elsewhere(), $this->at(3), publish: false);
        $this->teach($draft, [$teacher]);
        $this->assertSame([false, false], $read(), 'A draft is no class to teach.');

        $class = $this->aClass(null, 3);
        $this->teach($class, [$teacher]);
        $this->assertSame([true, false], $read(), 'A class coming up.');

        $this->travelTo($this->at(3 + 1));
        $this->assertSame([true, false], $read(), 'Its last meeting has ended, and its attendance is not submitted.');
        $this->assertInstanceOf(Event::class, $this->app->make(AttendanceSubmissions::class)->submit($class, ActedBy::person($teacher)));
        $this->assertSame([false, false], $read(), 'Its attendance is submitted and no meeting is to come.');
        $this->travelBack();

        $this->teach($class, []);
        $this->assertSame([false, false], $read(), 'A person taken off it teaches it no more.');

        $household = $this->app->make(Households::class)->create($teacher);
        $this->assertInstanceOf(Household::class, $household);
        $this->assertSame([false, true], $read());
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
     * A published class open to everyone, on a day from now, that nobody teaches: its instructor is taken
     * off once it is published.
     *
     * @param  ?EventCategoryFacts  $category  Its category; a new one when null.
     * @param  int  $days  How many days from now it starts.
     */
    private function aClass(?EventCategoryFacts $category = null, int $days = 3): Event
    {
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));

        return $this->events->withoutInstructors($this->events->event('A class', [$category ?? $this->ground->category()], self::elsewhere(), $this->at($days), ['courseId' => $course->id]));
    }

    /**
     * Set who teaches an event, as the events part sets it.
     *
     * @param  Event  $event  The event.
     * @param  list<Person>  $people  Who teaches it.
     */
    private function teach(Event $event, array $people): void
    {
        $this->onCourseList($event, $people);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, $people));
    }
}
