<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Programs\RosterScope;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Access\PlaceRequirements;
use App\Services\Certifications\Certifications;
use App\Support\Certifications\CertificationChange;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Requirements\RequirementToSet;
use Database\Fixtures\AreaFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Programs\StudentsTestCase;
use Tests\Support\Agreements\TestAgreements;

/**
 * An instructor reads what a certification requires of a person through the program's instructor certification
 * (docs/design.md CERT-15, PRM-5, CERT-11, MEM-22), as the onboarding tool's guide does. Carrying the permission
 * to grant within the program alone, they read it for the certification their program grants, for a member who
 * has not completed the program and for a registrant of their class, and another program's certification is not
 * found. Carrying a step of the tool that acts on the person, the ID check, without the permission to grant,
 * they read for their students only what the tool grants opened for their program, naming no certification, and
 * are shown whether a requirement is met only where they may act on its step; naming a certification, or another
 * program, is answered as one not there. A person who completed the program is outside their reach either way and
 * does not exist. The clock stands still.
 */
final class InstructorPersonRequirementsTest extends StudentsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_an_instructor_reads_their_programs_certification_for_their_students_and_nothing_else(): void
    {
        [$session, $program, $orientation] = $this->scopedClass(RosterScope::NotCompleted);
        $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->change($orientation, new CertificationChange(requirements: [new RequirementToSet(RequirementType::IdentityCheck)])));
        $guide = $this->member(null);
        $this->teach($session, [$guide]);
        $this->carries($program, [Permission::CertificationsCertificationView, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingView]);
        $waiting = $this->member(null);
        $registrant = $this->member(null);
        $this->registered($session, $registrant);
        $completed = $this->member(null);
        $this->holds($completed, $orientation);
        $elsewhere = $this->certificationOf($this->programOf($this->aClass()));
        $as = $this->live($guide);

        foreach (['a member waiting' => $waiting, 'a registrant of their class' => $registrant] as $who => $person) {
            $read = $this->read($as, $person, $orientation);
            $this->assertSame(200, $read->getStatusCode(), $who.': '.$read->getContent());
            $this->assertSame([$person->public_id, $orientation->public_id], [$read->json('person.id'), $read->json('items.0.from.id')], $who);
        }
        $this->read($as, $waiting, $elsewhere)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->read($as, $completed, $orientation)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_an_instructor_who_checks_ids_and_may_not_grant_reads_only_what_their_program_grants_and_is_shown_only_the_step_they_act_on(): void
    {
        [$session, $program, $orientation] = $this->scopedClass(RosterScope::NotCompleted);
        $agreement = $this->app->make(TestAgreements::class)->create('Agreement '.bin2hex(random_bytes(3)), 'The text.');
        $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->change($orientation, new CertificationChange(requirements: [
            new RequirementToSet(RequirementType::IdentityCheck), new RequirementToSet(RequirementType::Agreement, $agreement), new RequirementToSet(RequirementType::Credential, accepts: CredentialAccepts::Either),
        ])));
        $guide = $this->member(null);
        $this->teach($session, [$guide]);
        $this->carries($program, [Permission::MembersIdentityCheckCreate, Permission::MembersIdentityCheckView]);
        $waiting = $this->member(null);
        $completed = $this->member(null);
        $this->holds($completed, $orientation);
        $elsewhere = $this->programOf($this->aClass());
        $as = $this->live($guide);

        $this->grant($as, $waiting, $orientation)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $tool = $this->tool($as, $waiting, $program)->assertStatus(200);
        $this->assertSame([$orientation->public_id], array_column((array) $tool->json('certifications'), 'id'));
        $this->assertSame([['identityCheck', false], ['agreement', null], ['credential', null]], array_map(static fn (array $item): array => [$item['type'], $item['met']], (array) $tool->json('items')), 'Met only where they act on the step.');
        $this->assertSame([[$orientation->public_id]], array_values(array_unique(array_map(static fn (array $item): array => array_column($item['certifications'], 'id'), (array) $tool->json('items')), SORT_REGULAR)));
        $named = $this->read($as, $waiting, $orientation)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certificationHolding.create');
        $this->assertSame($named->json('error'), $this->read($as, $waiting, $this->certificationOf($elsewhere))->json('error'), 'Naming a certification is the grant\'s read, which tells nothing of the one named.');
        $other = $this->tool($as, $waiting, $elsewhere)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertSame(['programId'], array_keys((array) $other->json('error.fields')));
        $this->tool($as, $completed, $program)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->tool($this->live($this->member(null)), $waiting, $program)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_an_instructor_with_no_program_named_reads_what_entering_requires_shown_only_their_step(): void
    {
        [$session, $program, $orientation] = $this->scopedClass(RosterScope::NotCompleted);
        $details = $this->app->make(AreaFixture::class)->area('Entering area '.bin2hex(random_bytes(3)));
        $area = $this->stored(Area::class)->where('public_id', $details->id)->sole();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(PlaceRequirements::class)->setForArea($area, [['certificationId' => $orientation->public_id, 'required' => true]], [
            ['type' => RequirementType::IdentityCheck, 'documentId' => null, 'accepts' => null], ['type' => RequirementType::Credential, 'documentId' => null, 'accepts' => CredentialAccepts::AccessCard],
        ]));
        $guide = $this->member(null);
        $this->teach($session, [$guide]);
        $this->carries($program, [Permission::MembersIdentityCheckCreate, Permission::MembersIdentityCheckView]);
        $waiting = $this->member(null);

        $tool = $this->callOperation('GET', '/api/v1/people/'.$waiting->public_id.'/requirements', headers: $this->live($guide))->assertStatus(200);

        $this->assertContains($orientation->public_id, array_column((array) $tool->json('certifications'), 'id'));
        $ours = array_values(array_filter((array) $tool->json('items'), static fn (array $item): bool => in_array($orientation->public_id, array_column($item['certifications'], 'id'), true)));
        $this->assertSame([['identityCheck', false], ['credential', null]], array_map(static fn (array $item): array => [$item['type'], $item['met']], $ours));
    }

    public function test_a_program_the_instructor_teaches_and_the_person_is_no_student_through_is_not_there(): void
    {
        [$session, $program, $orientation] = $this->scopedClass(RosterScope::NotCompleted, idCheck: true);
        [$other, $otherProgram] = $this->scopedClass(RosterScope::Registered);
        $guide = $this->member(null);
        $this->teach($session, [$guide]);
        $this->teach($other, [$guide]);
        $this->carries($program, [Permission::MembersIdentityCheckCreate, Permission::MembersIdentityCheckView]);
        $waiting = $this->member(null);
        $as = $this->live($guide);

        $this->tool($as, $waiting, $program)->assertStatus(200);
        $refused = $this->tool($as, $waiting, $otherProgram)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $unknown = $this->callOperation('GET', '/api/v1/people/'.$waiting->public_id.'/requirements?programId='.bin2hex(random_bytes(PublicId::LENGTH / 2)), headers: $as)->assertStatus(422);
        $this->assertSame($unknown->json('error'), $refused->json('error'), 'Answered as a program that is not there.');
    }

    /**
     * Grant a certification to a person.
     *
     * @param  array<string, string>  $as  Who grants.
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     * @return TestResponse<Response>
     */
    private function grant(array $as, Person $person, Certification $certification): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/certificationHoldings', ['certificationId' => $certification->public_id], $as);
    }

    /**
     * Read what a certification requires of a person.
     *
     * @param  array<string, string>  $as  Who reads.
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     * @return TestResponse<Response>
     */
    private function read(array $as, Person $person, Certification $certification): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/requirements?certificationId='.$certification->public_id, headers: $as);
    }

    /**
     * Read what the onboarding tool grants a person, opened for a program.
     *
     * @param  array<string, string>  $as  Who reads.
     * @param  Person  $person  The person.
     * @param  Program  $program  The program the tool is opened for.
     * @return TestResponse<Response>
     */
    private function tool(array $as, Person $person, Program $program): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/requirements?programId='.$program->public_id, headers: $as);
    }
}
