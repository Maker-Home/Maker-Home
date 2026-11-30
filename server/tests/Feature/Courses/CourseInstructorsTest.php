<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Permission;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\IdentityChecks\IdentityChecks;
use App\Support\ActedBy;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A course's list of instructors (docs/design.md CERT-11, CERT-4, CERT-9): the people who hold the
 * certification it names for its teachers, current or due for renewal. Adding one grants it by hand and
 * makes the certification first, once; taking one off revokes it with a reason. Each asks of the caller
 * what managing the course, granting or revoking that certification, and defining one, ask. The
 * certification is not deleted while the course names it, retired or not, and no course, this one among
 * them, grants, refreshes or requires it. A retired course takes nobody new and still lets one go. The
 * list and the course's read keep to the people and the certifications the caller may see. Where the
 * certification of its teachers requires an ID check, adding a person asks it, as every grant does (CERT-15).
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
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $blake->public_id], $as)->assertStatus(200)->assertJsonPath('person.id', $blake->public_id)->assertJsonPath('person.name', 'Blake Example')->assertJsonPath('active', true);
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $avery->public_id], $as)->assertStatus(200);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'))->firstOrFail();
        $this->assertSame('Instructor: '.$course->name, $certification->name);
        $this->assertTrue($certification->granted_by_hand);
        $this->assertNull($certification->area_id);
        $this->callOperation('GET', '/api/v1/courses/'.$course->public_id, headers: $as)->assertStatus(200)->assertJsonPath('instructorCertification', ['id' => $certification->public_id, 'name' => $certification->name]);
        $this->callOperation('GET', $this->listOf($course), headers: $as)->assertStatus(200)
            ->assertJsonPath('items', [['person' => ['id' => $avery->public_id, 'name' => 'Avery Example'], 'active' => true], ['person' => ['id' => $blake->public_id, 'name' => 'Blake Example'], 'active' => true]]);

        $grants = $this->stored(CertificationGrant::class)->count();
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $avery->public_id], $as)->assertStatus(200)->assertJsonPath('person.id', $avery->public_id);
        $this->assertSame($grants, $this->stored(CertificationGrant::class)->count(), 'One on the list already is answered as they stand.');
        $this->assertSame(1, $this->stored(Certification::class)->where('name', 'Instructor: '.$course->name)->count());
        $this->assertSame($admin->id, $this->stored(CertificationGrant::class)->orderByDesc('id')->value('granted_by_person_id'));

        $this->callOperationFromRead('DELETE', $this->pathOf($course, $avery), headers: $as)->assertStatus(204);
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $avery->id)->where('certification_id', $certification->id)->sole();
        $this->assertSame("Taken off the course's instructors", $holding->revocation_reason);
        $this->assertSame($admin->id, $holding->revoked_by_person_id);
        $this->callOperation('GET', $this->listOf($course), headers: $as)->assertStatus(200)->assertJsonPath('items.*.person.id', [$blake->public_id]);
        $this->callOperationFromRead('DELETE', $this->pathOf($course, $avery), headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_where_the_certification_of_its_teachers_has_a_requirement_adding_one_asks_it(): void
    {
        [$admin, $as] = $this->courseAdmin();
        $course = $this->courses->forMembers();
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $this->people->person()->public_id], $as)->assertStatus(200);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'))->firstOrFail();
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['requirements' => [['type' => 'identityCheck']]], $as)->assertStatus(200);
        $person = $this->people->person();

        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $person->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
        $this->actors->actAs(FakeActorContext::person());
        $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::Passport, ActedBy::person($admin));
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $person->public_id], $as)->assertStatus(200)->assertJsonPath('person.id', $person->public_id);
    }

    public function test_a_caller_who_manages_the_course_but_may_not_grant_is_refused_and_nothing_is_made(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::MembersPersonView]);
        $course = $this->courses->forMembers();
        $person = $this->people->person();

        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $person->public_id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'), 'No certification is made.');

        [, $admin] = $this->courseAdmin();
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $this->people->person()->public_id], $admin)->assertStatus(200);
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $person->public_id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certificationHolding.create');
        $this->assertFalse($this->stored(CertificationHolding::class)->where('person_id', $person->id)->exists());
    }

    public function test_a_caller_who_may_grant_but_does_not_manage_the_course_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseInstructorView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView]);
        $course = $this->courses->forMembers();
        $person = $this->people->person();
        [, $admin] = $this->courseAdmin();
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $person->public_id], $admin)->assertStatus(200);

        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $this->people->person()->public_id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('DELETE', $this->pathOf($course, $person), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $this->listOf($course), headers: $as)->assertStatus(200)->assertJsonPath('items.*.person.id', [$person->public_id]);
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
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['validityDays' => 10, 'renewalOpensDays' => 0], $as)->assertStatus(200);
        $this->travelTo(now()->addDays(8));
        $this->assertTrue($instructors->add(null, $course, $kept));
        $this->assertTrue($instructors->add(null, $course, $revoked));
        [, $as] = $this->courseAdmin();
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $revoked->id)->sole();
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$holding->public_id.'/revoke', ['reason' => 'Unsafe at the machine.'], $as)->assertStatus(200);
        $this->travelTo(now()->addDays(4));
        [, $as] = $this->courseAdmin();

        $this->callOperation('GET', $this->listOf($course), headers: $as)->assertStatus(200)->assertJsonPath('items.*.person.id', [$kept->public_id]);
        $this->travelBack();
    }

    public function test_the_certification_of_a_course_s_teachers_is_not_deleted_nor_named_by_another_course(): void
    {
        [, $as] = $this->courseAdmin();
        $course = $this->courses->forMembers();
        $other = $this->courses->forMembers();
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $this->people->person()->public_id], $as)->assertStatus(200);
        $certification = (string) $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'))->value('public_id');

        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$certification, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$other->public_id, ['grantedCertificationIds' => [$certification]], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification, ['courseId' => $other->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->assertNull($this->stored(Certification::class)->where('public_id', $certification)->value('retired_at'));
    }

    public function test_no_course_this_one_among_them_grants_refreshes_or_requires_the_certification_of_its_teachers(): void
    {
        [, $as] = $this->courseAdmin();
        $course = $this->courses->forMembers();
        $other = $this->courses->forMembers();
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $this->people->person()->public_id], $as)->assertStatus(200);
        $certification = (string) $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'))->value('public_id');

        foreach ([$course, $other] as $which) {
            $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$which->public_id, ['grantedCertificationIds' => [$certification]], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
            $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$which->public_id, ['requiredCertificationIds' => [$certification]], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
            $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification, ['courseId' => $which->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
            $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification, ['refresherCourseId' => $which->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        }
        $stored = $this->stored(Certification::class)->where('public_id', $certification)->firstOrFail();
        $this->assertNull($stored->course_id);
        $this->assertNull($stored->refresher_course_id);
    }

    public function test_a_retired_course_takes_no_new_instructor_lets_one_go_and_keeps_its_certification(): void
    {
        [, $as] = $this->courseAdmin();
        $course = $this->courses->forMembers();
        $kept = $this->people->person();
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $kept->public_id], $as)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/courses/'.$course->public_id, headers: $as)->assertSuccessful();
        $certification = (string) $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'))->value('public_id');
        $newcomer = $this->people->person();

        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $newcomer->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields', ['courseId' => 'No course in use has that id.']);
        $this->assertFalse($this->stored(CertificationHolding::class)->where('person_id', $newcomer->id)->exists());
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$certification, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->assertNull($this->stored(Certification::class)->where('public_id', $certification)->value('retired_at'));
        $this->callOperationFromRead('DELETE', $this->pathOf($course, $kept), headers: $as)->assertStatus(204);
        $this->callOperation('GET', $this->listOf($course), headers: $as)->assertStatus(200)->assertJsonPath('items', []);

        $fresh = $this->courses->forMembers();
        $this->callOperationFromRead('DELETE', '/api/v1/courses/'.$fresh->public_id, headers: $as)->assertSuccessful();
        $this->callOperationFromRead('POST', $this->listOf($fresh), ['personId' => $newcomer->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertNull($this->stored(Course::class)->whereKey($fresh->id)->value('instructor_certification_id'), 'A retired course is made no certification.');
    }

    public function test_the_list_names_every_instructor_to_a_reader_of_instructors_a_page_at_a_time(): void
    {
        $course = $this->courses->forMembers();
        $instructors = $this->app->make(CourseInstructors::class);
        $this->assertTrue($instructors->add(null, $course, $this->people->person(name: 'Avery Example')));
        $this->assertTrue($instructors->add(null, $course, $this->people->person(name: 'Blake Example')));
        [, $naming] = $this->courseAdmin();
        [, $blind] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseInstructorView]);

        $this->callOperation('GET', $this->listOf($course).'?limit=1', headers: $naming)->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('items.0.person.name', 'Avery Example');
        $page = $this->callOperation('GET', $this->listOf($course).'?limit=1', headers: $blind)->assertStatus(200)->assertJsonPath('items.0.person.name', 'Avery Example');
        $this->assertIsString($page->json('nextCursor'), 'An instructor is read by the list\'s own permission.');
    }

    public function test_the_course_s_read_names_the_certification_of_its_teachers_to_whoever_reads_every_course_and_never_one_deleted(): void
    {
        [, $as] = $this->courseAdmin();
        $course = $this->courses->forMembers();
        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $this->people->person()->public_id], $as)->assertStatus(200);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'))->firstOrFail();
        [, $courseViewer] = $this->signedIn([Permission::EventsCourseView]);
        $read = '/api/v1/courses/'.$course->public_id;

        $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('instructorCertification.id', $certification->public_id);
        // A reference, given with the course to a caller who reads every course, whatever they read of certifications (SEC-10).
        $this->callOperation('GET', $read, headers: $courseViewer)->assertStatus(200)->assertJsonPath('instructorCertification.id', $certification->public_id);

        $this->actors->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static fn (): bool => $certification->forceFill(['retired_at' => now()])->save()));
        $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('instructorCertification', null);
    }

    public function test_a_caller_who_manages_the_course_and_may_not_revoke_is_refused_and_the_holding_stands(): void
    {
        $course = $this->courses->forMembers();
        $person = $this->people->person();
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $person));
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::EventsCourseInstructorView, Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView]);

        $this->callOperationFromRead('DELETE', $this->pathOf($course, $person), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certificationHolding.revoke');
        $this->assertNull($this->stored(CertificationHolding::class)->where('person_id', $person->id)->sole()->revoked_at);
    }

    public function test_the_first_addition_by_a_caller_who_may_grant_and_may_not_define_is_refused_and_nothing_is_made(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::EventsCourseInstructorView, Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView]);
        $course = $this->courses->forMembers();
        $certifications = $this->stored(Certification::class)->count();

        $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $this->people->person()->public_id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certification.create');
        $this->assertNull($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'));
        $this->assertSame($certifications, $this->stored(Certification::class)->count());
    }

    public function test_adding_or_removing_a_person_the_caller_may_not_name_is_refused_as_nobody(): void
    {
        $course = $this->courses->forMembers();
        $listed = $this->people->person();
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $listed));
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::EventsCourseInstructorView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke]);
        $nobody = '/api/v1/courses/'.$course->public_id.'/instructors/'.$this->unknownId()->value;
        $unseen = $this->people->person();

        $added = $this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $unseen->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertSame($this->callOperationFromRead('POST', $this->listOf($course), ['personId' => $this->unknownId()->value], $as)->assertStatus(422)->json('error'), $added->json('error'));
        $removed = $this->callOperationFromRead('DELETE', $this->pathOf($course, $listed), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($this->callOperationFromRead('DELETE', $nobody, headers: $as)->assertStatus(403)->json('error'), $removed->json('error'));
        $this->assertFalse($this->stored(CertificationHolding::class)->where('person_id', $unseen->id)->exists());
        $this->assertNull($this->stored(CertificationHolding::class)->where('person_id', $listed->id)->sole()->revoked_at);
    }

    /**
     * An admin who manages courses, defines, grants and revokes certifications and sees people's names.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function courseAdmin(): array
    {
        return $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::EventsCourseInstructorView, Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView]);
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
