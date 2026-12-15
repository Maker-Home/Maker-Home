<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Programs\RosterScope;
use App\Models\AccessCards\AccessCard;
use App\Models\Certifications\Certification;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The program limit reaching people (docs/design.md PRM-5, EVT-1, MEM-18, MEM-22, CERT-11), through a guide
 * built on the samples' shape: a member who holds no role, on the list of instructors of a program whose
 * roster scope is `notCompleted` and that grants an orientation requiring an ID check, whose instructor
 * certification carries, within the program, certifications at edit and recording and reading ID checks.
 * The guide records a check, lists checks and grants the orientation for a member who has not completed it
 * and is in no class, and for a registrant of their class; and for nobody else. Nothing of members by level
 * comes with it, nor anything the certification does not carry, and revoking it ends every step at the next
 * call. A role held limited to the program by a person who is no instructor of it reaches nobody by the four
 * permissions about a person; held by the guide, it reaches their students. The photo step is not
 * exercised: the private photo's permission is not limited to a program. The clock stands still.
 */
final class ProgramLimitStudentsTest extends StudentsTestCase
{
    /** The four permissions about a person that may be limited to a program. */
    private const array FOUR_STEPS_OF_A_PERSON = [Permission::MembersIdentityCheckCreate, Permission::MembersIdentityCheckView, Permission::AccessAccessCardView, Permission::AccessAccessCardCreate];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_the_guide_checks_lists_and_grants_for_a_member_waiting_and_a_registrant_and_for_nobody_else(): void
    {
        [, $session, $orientation, $guide] = $this->guided();
        $waiting = $this->member(null);
        $registrant = $this->member(null);
        $this->registered($session, $registrant);
        $completed = $this->member(null);
        $this->holds($completed, $orientation);
        $as = $this->live($guide);

        foreach (['a member waiting' => $waiting, 'a registrant of their class' => $registrant] as $who => $person) {
            $this->assertSame(201, $this->recordCheck($person, $as)->getStatusCode(), $who);
            $this->assertCount(1, (array) $this->callOperation('GET', $this->path($person, 'identityChecks'), headers: $as)->assertStatus(200)->json('items'), $who);
            $granted = $this->grant($person, $orientation, $as);
            $this->assertSame(200, $granted->getStatusCode(), $who.': '.$granted->getContent());
        }
        $this->recordCheck($completed, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $this->path($completed, 'identityChecks'), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->grant($completed, $orientation, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_members_at_view_and_what_the_certification_does_not_carry_are_not_held(): void
    {
        [$program, , , $guide] = $this->guided();
        $waiting = $this->member(null);
        $laserCutter = $this->certificationOf($this->programOf($this->aClass()));
        $as = $this->live($guide);

        $refused = [
            'memberships' => $this->callOperation('GET', $this->path($waiting, 'memberships'), headers: $as),
            'activity' => $this->callOperation('GET', $this->path($waiting, 'activity'), headers: $as),
            'agreements' => $this->callOperation('GET', $this->path($waiting, 'agreements'), headers: $as),
            'recurring items' => $this->callOperation('GET', $this->path($waiting, 'recurringItems'), headers: $as),
            'the name changed' => $this->callOperation('PATCH', '/api/v1/people/'.$waiting->public_id, ['displayName' => 'Renamed'], $this->withTagOf('/api/v1/people/'.$waiting->public_id, $as)),
            'the contact changed' => $this->callOperation('PATCH', '/api/v1/people/'.$waiting->public_id, ['phone' => '+15555550100'], $this->withTagOf('/api/v1/people/'.$waiting->public_id, $as)),
            'a signature request' => $this->callOperation('POST', $this->path($waiting, 'signatureRequests'), ['documentType' => 'agreement'], [...$as, 'Idempotency-Key' => 'request-'.$this->unknownId()->value]),
            'another program\'s certification granted' => $this->grant($waiting, $laserCutter, $as),
            'a guide added' => $this->callOperation('POST', '/api/v1/programs/'.$program->public_id.'/instructors', ['personId' => $this->member(null)->public_id], [...$as, 'Idempotency-Key' => 'guide-'.$this->unknownId()->value]),
        ];

        foreach ($refused as $what => $response) {
            $this->assertGreaterThanOrEqual(400, $response->getStatusCode(), "Refused: {$what}.");
        }
        $read = (array) $this->readPerson($waiting, $as)->assertStatus(200)->json();
        foreach (['memberships', 'status', 'email', 'phone'] as $field) {
            $this->assertArrayNotHasKey($field, $read, "{$field} is left out.");
        }
    }

    public function test_after_revoking_the_guides_certification_each_step_is_refused_at_the_next_call(): void
    {
        [$program, , $orientation, $guide] = $this->guided();
        $waiting = $this->member(null);
        $as = $this->live($guide);
        $this->callOperation('GET', $this->path($waiting, 'identityChecks'), headers: $as)->assertStatus(200);

        $this->unlisted($program, $guide);

        $this->assertGreaterThanOrEqual(400, $this->recordCheck($waiting, $as)->getStatusCode());
        $this->assertGreaterThanOrEqual(400, $this->callOperation('GET', $this->path($waiting, 'identityChecks'), headers: $as)->getStatusCode());
        $this->assertGreaterThanOrEqual(400, $this->grant($waiting, $orientation, $as)->getStatusCode());
        $this->readPerson($waiting, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_role_limited_to_the_program_reaches_nobody_for_a_person_who_is_no_instructor_and_the_students_for_the_guide(): void
    {
        [$program, , , $guide] = $this->guided();
        $waiting = $this->member(null);
        $outsider = $this->member(null);
        $this->limitedRole($outsider, $program);
        $this->limitedRole($guide, $program);
        // Who sees everyone's names, so only the limit stands between them and the person.
        $this->grantPermissionsTo($outsider, [Permission::MembersPersonView]);
        $outside = $this->live($outsider);
        $this->readPerson($waiting, $outside)->assertStatus(200);

        $this->assertSame(403, $this->recordCheck($waiting, $outside)->getStatusCode());
        $this->assertSame(403, $this->callOperation('GET', $this->path($waiting, 'identityChecks'), headers: $outside)->getStatusCode());
        $this->assertSame(403, $this->callOperation('GET', $this->path($waiting, 'accessCards'), headers: $outside)->getStatusCode());
        $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $waiting->id)->count());
        $this->assertGreaterThanOrEqual(400, $this->callOperation('POST', $this->path($waiting, 'accessCards'), ['number' => '1234567'], $outside)->getStatusCode());
        $this->callOperation('GET', $this->path($waiting, 'accessCards'), headers: $this->live($guide))->assertStatus(200);
    }

    public function test_a_card_is_assigned_to_a_student_by_the_certification_within_the_program_and_refused_for_anyone_else(): void
    {
        [$program, , $orientation, $guide] = $this->guided();
        $this->carries($program, [Permission::CertificationsCertificationView, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingView, Permission::AccessAccessCardView, Permission::MembersIdentityCheckCreate, Permission::MembersIdentityCheckView, Permission::AccessAccessCardCreate]);
        $waiting = $this->member(null);
        $completed = $this->member(null);
        $this->holds($completed, $orientation);
        $as = $this->live($guide);

        $assigned = $this->callOperation('POST', $this->path($waiting, 'accessCards'), ['number' => '1234567'], $as)->assertStatus(201);

        $card = $this->stored(AccessCard::class)->where('public_id', (string) $assigned->json('id'))->sole();
        $this->assertInstanceOf(AccessCard::class, $card);
        $this->assertSame($waiting->id, $card->person_id);
        $this->assertSame([$guide->public_id], DB::table('audit_entries')->where('record_public_id', $card->public_id)->pluck('actor_person_id')->unique()->values()->all(), 'The assignment is in the audit trail as the guide\'s.');
        $this->callOperation('POST', $this->path($completed, 'accessCards'), ['number' => '7654321'], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(AccessCard::class)->where('person_id', $completed->id)->count(), 'Nobody who is not their student is given a card.');
    }

    public function test_a_holder_off_the_programs_list_still_named_on_a_class_reaches_none_of_its_registrants_by_the_limit(): void
    {
        [$program, $session, , $guide] = $this->guided();
        $this->carries($program, [Permission::CertificationsCertificationView, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingView, Permission::AccessAccessCardView, Permission::MembersIdentityCheckCreate, Permission::MembersIdentityCheckView, Permission::AccessAccessCardCreate]);
        $registrant = $this->member(null);
        $this->registered($session, $registrant);
        $this->limitedRole($guide, $program);

        $this->unlisted($program, $guide);
        $as = $this->live($guide);

        $this->assertSame(403, $this->recordCheck($registrant, $as)->getStatusCode(), 'No ID check for a registrant of the class they are still named on.');
        $this->assertSame(403, $this->callOperation('POST', $this->path($registrant, 'accessCards'), ['number' => '2345678'], $as)->getStatusCode(), 'No card either.');
        $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $registrant->id)->count());
        $this->assertSame(0, $this->stored(AccessCard::class)->where('person_id', $registrant->id)->count());
    }

    /**
     * The guide on the samples' shape: a program whose roster scope is `notCompleted`, granting an
     * orientation that requires an ID check, with a session of it the guide teaches, and its instructor
     * certification carrying what the samples' does within the program.
     *
     * @return array{0: Program, 1: Session, 2: Certification, 3: Person}
     */
    private function guided(): array
    {
        [$session, $program, $orientation] = $this->scopedClass(RosterScope::NotCompleted, idCheck: true);
        $guide = $this->member(null);
        $this->teach($session, [$guide]);
        $this->carries($program, [Permission::CertificationsCertificationView, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingView, Permission::MembersIdentityCheckCreate, Permission::MembersIdentityCheckView]);

        return [$program, $session, $orientation, $guide];
    }

    /**
     * Give a person a role that carries the four permissions about a person, limited to a program.
     *
     * @param  Person  $person  The person.
     * @param  Program  $program  The program.
     */
    private function limitedRole(Person $person, Program $program): void
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Program steps '.$this->ids->next()->value, self::FOUR_STEPS_OF_A_PERSON));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system(), new GrantLimit(HoldingLimitType::Program, $program->public_id)));
    }

    /**
     * Record a check of a person's ID.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function recordCheck(Person $person, array $as): TestResponse
    {
        return $this->callOperation('POST', $this->path($person, 'identityChecks'), ['documentType' => 'passport'], [...$as, 'Idempotency-Key' => 'check-'.$this->unknownId()->value]);
    }

    /**
     * Grant a person a certification by hand.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function grant(Person $person, Certification $certification, array $as): TestResponse
    {
        return $this->callOperation('POST', $this->path($person, 'certificationHoldings'), ['certificationId' => $certification->public_id, 'note' => 'Checked.'], [...$as, 'Idempotency-Key' => 'grant-'.$this->unknownId()->value]);
    }

    /**
     * A path under a person.
     *
     * @param  Person  $person  The person.
     * @param  string  $under  What is under them.
     */
    private function path(Person $person, string $under): string
    {
        return '/api/v1/people/'.$person->public_id.'/'.$under;
    }
}
