<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Programs\Program;
use App\Services\Programs\ProgramCertifications;

/**
 * A program's certifications, seen and set from the program: what it grants, refreshes and requires, each the caller
 * may see, set whole with the permission to manage certifications, and never requiring one it grants (CERT-1, CERT-3,
 * CERT-5, PRM-5).
 */
final class ProgramCertificationsTest extends ProgramsTestCase
{
    public function test_a_program_sets_what_it_grants_and_requires_whole_and_answers_them_with_what_it_refreshes(): void
    {
        $admin = $this->keeper();
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $other = $this->programs->forMembers()->public_id;
        $saw = $this->certification($admin, ['name' => 'B saw', 'programId' => $other]);
        $guard = $this->certification($admin, ['name' => 'A guard']);
        $shop = $this->certification($admin, ['name' => 'Shop safety']);

        $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Saw class', 'grantedCertificationIds' => [$saw, $guard], 'requiredCertificationIds' => [$shop]], [...$as, 'Idempotency-Key' => 'program-'.self::idempotencyKey()])
            ->assertStatus(201)
            ->assertJsonPath('grantedCertifications', [['id' => $guard, 'name' => 'A guard'], ['id' => $saw, 'name' => 'B saw']])
            ->assertJsonPath('requiredCertifications', [['id' => $shop, 'name' => 'Shop safety']])
            ->assertJsonPath('refreshedCertifications', []);
        $program = (string) $made->json('id');
        $this->callOperation('GET', '/api/v1/programs/'.$other, headers: $as)->assertStatus(200)->assertJsonPath('grantedCertifications', []);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$shop, ['refresherProgramId' => $program], $admin)->assertStatus(200);

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['grantedCertificationIds' => [$saw], 'requiredCertificationIds' => []], $as)->assertStatus(200)
            ->assertJsonPath('grantedCertifications.*.id', [$saw])
            ->assertJsonPath('requiredCertifications', [])
            ->assertJsonPath('refreshedCertifications', [['id' => $shop, 'name' => 'Shop safety']]);
        $this->assertNull($this->stored(Certification::class)->where('public_id', $guard)->value('program_id'), 'One not named grants by no program.');
        $this->assertArrayHasKey('requiredCertifications', (array) $this->callOperation('GET', '/api/v1/programs?type=class', headers: $as)->assertStatus(200)->json('items.0'), 'The list gives each class program whole.');
    }

    public function test_a_program_sets_what_it_refreshes_whole_moving_each_from_the_program_that_refreshed_it_and_asking_to_manage_certifications(): void
    {
        $admin = $this->keeper();
        $manages = [Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::CertificationsCertificationView];
        [, $as] = $this->signedIn([...$manages, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        [, $programAdmin] = $this->signedIn($manages);
        $other = $this->programs->forMembers()->public_id;
        $saw = $this->certification($admin, ['name' => 'B saw', 'refresherProgramId' => $other]);
        $guard = $this->certification($admin, ['name' => 'A guard']);

        $made = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Saw refresher', 'refreshedCertificationIds' => [$saw, $guard]], [...$as, 'Idempotency-Key' => 'program-'.self::idempotencyKey()])
            ->assertStatus(201)
            ->assertJsonPath('refreshedCertifications', [['id' => $guard, 'name' => 'A guard'], ['id' => $saw, 'name' => 'B saw']]);
        $program = (string) $made->json('id');
        $this->callOperation('GET', '/api/v1/programs/'.$other, headers: $as)->assertStatus(200)->assertJsonPath('refreshedCertifications', []);

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['refreshedCertificationIds' => [$saw]], $as)->assertStatus(200)
            ->assertJsonPath('refreshedCertifications.*.id', [$saw]);
        $this->assertNull($this->stored(Certification::class)->where('public_id', $guard)->value('refresher_program_id'), 'One not named is refreshed by no program.');
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['refreshedCertificationIds' => []], $programAdmin)->assertStatus(403)
            ->assertJsonPath('error.permission', 'certifications.certification.edit')->assertJsonStructure(['error' => ['fields' => ['refreshedCertificationIds']]]);
        $this->assertNotNull($this->stored(Certification::class)->where('public_id', $saw)->value('refresher_program_id'), 'Nothing is changed.');
    }

    public function test_choosing_what_a_program_grants_asks_the_permission_to_manage_certifications_and_requiring_one_it_grants_is_refused(): void
    {
        $admin = $this->keeper();
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::CertificationsCertificationView]);
        $program = $this->programs->forMembers()->public_id;
        $grants = $this->certification($admin, ['programId' => $program]);
        $other = $this->certification($admin);
        $deleted = $this->certification($admin);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$deleted, headers: $admin)->assertStatus(200);

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['name' => 'Not kept', 'grantedCertificationIds' => [$other]], $as)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certification.edit')
            ->assertJsonStructure(['error' => ['fields' => ['grantedCertificationIds']]]);
        $this->assertNotSame('Not kept', $this->stored(Program::class)->where('public_id', $program)->value('name'), 'Nothing of the change is made.');
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['requiredCertificationIds' => [$grants]], $as)->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['requiredCertificationIds']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['requiredCertificationIds' => [$deleted]], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['requiredCertificationIds']]]);

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['requiredCertificationIds' => [$other]], $as)->assertStatus(200)
            ->assertJsonPath('requiredCertifications.*.id', [$other])->assertJsonPath('grantedCertifications.*.id', [$grants]);
    }

    public function test_a_certification_a_program_requires_is_not_deleted_and_one_a_program_only_grants_is(): void
    {
        $admin = $this->keeper();
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::CertificationsCertificationView]);
        $program = $this->programs->forMembers()->public_id;
        $required = $this->certification($admin);
        $granted = $this->certification($admin, ['programId' => $program]);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['requiredCertificationIds' => [$required]], $as)->assertStatus(200);

        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$required, headers: $admin)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse')
            ->assertJsonPath('error.message', 'A program still requires this certification before registering. Remove it from what the program requires first.');
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$granted, headers: $admin)->assertStatus(200);
        $this->assertNotNull($this->stored(Certification::class)->where('public_id', $granted)->value('program_id'), 'One a program only grants keeps its program.');
    }

    public function test_a_certification_is_not_given_a_program_that_requires_it(): void
    {
        $admin = $this->keeper();
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::CertificationsCertificationView]);
        $program = $this->programs->forMembers()->public_id;
        $required = $this->certification($admin);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program, ['requiredCertificationIds' => [$required]], $as)->assertStatus(200);

        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$required, ['programId' => $program], $admin)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields', ['programId' => 'That program requires this certification, so it cannot also grant it.']);
        $this->assertNull($this->stored(Certification::class)->where('public_id', $required)->value('program_id'));
    }

    public function test_a_certification_is_not_given_a_program_that_grants_the_most_already(): void
    {
        $admin = $this->keeper();
        $program = $this->programs->forMembers()->public_id;
        for ($made = 0; $made < ProgramCertifications::MOST_GRANTED; $made++) {
            $this->certification($admin, ['programId' => $program]);
        }
        $other = $this->certification($admin);

        $this->callOperationFromRead('POST', '/api/v1/certifications', ['name' => 'Certification '.$this->unknownId()->value, 'programId' => $program], $admin)->assertStatus(400)
            ->assertJsonPath('error.fields', ['programId' => 'That program grants 25 certifications already, the most it can. Take one off the program first.']);
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$other, ['programId' => $program], $admin)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertNull($this->stored(Certification::class)->where('public_id', $other)->value('program_id'));
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$other, ['refresherProgramId' => $program], $admin)->assertStatus(200);
    }

    public function test_a_caller_who_may_not_read_certifications_is_given_a_programs_by_their_names(): void
    {
        $admin = $this->keeper();
        [, $as] = $this->signedIn([Permission::EventsProgramView]);
        $program = $this->programs->forMembers()->public_id;
        $certification = $this->certification($admin, ['programId' => $program, 'refresherProgramId' => $program]);

        // A certification a program names is a reference, given with the program whatever the caller reads of certifications (SEC-10).
        $response = $this->callOperation('GET', '/api/v1/programs/'.$program, headers: $as)->assertStatus(200);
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
