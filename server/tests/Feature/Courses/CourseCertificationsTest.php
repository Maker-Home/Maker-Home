<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;

/**
 * A course's certifications, seen and set from the course (docs/design.md CERT-1, CERT-3, CERT-5, PRM-5):
 * a course answers what it grants, what it refreshes and what it requires before registering, each of
 * those the caller may see; its making and its change set what it grants and what it refreshes, each of
 * which asks the permission to manage certifications too, and what it requires, whole each time; and it never
 * requires one it grants.
 */
final class CourseCertificationsTest extends CoursesTestCase
{
    public function test_a_course_sets_what_it_grants_and_requires_whole_and_answers_them_with_what_it_refreshes(): void
    {
        $admin = $this->keeper();
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $other = $this->courses->forMembers()->public_id;
        $saw = $this->certification($admin, ['name' => 'B saw', 'courseId' => $other]);
        $guard = $this->certification($admin, ['name' => 'A guard']);
        $shop = $this->certification($admin, ['name' => 'Shop safety']);

        $made = $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Saw class', 'grantedCertificationIds' => [$saw, $guard], 'requiredCertificationIds' => [$shop]], [...$as, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])
            ->assertStatus(201)
            ->assertJsonPath('grantedCertifications', [['id' => $guard, 'name' => 'A guard'], ['id' => $saw, 'name' => 'B saw']])
            ->assertJsonPath('requiredCertifications', [['id' => $shop, 'name' => 'Shop safety']])
            ->assertJsonPath('refreshedCertifications', []);
        $course = (string) $made->json('id');
        $this->callOperation('GET', '/api/v1/courses/'.$other, headers: $as)->assertStatus(200)->assertJsonPath('grantedCertifications', []);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$shop, ['refresherCourseId' => $course], $admin)->assertStatus(200);

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['grantedCertificationIds' => [$saw], 'requiredCertificationIds' => []], $as)->assertStatus(200)
            ->assertJsonPath('grantedCertifications.*.id', [$saw])
            ->assertJsonPath('requiredCertifications', [])
            ->assertJsonPath('refreshedCertifications', [['id' => $shop, 'name' => 'Shop safety']]);
        $this->assertNull($this->stored(Certification::class)->where('public_id', $guard)->value('course_id'), 'One not named grants by no course.');
        $this->assertArrayHasKey('requiredCertifications', (array) $this->callOperation('GET', '/api/v1/courses', headers: $as)->assertStatus(200)->json('items.0'), 'The list gives each course whole.');
    }

    public function test_a_course_sets_what_it_refreshes_whole_moving_each_from_the_course_that_refreshed_it_and_asking_to_manage_certifications(): void
    {
        $admin = $this->keeper();
        $manages = [Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::CertificationsCertificationView];
        [, $as] = $this->signedIn([...$manages, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        [, $courseAdmin] = $this->signedIn($manages);
        $other = $this->courses->forMembers()->public_id;
        $saw = $this->certification($admin, ['name' => 'B saw', 'refresherCourseId' => $other]);
        $guard = $this->certification($admin, ['name' => 'A guard']);

        $made = $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Saw refresher', 'refreshedCertificationIds' => [$saw, $guard]], [...$as, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])
            ->assertStatus(201)
            ->assertJsonPath('refreshedCertifications', [['id' => $guard, 'name' => 'A guard'], ['id' => $saw, 'name' => 'B saw']]);
        $course = (string) $made->json('id');
        $this->callOperation('GET', '/api/v1/courses/'.$other, headers: $as)->assertStatus(200)->assertJsonPath('refreshedCertifications', []);

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['refreshedCertificationIds' => [$saw]], $as)->assertStatus(200)
            ->assertJsonPath('refreshedCertifications.*.id', [$saw]);
        $this->assertNull($this->stored(Certification::class)->where('public_id', $guard)->value('refresher_course_id'), 'One not named is refreshed by no course.');
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['refreshedCertificationIds' => []], $courseAdmin)->assertStatus(403)
            ->assertJsonPath('error.permission', 'certifications.certification.edit')->assertJsonStructure(['error' => ['fields' => ['refreshedCertificationIds']]]);
        $this->assertNotNull($this->stored(Certification::class)->where('public_id', $saw)->value('refresher_course_id'), 'Nothing is changed.');
    }

    public function test_choosing_what_a_course_grants_asks_the_permission_to_manage_certifications_and_requiring_one_it_grants_is_refused(): void
    {
        $admin = $this->keeper();
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::CertificationsCertificationView]);
        $course = $this->courses->forMembers()->public_id;
        $grants = $this->certification($admin, ['courseId' => $course]);
        $other = $this->certification($admin);
        $deleted = $this->certification($admin);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$deleted, headers: $admin)->assertStatus(200);

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['name' => 'Not kept', 'grantedCertificationIds' => [$other]], $as)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certification.edit')
            ->assertJsonStructure(['error' => ['fields' => ['grantedCertificationIds']]]);
        $this->assertNotSame('Not kept', $this->stored(Course::class)->where('public_id', $course)->value('name'), 'Nothing of the change is made.');
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['requiredCertificationIds' => [$grants]], $as)->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['requiredCertificationIds']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['requiredCertificationIds' => [$deleted]], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['requiredCertificationIds']]]);

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['requiredCertificationIds' => [$other]], $as)->assertStatus(200)
            ->assertJsonPath('requiredCertifications.*.id', [$other])->assertJsonPath('grantedCertifications.*.id', [$grants]);
    }

    public function test_a_certification_a_course_requires_is_not_deleted_and_one_a_course_only_grants_is(): void
    {
        $admin = $this->keeper();
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::CertificationsCertificationView]);
        $course = $this->courses->forMembers()->public_id;
        $required = $this->certification($admin);
        $granted = $this->certification($admin, ['courseId' => $course]);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['requiredCertificationIds' => [$required]], $as)->assertStatus(200);

        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$required, headers: $admin)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse')
            ->assertJsonPath('error.message', 'A course still requires this certification before registering. Remove it from what the course requires first.');
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$granted, headers: $admin)->assertStatus(200);
        $this->assertNotNull($this->stored(Certification::class)->where('public_id', $granted)->value('course_id'), 'One a course only grants keeps its course.');
    }

    public function test_a_certification_is_not_given_a_course_that_requires_it(): void
    {
        $admin = $this->keeper();
        [, $as] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView, Permission::CertificationsCertificationView]);
        $course = $this->courses->forMembers()->public_id;
        $required = $this->certification($admin);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course, ['requiredCertificationIds' => [$required]], $as)->assertStatus(200);

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$required, ['courseId' => $course], $admin)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields', ['courseId' => 'That course requires this certification, so it cannot also grant it.']);
        $this->assertNull($this->stored(Certification::class)->where('public_id', $required)->value('course_id'));
    }

    public function test_a_caller_who_may_not_read_certifications_is_given_a_courses_by_their_names(): void
    {
        $admin = $this->keeper();
        [, $as] = $this->signedIn([Permission::EventsCourseView]);
        $course = $this->courses->forMembers()->public_id;
        $certification = $this->certification($admin, ['courseId' => $course, 'refresherCourseId' => $course]);

        // A certification a course names is a reference, given with the course whatever the caller reads of certifications (SEC-10).
        $response = $this->callOperation('GET', '/api/v1/courses/'.$course, headers: $as)->assertStatus(200);
        $this->assertSame([$certification], array_column((array) $response->json('grantedCertifications'), 'id'));
        $this->assertSame([$certification], array_column((array) $response->json('refreshedCertifications'), 'id'));
    }

    /**
     * The headers of an admin who keeps the certifications.
     *
     * @return array<string, string>
     */
    private function keeper(): array
    {
        return $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView])[1];
    }

    /**
     * Define a certification through the operation.
     *
     * @param  array<string, string>  $as  The headers of who defines it.
     * @param  array<string, mixed>  $fields  Its fields beside a name of its own.
     * @return string Its id.
     */
    private function certification(array $as, array $fields = []): string
    {
        return (string) $this->callOperationFromRead('POST', '/api/v1/certifications', ['name' => 'Certification '.$this->unknownId()->value, ...$fields], $as)->assertStatus(201)->json('id');
    }
}
