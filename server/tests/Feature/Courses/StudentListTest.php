<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Courses\RosterScope;

/**
 * The list of people for an instructor (docs/design.md EVT-1, API-5, PRM-15): their students alone,
 * searched by the display name and kept to one course, each row with the id, the display name and whether
 * they gave a photo and nothing else; any other filter refused. Who completed a course is asked only by a
 * caller who may view the holdings of what it grants, a holding limited to the course counting. A caller
 * who lists every person is answered, with `registeredForCourseId`, the course's registrants alone, and
 * with `completedCourseId` or `notCompletedCourseId` everyone who has, or has not, completed it. A member who
 * teaches nothing is refused as before. The clock stands still in each test.
 */
final class StudentListTest extends StudentsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_an_instructor_lists_their_students_alone_by_search_and_by_course(): void
    {
        [$first, $firstCourse] = $this->scopedClass(RosterScope::Registered);
        [$second] = $this->scopedClass(RosterScope::Registered);
        $other = $this->aClass(courseId: $firstCourse->public_id);
        $instructor = $this->member(null);
        $this->teach($first, [$instructor]);
        $this->teach($second, [$instructor]);
        [$one, $two, $elsewhere, $nobody] = [$this->member(null), $this->member(null), $this->member(null), $this->member(null)];
        $this->registered($first, $one);
        $this->registered($second, $two);
        $this->registered($other, $elsewhere);
        $all = [$one, $two, $elsewhere, $nobody];
        $as = $this->live($instructor);

        $this->assertEqualsCanonicalizing(self::ids($one, $two), $this->listedIds($as, $all));
        $this->assertSame(self::ids($one), $this->listedIds($as, $all, 'search='.rawurlencode($one->display_name)));
        $this->assertSame(self::ids($one), $this->listedIds($as, $all, 'registeredForCourseId='.$firstCourse->public_id));
        $this->assertEqualsCanonicalizing(self::ids($one, $two), $this->listedIds($as, $all, 'sort=-createdAt'));
        $this->callOperation('GET', '/api/v1/people?standing=good', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people', headers: $this->live($nobody))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_token_without_the_admin_work_of_an_instructor_who_holds_the_list_by_a_role_lists_their_students_alone(): void
    {
        [$event] = $this->scopedClass(RosterScope::Registered);
        $instructor = $this->member(null);
        $this->teach($event, [$instructor]);
        $this->give($instructor, [Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$student, $nobody] = [$this->member(null), $this->member(null)];
        $this->registered($event, $student);
        $area = $this->personalToken($instructor, [TokenScope::MembersRead]);

        $this->assertSame(self::ids($student), $this->listedIds($area, [$student, $nobody]), 'The relationship is no admin work: their students, and nobody their role alone gives.');
        $this->assertSame(self::ids($nobody), $this->listedIds($this->personalToken($instructor), [$student, $nobody], 'search='.rawurlencode($nobody->display_name)), 'With everything, the role gives the whole list.');
    }

    public function test_a_row_holds_the_id_the_display_name_and_whether_a_photo_was_given_and_nothing_else(): void
    {
        [$event] = $this->scopedClass(RosterScope::Registered);
        $instructor = $this->member(null);
        $this->teach($event, [$instructor]);
        $student = $this->member(null);
        $this->registered($event, $student);

        $items = (array) $this->callOperation('GET', '/api/v1/people', headers: $this->live($instructor))->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->json('items');

        $this->assertCount(1, $items);
        $this->assertIsArray($items[0]);
        $this->assertEqualsCanonicalizing(['id', 'etag', 'displayName', 'hasPhoto', 'photoKeptAt'], array_keys($items[0]));
    }

    public function test_who_completed_the_course_is_refused_without_holding_view_and_given_with_the_course_limited_holding(): void
    {
        [, $course] = $this->scopedClass(RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->listed($course, $instructor);
        $waiting = $this->member(null);
        $query = 'notCompletedCourseId='.$course->public_id;

        $this->callOperation('GET', '/api/v1/people?'.$query, headers: $this->live($instructor))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingMineView->value);
        $this->carries($course, ['certifications' => Level::View], []);

        $this->assertSame(self::ids($waiting), $this->listedIds($this->live($instructor), [$waiting], $query));
        $this->assertSame([], $this->listedIds($this->live($instructor), [$waiting], 'completedCourseId='.$course->public_id));
    }

    public function test_a_caller_who_lists_everyone_is_given_a_courses_registrants_and_who_has_or_has_not_completed_it_each_alone(): void
    {
        [$event, $course, $certification] = $this->scopedClass(RosterScope::NotCompleted);
        [$registrant, $waiting, $completed, $nonmember, $done] = [$this->member(null), $this->member(null), $this->member(null), $this->people->withSignIn(), $this->member(null)];
        $this->registered($event, $registrant);
        $this->registered($event, $done);
        $this->holds($completed, $certification);
        $this->holds($done, $certification);
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::CertificationsCertificationHoldingView]);
        $all = [$registrant, $waiting, $completed, $nonmember, $done];

        $this->assertEqualsCanonicalizing(self::ids($registrant, $done), $this->listedIds($admin, $all, 'registeredForCourseId='.$course->public_id), 'Its registrants alone, whatever its roster scope.');
        $this->assertEqualsCanonicalizing(self::ids($completed, $done), $this->listedIds($admin, $all, 'completedCourseId='.$course->public_id), 'Everyone who completed it.');
        $this->assertEqualsCanonicalizing(self::ids($registrant, $waiting, $nonmember), $this->listedIds($admin, $all, 'notCompletedCourseId='.$course->public_id), 'Everyone who has not.');
        $this->assertSame(self::ids($done), $this->listedIds($admin, $all, 'registeredForCourseId='.$course->public_id.'&completedCourseId='.$course->public_id), 'The filters keep to all they name together.');
        $this->callOperation('GET', '/api/v1/people?completedCourseId='.$this->unknownId()->value, headers: $admin)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_an_instructor_of_another_course_is_answered_an_empty_page_for_this_one(): void
    {
        [$event] = $this->scopedClass(RosterScope::Registered);
        [, $course] = $this->scopedClass(RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->teach($event, [$instructor]);
        $this->registered($event, $this->member(null));

        $this->callOperation('GET', '/api/v1/people?registeredForCourseId='.$course->public_id, headers: $this->live($instructor))->assertStatus(200)->assertJsonPath('items', []);
    }
}
