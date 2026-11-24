<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\PermissionsWithin;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Support\Permissions\HoldingLimit;
use Database\Fixtures\AreaFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Certifications\CarriedPermissions;

/**
 * Adding a course's instructor, and accepting an instructor application, are grants of the course's
 * instructor certification, so where it carries permissions they are held to the guard on granting it
 * (docs/design.md PRM-7, CERT-11, EVT-41): an instructor of the course adds no instructor unless they hold
 * the same permissions by a role, held at the course or everywhere, and a role at another course is
 * refused. Nobody accepts their own application for such a course, and the application stays open. A
 * decider who holds them only through the certification, or by a role within an area, is refused, and a
 * system admin accepts.
 */
final class CarriedPermissionInstructorsTest extends InstructorApplicationsTestCase
{
    use CarriedPermissions;

    /** What adding a course's instructor asks, beside what its certification carries. */
    private const array ADDING = [Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_an_instructor_adds_no_instructor_to_such_a_course_unless_they_hold_its_permissions_by_a_role(): void
    {
        $course = $this->neededCourse();
        $this->instructor($course);
        $this->carry($this->certificationOf($course), [Permission::CertificationsCertificationHoldingRevoke], PermissionsWithin::Course);
        [$teacher, $asTeacher] = $this->signedIn(self::ADDING);
        $this->instructor($course, $teacher);
        [$elsewhere, $asElsewhere] = $this->signedIn(self::ADDING);
        $this->giveWithin($elsewhere, [Permission::CertificationsCertificationHoldingRevoke], new HoldingLimit(HoldingLimitType::Course, $this->neededCourse()->public_id));
        [$admin, $asAdmin] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $added = $this->people->withSignIn();

        $this->add($course, $added, $asTeacher)->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->add($course, $added, $asElsewhere)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->add($course, $admin, $asAdmin)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->assertSame(0, $this->holdings($added, $course) + $this->holdings($admin, $course), 'Nobody is added.');

        $this->giveWithin($teacher, [Permission::CertificationsCertificationHoldingRevoke], new HoldingLimit(HoldingLimitType::Course, $course->public_id));
        $this->add($course, $added, $asTeacher)->assertStatus(200);
        $this->add($course, $this->people->withSignIn(), $asAdmin)->assertStatus(200);
        $this->assertSame(1, $this->holdings($added, $course));
    }

    public function test_nobody_accepts_their_own_application_for_such_a_course_and_it_stays_open(): void
    {
        $course = $this->neededCourse();
        $this->instructor($course);
        $this->carry($this->certificationOf($course), [Permission::AccessAreaView]);
        $decider = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $decider);
        [, $as] = $this->signedIn([...self::DECIDING, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::AccessAreaView], person: $decider);
        [, $asOther] = $this->signedIn([...self::DECIDING, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::AccessAreaView]);
        $id = (string) $this->apply($decider, ['courseId' => $course->public_id, 'note' => 'I have used it for years.'], $as)->assertStatus(201)->json('id');

        $this->accept($id, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->assertNull($this->applicationRecord($id)->ended_as, 'It stays open.');
        $this->assertSame(0, $this->holdings($decider, $course));

        $this->accept($id, $asOther)->assertStatus(200)->assertJsonPath('status', 'accepted');
        $this->assertSame(1, $this->holdings($decider, $course));
    }

    public function test_a_decider_who_holds_them_through_the_certification_or_within_an_area_is_refused_and_a_system_admin_accepts(): void
    {
        [$id, $applicant, , $course] = $this->opened();
        $this->instructor($course);
        $this->carry($this->certificationOf($course), [Permission::AccessAreaView]);
        [$holder, $asHolder] = $this->signedIn([...self::DECIDING, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->instructor($course, $holder);
        [$limited, $asLimited] = $this->signedIn([...self::DECIDING, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->giveWithin($limited, [Permission::AccessAreaView], new HoldingLimit(HoldingLimitType::Area, $this->app->make(AreaFixture::class)->area()->id));
        [, $asAdmin] = $this->signedIn([Permission::SystemGlobalAdmin]);

        $this->accept($id, $asHolder)->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld')
            ->assertJsonPath('error.message', "You can't grant {$this->certificationOf($course)->name}: it carries permissions you don't hold by a role. A person who holds them by a role, or a system admin, can grant it.");
        $this->accept($id, $asLimited)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->assertNull($this->applicationRecord($id)->ended_as, 'It stays open.');

        $this->accept($id, $asAdmin)->assertStatus(200)->assertJsonPath('status', 'accepted');
        $this->assertSame(1, $this->holdings($applicant, $course));
    }

    /**
     * Add a person to a course's instructors through the operation.
     *
     * @param  Course  $course  The course.
     * @param  Person  $person  Who is added.
     * @param  array<string, string>  $as  Who calls.
     * @return TestResponse<Response>
     */
    private function add(Course $course, Person $person, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/courses/'.$course->public_id.'/instructors', ['personId' => $person->public_id], $as);
    }

    /**
     * A course's instructor certification, as stored now.
     *
     * @param  Course  $course  The course, with one.
     */
    private function certificationOf(Course $course): Certification
    {
        $course->refresh();

        return $this->stored(Certification::class)->whereKey($course->instructor_certification_id)->sole();
    }

    /**
     * How many holdings a person has of a course's instructor certification, revoked ones included.
     *
     * @param  Person  $person  The person.
     * @param  Course  $course  The course.
     */
    private function holdings(Person $person, Course $course): int
    {
        return $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $this->certificationOf($course)->id)->count();
    }
}
