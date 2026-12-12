<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\Courses\CoursePicture;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRepository;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Events\InstructorClassActsTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who may change a course's description and picture (docs/design.md EVT-1, EVT-11, POR-12, PRM-12, SEC-2):
 * the full set, as permissions are. A person on the course's list of instructors changes both with a live
 * second factor, and is refused as for scheduling while it is not; a person taken off the list, a person
 * still on it whose instructor certification expired, a person named on a class of it who is not on its list, an instructor of another course, a registrant and a member
 * are each refused naming a permission, exactly as for a course that does not exist, and change nothing; whoever manages courses
 * changes any course; a personal token of a listed instructor does what its person may, and a key given the
 * permission does it for any course. The text takes the description alone, is audited with its maker, and
 * is announced to exactly the classes of the course still shown.
 */
final class CourseTextAuthorizationTest extends InstructorClassActsTestCase
{
    public function test_an_instructor_on_the_courses_list_changes_its_description_and_picture(): void
    {
        [$class, $teacher] = $this->taughtClass();
        $course = $this->courseOf($class);
        [, $as] = $this->signedIn(person: $teacher);

        $this->allThree($course, $as, 'the instructor');
    }

    public function test_nobody_else_reaches_the_course_and_nothing_is_changed(): void
    {
        [$class, $teacher] = $this->taughtClass();
        $course = $this->courseOf($class);
        [$otherClass, $otherTeacher] = $this->taughtClass();
        $named = $this->people->withSignIn();
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $named));
        $this->assertTrue($this->app->make(EventInstructors::class)->set($class, [$teacher, $named]));
        $gone = $this->people->withSignIn();
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $gone));
        [, $admin] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::CertificationsCertificationHoldingRevoke, Permission::CertificationsCertificationView, Permission::MembersPersonView]);
        foreach ([$named, $gone] as $off) {
            $this->callOperationFromRead('DELETE', '/api/v1/courses/'.$course->public_id.'/instructors/'.$off->public_id, headers: $admin)->assertStatus(204);
        }
        $registrant = $this->member();
        $this->registered($class, $registrant);
        $cases = [
            'named on a class of it and not on its list' => $this->signedIn(person: $named)[1],
            'taken off its list' => $this->signedIn(person: $gone)[1],
            'an instructor of another course' => $this->signedIn(person: $otherTeacher)[1],
            'a registrant' => $this->signedIn(person: $registrant)[1],
            'a member' => $this->signedIn(person: $this->member())[1],
        ];
        $this->assertContains($named->id, array_map(static fn (Person $person): int => $person->id, $this->app->make(EventInstructors::class)->of([$class])[$class->id] ?? []), 'Still named on the class.');
        foreach ($cases as $what => $as) {
            $this->assertRefusedForAll($course, $as, $what);
        }
        $this->assertNothingChanged($course);
        $this->assertNotSame($course->id, $otherClass->course_id);
        [, $as] = $this->signedIn(person: $teacher);
        $this->allThree($course, $as, 'the instructor after them');
    }

    public function test_an_instructor_still_on_the_list_whose_certification_expired_is_answered_as_for_no_course(): void
    {
        [$class, $teacher] = $this->taughtClass(30);
        $course = $this->courseOf($class);
        $certification = $this->stored(Certification::class)->whereKey($course->instructor_certification_id)->sole();
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView]);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['validityDays' => 10, 'renewalOpensDays' => 0], $admin)->assertStatus(200);
        $this->travelTo(now()->addDays(12));
        $this->assertNull($this->stored(CertificationHolding::class)->where('certification_id', $certification->id)->where('person_id', $teacher->id)->sole()->revoked_at, 'Never taken off the list.');
        [, $as] = $this->signedIn(person: $teacher);

        $this->assertRefusedForAll($course, $as, 'expired');
        $this->assertNothingChanged($course);
        $this->travelBack();
    }

    public function test_an_instructor_whose_second_factor_is_not_live_is_refused_as_for_scheduling(): void
    {
        [$class, $teacher] = $this->taughtClass();
        $course = $this->courseOf($class);
        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];

        $text = $this->answered($this->changeCourseText($course, ['description' => 'New words.'], $lapsed), 403, 'text')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertSame('Verify with your second factor to edit a course you teach, or set one up on the security page if you have none.', $text->json('error.message'));
        $this->answered($this->setCoursePicture($course, $lapsed), 403, 'picture')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->answered($this->removeCoursePicture($course, $lapsed), 403, 'picture removed')->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertNothingChanged($course);
    }

    public function test_whoever_manages_courses_changes_any_course_nobody_teaching_it(): void
    {
        $course = $this->courseOf($this->aClass());
        [, $admin] = $this->signedIn([Permission::EventsCourseTextEdit, Permission::EventsCourseView]);

        $this->allThree($course, $admin, 'whoever manages courses');
    }

    public function test_a_personal_token_of_a_listed_instructor_and_a_key_given_the_permission_change_it(): void
    {
        [$class, $teacher] = $this->taughtClass();
        $course = $this->courseOf($class);
        // The instructor signs in once, with a second factor, so their powers are live for their personal token.
        $this->signedIn(person: $teacher);
        $token = $this->callers->withPersonalToken($teacher)['headers'];
        $key = KeysAlone::make($this->app, $this->people, [Permission::EventsCourseTextEdit]);
        $another = $this->courseOf($this->aClass());

        $this->allThree($course, $token, 'a personal token');
        $this->allThree($another, KeysAlone::headers($key), 'a key, for a course nobody teaches');
        $entry = DB::table('audit_entries')->where('record_public_id', $another->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['integrationKey', $key->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], 'The trail names the key.');
    }

    public function test_the_text_takes_the_description_alone_and_any_other_field_is_refused(): void
    {
        [$class, $teacher] = $this->taughtClass();
        $course = $this->courseOf($class);
        [, $as] = $this->signedIn(person: $teacher);
        $before = $this->stored(Course::class)->whereKey($course->id)->sole()->getAttributes();

        $this->changeCourseText($course, ['description' => 'New words.', 'name' => 'Another', 'memberPrice' => ['amount' => 1, 'currency' => 'USD']], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->changeCourseText($course, [], $as)->assertStatus(400);
        $this->assertSame($before, $this->stored(Course::class)->whereKey($course->id)->sole()->getAttributes(), 'Nothing of the course changed.');

        $this->changeCourseText($course, ['description' => '   '], $as)->assertStatus(200)->assertJsonPath('description', '');
        $this->assertSame('', $this->stored(Course::class)->whereKey($course->id)->sole()->description, 'Spaces alone take the description away.');
    }

    public function test_a_change_is_audited_with_its_maker_and_announced_to_exactly_the_classes_still_shown(): void
    {
        [$soon, $teacher] = $this->taughtClass(1);
        $course = $this->courseOf($soon);
        [$later] = $this->taughtClass(10, $course->public_id);
        [$canceled] = $this->taughtClass(12, $course->public_id);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventRepository::class)->cancel($canceled, 'The room flooded.'));
        $draft = $this->events->event('Draft class', [$this->category], null, $this->at(14), ['courseId' => $course->public_id], publish: false);
        $general = $this->eventWithAgeLines([], $this->at(10));
        $this->travelTo($this->meetings($soon)[0]->ends_at->addDays(2));
        [, $as] = $this->signedIn(person: $teacher);
        $before = $this->changesAnnounced();

        $this->changeCourseText($course, ['description' => 'Bring closed-toe shoes.'], $as)->assertStatus(200)->assertJsonPath('id', $course->public_id)->assertJsonPath('description', 'Bring closed-toe shoes.');
        $this->setCoursePicture($course, $as)->assertStatus(200);
        [, $admin] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->public_id, ['name' => 'Sewing two'], $admin)->assertStatus(200);

        $entry = DB::table('audit_entries')->where('record_public_id', $course->public_id)->where('actor_person_id', $teacher->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, 'The trail names who changed the text.');
        $this->assertSame([[$later->public_id, ['description']], [$later->public_id, ['picture']], [$later->public_id, ['title']]], array_slice($this->changesAnnounced(), count($before)), 'Only the published class still to come, once for each change; not the one over, the canceled one, the draft or a general event.');
        $this->assertNotSame($draft->id, $general->id);
        $this->travelBack();
    }

    /**
     * Change a course's text, set and remove its picture, each taken, as one caller.
     *
     * @param  Course  $course  The course.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $who  Who calls, for a failure's words.
     */
    private function allThree(Course $course, array $as, string $who): void
    {
        $words = 'Words of '.$who.'.';
        $this->answered($this->changeCourseText($course, ['description' => $words], $as), 200, $who.', text')->assertJsonPath('description', $words);
        $set = $this->answered($this->setCoursePicture($course, $as, self::png(6, 4)), 200, $who.', picture');
        $this->assertSame([6, 4], [$set->json('picture.width'), $set->json('picture.height')], $who);
        $this->assertSame([$set->json('picture.id')], $this->stored(CoursePicture::class)->where('course_id', $course->id)->pluck('public_id')->all(), $who);
        $this->answered($this->removeCoursePicture($course, $as), 200, $who.', picture removed')->assertJsonMissingPath('picture');
        $this->assertSame(0, $this->stored(CoursePicture::class)->where('course_id', $course->id)->count(), $who);
    }

    /**
     * That each of the three calls is refused naming a permission, exactly as for a course that does not exist.
     *
     * @param  Course  $course  The course.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $who  Who calls, for a failure's words.
     */
    private function assertRefusedForAll(Course $course, array $as, string $who): void
    {
        $none = new Course;
        $none->public_id = $this->unknownId()->value;
        $calls = [
            'text' => fn (Course $at): TestResponse => $this->changeCourseText($at, ['description' => 'Words.'], $as),
            'picture' => fn (Course $at): TestResponse => $this->setCoursePicture($at, $as),
            'picture removed' => fn (Course $at): TestResponse => $this->removeCoursePicture($at, $as),
        ];
        foreach ($calls as $what => $call) {
            /** @var TestResponse<Response> $response */
            $response = $call($course);
            /** @var TestResponse<Response> $missing */
            $missing = $call($none);
            $this->answered($response, 403, $who.', '.$what)->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($missing, 403, $who.', '.$what.', no course');
            $this->assertSame(array_diff_key((array) $missing->json('error'), ['requestId' => true]), array_diff_key((array) $response->json('error'), ['requestId' => true]), $who.', '.$what.': the same refusal as a course that does not exist.');
        }
    }

    /**
     * That a course has no picture and its description is what it was made with.
     *
     * @param  Course  $course  The course.
     */
    private function assertNothingChanged(Course $course): void
    {
        $this->assertSame(0, $this->stored(CoursePicture::class)->where('course_id', $course->id)->count(), 'No picture.');
        $this->assertSame($course->description, $this->stored(Course::class)->whereKey($course->id)->sole()->description, 'The text stands.');
    }

    /**
     * The changes of events announced, in order, each as its event's id and the fields it names.
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    private function changesAnnounced(): array
    {
        $announced = [];
        foreach (DB::table('hook_outbox')->where('name', HookName::EventChanged->value)->orderBy('id')->get() as $row) {
            $ids = (array) json_decode((string) $row->ids, true);
            $announced[] = [(string) $ids['eventId'], array_values(array_map(strval(...), (array) json_decode((string) $row->changed_fields, true)))];
        }

        return $announced;
    }
}
