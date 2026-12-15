<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\Permission;
use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\Programs\ProgramInstructors;
use App\Support\ActedBy;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A program's list of instructors (docs/design.md CERT-11, CERT-4, CERT-9): the people who hold the
 * certification it names for its teachers, current or due for renewal. Adding one grants it by hand and
 * makes the certification first, once; taking one off revokes it with a reason. Each asks of the caller
 * what managing the program, granting or revoking that certification, and defining one, ask. The
 * certification is not deleted while the program names it, retired or not, and no program, this one among
 * them, grants, refreshes or requires it. A retired program takes nobody new and still lets one go. The
 * list and the program's read keep to the people and the certifications the caller may see. Where the
 * certification of its teachers requires an ID check, adding a person asks it, as every grant does (CERT-15).
 */
final class ProgramInstructorsTest extends ProgramsTestCase
{
    public function test_a_caller_who_may_adds_an_instructor_making_the_certification_once_lists_them_by_name_and_takes_one_off(): void
    {
        [$admin, $as] = $this->programAdmin();
        $program = $this->programs->forMembers();
        $avery = $this->people->person(name: 'Avery Example');
        $blake = $this->people->person(name: 'Blake Example');

        $this->callOperation('GET', $this->listOf($program), headers: $as)->assertStatus(200)->assertJsonPath('items', [])->assertJsonPath('nextCursor', null);
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $blake->public_id], $as)->assertStatus(200)->assertJsonPath('person.id', $blake->public_id)->assertJsonPath('person.name', 'Blake Example')->assertJsonPath('active', true);
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $avery->public_id], $as)->assertStatus(200);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'))->firstOrFail();
        $this->assertSame('Instructor: '.$program->name, $certification->name);
        $this->assertNull($certification->area_id);
        $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $as)->assertStatus(200)->assertJsonPath('instructorCertification', ['id' => $certification->public_id, 'name' => $certification->name]);
        $this->callOperation('GET', $this->listOf($program), headers: $as)->assertStatus(200)
            ->assertJsonPath('items', [['person' => ['id' => $avery->public_id, 'name' => 'Avery Example'], 'active' => true], ['person' => ['id' => $blake->public_id, 'name' => 'Blake Example'], 'active' => true]]);

        $grants = $this->stored(CertificationGrant::class)->count();
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $avery->public_id], $as)->assertStatus(200)->assertJsonPath('person.id', $avery->public_id);
        $this->assertSame($grants, $this->stored(CertificationGrant::class)->count(), 'One on the list already is answered as they stand.');
        $this->assertSame(1, $this->stored(Certification::class)->where('name', 'Instructor: '.$program->name)->count());
        $this->assertSame($admin->id, $this->stored(CertificationGrant::class)->orderByDesc('id')->value('granted_by_person_id'));

        $this->callOperationFromRead('DELETE', $this->pathOf($program, $avery), headers: $as)->assertStatus(204);
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $avery->id)->where('certification_id', $certification->id)->sole();
        $this->assertSame("Taken off the program's instructors", $holding->revocation_reason);
        $this->assertSame($admin->id, $holding->revoked_by_person_id);
        $this->callOperation('GET', $this->listOf($program), headers: $as)->assertStatus(200)->assertJsonPath('items.*.person.id', [$blake->public_id]);
        $this->callOperationFromRead('DELETE', $this->pathOf($program, $avery), headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_where_the_certification_of_its_teachers_has_a_requirement_adding_one_asks_it(): void
    {
        [$admin, $as] = $this->programAdmin();
        $program = $this->programs->forMembers();
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $this->people->person()->public_id], $as)->assertStatus(200);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'))->firstOrFail();
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['requirements' => [['type' => 'identityCheck']]], $as)->assertStatus(200);
        $person = $this->people->person();

        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $person->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'requirementsNotMet');

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
        $this->actors->actAs(FakeActorContext::person());
        $this->app->make(IdentityChecks::class)->record($person, IdentityDocumentType::Passport, ActedBy::person($admin));
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $person->public_id], $as)->assertStatus(200)->assertJsonPath('person.id', $person->public_id);
    }

    public function test_a_caller_who_manages_the_program_but_may_not_grant_is_refused_and_nothing_is_made(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::MembersPersonView]);
        $program = $this->programs->forMembers();
        $person = $this->people->person();

        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $person->public_id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'), 'No certification is made.');

        [, $admin] = $this->programAdmin();
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $this->people->person()->public_id], $admin)->assertStatus(200);
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $person->public_id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certificationHolding.create');
        $this->assertFalse($this->stored(CertificationHolding::class)->where('person_id', $person->id)->exists());
    }

    public function test_a_caller_who_may_grant_but_does_not_manage_the_program_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramInstructorView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView]);
        $program = $this->programs->forMembers();
        $person = $this->people->person();
        [, $admin] = $this->programAdmin();
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $person->public_id], $admin)->assertStatus(200);

        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $this->people->person()->public_id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('DELETE', $this->pathOf($program, $person), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $this->listOf($program), headers: $as)->assertStatus(200)->assertJsonPath('items.*.person.id', [$person->public_id]);
    }

    public function test_a_holding_expired_or_revoked_is_not_on_the_list(): void
    {
        [, $as] = $this->programAdmin();
        $program = $this->programs->forMembers();
        $kept = $this->people->person(name: 'Avery Example');
        $revoked = $this->people->person(name: 'Blake Example');
        $expired = $this->people->person(name: 'Casey Example');
        $instructors = $this->app->make(ProgramInstructors::class);
        $this->assertTrue($instructors->add(null, $program, $expired));
        $certification = $this->stored(Certification::class)->whereKey($program->instructor_certification_id)->firstOrFail();
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['validityDays' => 10, 'renewalOpensDays' => 0], $as)->assertStatus(200);
        $this->travelTo(now()->addDays(8));
        $this->assertTrue($instructors->add(null, $program, $kept));
        $this->assertTrue($instructors->add(null, $program, $revoked));
        [, $as] = $this->programAdmin();
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $revoked->id)->sole();
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$holding->public_id.'/revoke', ['reason' => 'Unsafe at the machine.'], $as)->assertStatus(200);
        $this->travelTo(now()->addDays(4));
        [, $as] = $this->programAdmin();

        $this->callOperation('GET', $this->listOf($program), headers: $as)->assertStatus(200)->assertJsonPath('items.*.person.id', [$kept->public_id]);
        $this->travelBack();
    }

    public function test_the_certification_of_a_program_s_teachers_is_not_deleted_nor_named_by_another_program(): void
    {
        [, $as] = $this->programAdmin();
        $program = $this->programs->forMembers();
        $other = $this->programs->forMembers();
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $this->people->person()->public_id], $as)->assertStatus(200);
        $certification = (string) $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'))->value('public_id');

        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$certification, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$other->public_id, ['grantedCertificationIds' => [$certification]], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification, ['programId' => $other->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->assertNull($this->stored(Certification::class)->where('public_id', $certification)->value('retired_at'));
    }

    public function test_no_program_this_one_among_them_grants_refreshes_or_requires_the_certification_of_its_teachers(): void
    {
        [, $as] = $this->programAdmin();
        $program = $this->programs->forMembers();
        $other = $this->programs->forMembers();
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $this->people->person()->public_id], $as)->assertStatus(200);
        $certification = (string) $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'))->value('public_id');

        foreach ([$program, $other] as $which) {
            $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$which->public_id, ['grantedCertificationIds' => [$certification]], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
            $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$which->public_id, ['requiredCertificationIds' => [$certification]], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
            $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification, ['programId' => $which->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
            $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification, ['refresherProgramId' => $which->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        }
        $stored = $this->stored(Certification::class)->where('public_id', $certification)->firstOrFail();
        $this->assertNull($stored->program_id);
        $this->assertNull($stored->refresher_program_id);
    }

    public function test_a_retired_program_takes_no_new_instructor_lets_one_go_and_keeps_its_certification(): void
    {
        [, $as] = $this->programAdmin();
        $program = $this->programs->forMembers();
        $kept = $this->people->person();
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $kept->public_id], $as)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/programs/'.$program->public_id, headers: $as)->assertSuccessful();
        $certification = (string) $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'))->value('public_id');
        $newcomer = $this->people->person();

        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $newcomer->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields', ['programId' => 'No program in use has that id.']);
        $this->assertFalse($this->stored(CertificationHolding::class)->where('person_id', $newcomer->id)->exists());
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$certification, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'certificationInUse');
        $this->assertNull($this->stored(Certification::class)->where('public_id', $certification)->value('retired_at'));
        $this->callOperationFromRead('DELETE', $this->pathOf($program, $kept), headers: $as)->assertStatus(204);
        $this->callOperation('GET', $this->listOf($program), headers: $as)->assertStatus(200)->assertJsonPath('items', []);

        $fresh = $this->programs->forMembers();
        $this->callOperationFromRead('DELETE', '/api/v1/programs/'.$fresh->public_id, headers: $as)->assertSuccessful();
        $this->callOperationFromRead('POST', $this->listOf($fresh), ['personId' => $newcomer->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertNull($this->stored(Program::class)->whereKey($fresh->id)->value('instructor_certification_id'), 'A retired program is made no certification.');
    }

    public function test_the_list_names_every_instructor_to_a_reader_of_instructors_a_page_at_a_time(): void
    {
        $program = $this->programs->forMembers();
        $instructors = $this->app->make(ProgramInstructors::class);
        $this->assertTrue($instructors->add(null, $program, $this->people->person(name: 'Avery Example')));
        $this->assertTrue($instructors->add(null, $program, $this->people->person(name: 'Blake Example')));
        [, $naming] = $this->programAdmin();
        [, $blind] = $this->signedIn([Permission::EventsProgramView, Permission::EventsProgramInstructorView]);

        $this->callOperation('GET', $this->listOf($program).'?limit=1', headers: $naming)->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('items.0.person.name', 'Avery Example');
        $page = $this->callOperation('GET', $this->listOf($program).'?limit=1', headers: $blind)->assertStatus(200)->assertJsonPath('items.0.person.name', 'Avery Example');
        $this->assertIsString($page->json('nextCursor'), 'An instructor is read by the list\'s own permission.');
    }

    public function test_the_program_s_read_names_the_certification_of_its_teachers_to_whoever_reads_every_program_and_never_one_deleted(): void
    {
        [, $as] = $this->programAdmin();
        $program = $this->programs->forMembers();
        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $this->people->person()->public_id], $as)->assertStatus(200);
        $certification = $this->stored(Certification::class)->whereKey($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'))->firstOrFail();
        [, $programViewer] = $this->signedIn([Permission::EventsProgramView]);
        $read = '/api/v1/programs/'.$program->public_id;

        $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('instructorCertification.id', $certification->public_id);
        // A reference, given with the program to a caller who reads every program, whatever they read of certifications (SEC-10).
        $this->callOperation('GET', $read, headers: $programViewer)->assertStatus(200)->assertJsonPath('instructorCertification.id', $certification->public_id);

        $this->actors->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static fn (): bool => $certification->forceFill(['retired_at' => now()])->save()));
        $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('instructorCertification', null);
    }

    public function test_a_caller_who_manages_the_program_and_may_not_revoke_is_refused_and_the_holding_stands(): void
    {
        $program = $this->programs->forMembers();
        $person = $this->people->person();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $person));
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::EventsProgramInstructorView, Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView]);

        $this->callOperationFromRead('DELETE', $this->pathOf($program, $person), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certificationHolding.revoke');
        $this->assertNull($this->stored(CertificationHolding::class)->where('person_id', $person->id)->sole()->revoked_at);
    }

    public function test_the_first_addition_by_a_caller_who_may_grant_and_may_not_define_is_refused_and_nothing_is_made(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::EventsProgramInstructorView, Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView]);
        $program = $this->programs->forMembers();
        $certifications = $this->stored(Certification::class)->count();

        $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $this->people->person()->public_id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certification.create');
        $this->assertNull($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'));
        $this->assertSame($certifications, $this->stored(Certification::class)->count());
    }

    public function test_adding_or_removing_a_person_the_caller_may_not_name_is_refused_as_nobody(): void
    {
        $program = $this->programs->forMembers();
        $listed = $this->people->person();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $listed));
        [, $as] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::EventsProgramInstructorView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke]);
        $nobody = '/api/v1/programs/'.$program->public_id.'/instructors/'.$this->unknownId()->value;
        $unseen = $this->people->person();

        $added = $this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $unseen->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertSame($this->callOperationFromRead('POST', $this->listOf($program), ['personId' => $this->unknownId()->value], $as)->assertStatus(422)->json('error'), $added->json('error'));
        $removed = $this->callOperationFromRead('DELETE', $this->pathOf($program, $listed), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($this->callOperationFromRead('DELETE', $nobody, headers: $as)->assertStatus(403)->json('error'), $removed->json('error'));
        $this->assertFalse($this->stored(CertificationHolding::class)->where('person_id', $unseen->id)->exists());
        $this->assertNull($this->stored(CertificationHolding::class)->where('person_id', $listed->id)->sole()->revoked_at);
    }

    /**
     * An admin who manages programs, defines, grants and revokes certifications and sees people's names.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function programAdmin(): array
    {
        return $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::EventsProgramInstructorView, Permission::CertificationsCertificationView, Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView]);
    }

    /**
     * The path of one person on a program's list.
     *
     * @param  Program  $program  The program.
     * @param  Person  $person  The person.
     */
    private function pathOf(Program $program, Person $person): string
    {
        return '/api/v1/programs/'.$program->public_id.'/instructors/'.$person->public_id;
    }

    /**
     * The path of a program's list.
     *
     * @param  Program  $program  The program.
     */
    private function listOf(Program $program): string
    {
        return '/api/v1/programs/'.$program->public_id.'/instructors';
    }
}
