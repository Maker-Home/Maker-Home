<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;

/**
 * A course's list of instructors (docs/design.md CERT-11, CERT-4, CERT-9): the people who hold the
 * certification it names for its teachers, current or due for renewal. Adding one grants it by hand and
 * makes the certification first, once; taking one off revokes it with a reason. Each asks of the caller
 * what managing the course, granting or revoking that certification, and defining one, ask. The
 * certification is not deleted, nor named by another course, while the course names it.
 */
final class CourseInstructorsTest extends CoursesTestCase
{
    public function test_a_caller_who_may_adds_an_instructor_making_the_certification_once_lists_them_by_name_and_takes_one_off(): void
    {
        [$admin, $as] = $this->courseAdmin();
        $course = $this->courses->forMembers();
        $avery = $this->people->person(name: 'Avery Example');
        $blake = $this->people->person(name: 'Blake Example');

        $this->callOperation('GET', $this->listOf($course), headers: $as)->assertStatus(200)->assertJsonPath('items', [])->assertJsonPath('nextCursor', null);
        $this->callOperation('PUT', $this->pathOf($course, $blake), headers: $as)->assertStatus(200)->assertJsonPath('id', $blake->public_id)->assertJsonPath('name', 'Blake Example');
        $this->callOperation('PUT', $this->pathOf($course, $avery), headers: $as)->assertStatus(200);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'))->firstOrFail();
        $this->assertSame('Instructor: '.$course->name, $certification->name);
        $this->assertTrue($certification->granted_by_hand);
        $this->assertNull($certification->area_id);
        $this->callOperation('GET', '/api/v1/courses/'.$course->public_id, headers: $as)->assertStatus(200)->assertJsonPath('instructorCertification', ['id' => $certification->public_id, 'name' => $certification->name]);
        $this->callOperation('GET', $this->listOf($course), headers: $as)->assertStatus(200)
            ->assertJsonPath('items', [['id' => $avery->public_id, 'name' => 'Avery Example'], ['id' => $blake->public_id, 'name' => 'Blake Example']]);

        $grants = $this->stored(CertificationGrant::class)->count();
        $this->callOperation('PUT', $this->pathOf($course, $avery), headers: $as)->assertStatus(200)->assertJsonPath('id', $avery->public_id);
        $this->assertSame($grants, $this->stored(CertificationGrant::class)->count(), 'One on the list already is answered as they stand.');
        $this->assertSame(1, $this->stored(Certification::class)->where('name', 'Instructor: '.$course->name)->count());
        $this->assertSame($admin->id, $this->stored(CertificationGrant::class)->orderByDesc('id')->value('granted_by_person_id'));

        $this->callOperation('DELETE', $this->pathOf($course, $avery), headers: $as)->assertStatus(204);
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $avery->id)->where('certification_id', $certification->id)->sole();
        $this->assertSame("Taken off the course's instructors", $holding->revocation_reason);
        $this->assertSame($admin->id, $holding->revoked_by_person_id);
        $this->callOperation('GET', $this->listOf($course), headers: $as)->assertStatus(200)->assertJsonPath('items.*.id', [$blake->public_id]);
        $this->callOperation('DELETE', $this->pathOf($course, $avery), headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_caller_who_manages_the_course_but_may_not_grant_is_refused_and_nothing_is_made(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseManage, Permission::EventsCourseView, Permission::MembersPersonView]);
        $course = $this->courses->forMembers();
        $person = $this->people->person();

        $this->callOperation('PUT', $this->pathOf($course, $person), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'), 'No certification is made.');

        [, $admin] = $this->courseAdmin();
        $this->callOperation('PUT', $this->pathOf($course, $this->people->person()), headers: $admin)->assertStatus(200);
        $this->callOperation('PUT', $this->pathOf($course, $person), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.holding.grant');
        $this->assertFalse($this->stored(CertificationHolding::class)->where('person_id', $person->id)->exists());
    }

    public function test_a_caller_who_may_grant_but_does_not_manage_the_course_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseView, Permission::CertificationsCertificationManage, Permission::CertificationsHoldingGrant, Permission::CertificationsHoldingRevoke, Permission::MembersPersonView]);
        $course = $this->courses->forMembers();
        $person = $this->people->person();
        [, $admin] = $this->courseAdmin();
        $this->callOperation('PUT', $this->pathOf($course, $person), headers: $admin)->assertStatus(200);

        $this->callOperation('PUT', $this->pathOf($course, $this->people->person()), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', $this->pathOf($course, $person), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $this->listOf($course), headers: $as)->assertStatus(200)->assertJsonPath('items.*.id', [$person->public_id]);
    }

    public function test_a_holding_expired_or_revoked_is_not_on_the_list(): void
    {
        [, $as] = $this->courseAdmin();
        $course = $this->courses->forMembers();
        $kept = $this->people->person(name: 'Avery Example');
        $revoked = $this->people->person(name: 'Blake Example');
        $expired = $this->people->person(name: 'Casey Example');
        $instructors = $this->app->make(CourseInstructors::class);
        $this->assertTrue($instructors->add(null, $course, $expired));
        $certification = $this->stored(Certification::class)->whereKey($course->instructor_certification_id)->firstOrFail();
        $this->callOperation('PATCH', '/api/v1/certifications/'.$certification->public_id, ['validityDays' => 10, 'renewalOpensDays' => 0], $as)->assertStatus(200);
        $this->travelTo(now()->addDays(8));
        $this->assertTrue($instructors->add(null, $course, $kept));
        $this->assertTrue($instructors->add(null, $course, $revoked));
        [, $as] = $this->courseAdmin();
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $revoked->id)->sole();
        $this->callOperation('PUT', '/api/v1/certificationHoldings/'.$holding->public_id.'/revocation', ['reason' => 'Unsafe at the machine.'], $as)->assertStatus(200);
        $this->travelTo(now()->addDays(4));
        [, $as] = $this->courseAdmin();

        $this->callOperation('GET', $this->listOf($course), headers: $as)->assertStatus(200)->assertJsonPath('items.*.id', [$kept->public_id]);
        $this->travelBack();
    }

    public function test_the_certification_of_a_course_s_teachers_is_not_deleted_nor_named_by_another_course(): void
    {
        [, $as] = $this->courseAdmin();
        $course = $this->courses->forMembers();
        $other = $this->courses->forMembers();
        $this->callOperation('PUT', $this->pathOf($course, $this->people->person()), headers: $as)->assertStatus(200);
        $certification = (string) $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'))->value('public_id');

        $this->callOperation('DELETE', '/api/v1/certifications/'.$certification, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->callOperation('PATCH', '/api/v1/courses/'.$other->public_id, ['grantedCertificationIds' => [$certification]], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->callOperation('PATCH', '/api/v1/certifications/'.$certification, ['courseId' => $other->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->assertNull($this->stored(Certification::class)->where('public_id', $certification)->value('retired_at'));
    }

    /**
     * An admin who manages courses, defines, grants and revokes certifications and sees people's names.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function courseAdmin(): array
    {
        return $this->signedIn([Permission::EventsCourseManage, Permission::EventsCourseView, Permission::CertificationsCertificationView, Permission::CertificationsCertificationManage, Permission::CertificationsHoldingGrant, Permission::CertificationsHoldingRevoke, Permission::MembersPersonView]);
    }

    /**
     * The path of one person on a course's list.
     *
     * @param  Course  $course  The course.
     * @param  Person  $person  The person.
     */
    private function pathOf(Course $course, Person $person): string
    {
        return '/api/v1/courses/'.$course->public_id.'/instructors/'.$person->public_id;
    }

    /**
     * The path of a course's list.
     *
     * @param  Course  $course  The course.
     */
    private function listOf(Course $course): string
    {
        return '/api/v1/courses/'.$course->public_id.'/instructors';
    }
}
