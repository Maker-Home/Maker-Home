<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\PermissionsWithin;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Support\Permissions\GrantLimit;
use Database\Fixtures\AreaFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Certifications\CarriedPermissions;

/**
 * Adding a program's instructor, and accepting an instructor application, are grants of the program's
 * instructor certification, so where it carries permissions they are held to the guard on granting it
 * (docs/design.md PRM-7, CERT-11, EVT-41): an instructor of the program adds no instructor unless they hold
 * the same permissions by a role, held at the program or everywhere, and a role at another program is
 * refused. Nobody accepts their own application for such a program, and the application stays open. A
 * decider who holds them only through the certification, or by a role within an area, is refused, and a
 * system admin accepts.
 */
final class CarriedPermissionInstructorsTest extends InstructorApplicationsTestCase
{
    use CarriedPermissions;

    /** What adding a program's instructor asks, beside what its certification carries. */
    private const array ADDING = [Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView];

    public function test_an_instructor_adds_no_instructor_to_such_a_program_unless_they_hold_its_permissions_by_a_role(): void
    {
        $program = $this->neededProgram();
        $this->instructor($program);
        $this->carry($this->certificationOf($program), [Permission::CertificationsCertificationHoldingRevoke], PermissionsWithin::Program);
        [$teacher, $asTeacher] = $this->signedIn(self::ADDING);
        $this->instructor($program, $teacher);
        [$elsewhere, $asElsewhere] = $this->signedIn(self::ADDING);
        $this->grantWithin($elsewhere, [Permission::CertificationsCertificationHoldingRevoke], new GrantLimit(HoldingLimitType::Program, $this->neededProgram()->public_id));
        [$admin, $asAdmin] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $added = $this->people->withSignIn();

        $this->add($program, $added, $asTeacher)->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->add($program, $added, $asElsewhere)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->add($program, $admin, $asAdmin)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->assertSame(0, $this->holdings($added, $program) + $this->holdings($admin, $program), 'Nobody is added.');

        $this->grantWithin($teacher, [Permission::CertificationsCertificationHoldingRevoke], new GrantLimit(HoldingLimitType::Program, $program->public_id));
        $this->add($program, $added, $asTeacher)->assertStatus(200);
        $this->add($program, $this->people->withSignIn(), $asAdmin)->assertStatus(200);
        $this->assertSame(1, $this->holdings($added, $program));
    }

    public function test_nobody_accepts_their_own_application_for_such_a_program_and_it_stays_open(): void
    {
        $program = $this->neededProgram();
        $this->instructor($program);
        $this->carry($this->certificationOf($program), [Permission::AccessAreaView]);
        $decider = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $decider);
        [, $as] = $this->signedIn([...self::DECIDING, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::AccessAreaView], person: $decider);
        [, $asOther] = $this->signedIn([...self::DECIDING, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::AccessAreaView]);
        $id = (string) $this->apply($decider, ['programId' => $program->public_id, 'note' => 'I have used it for years.'], $as)->assertStatus(201)->json('id');

        $this->accept($id, $as)->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->assertNull($this->applicationRecord($id)->ended_as, 'It stays open.');
        $this->assertSame(0, $this->holdings($decider, $program));

        $this->accept($id, $asOther)->assertStatus(200)->assertJsonPath('status', 'accepted');
        $this->assertSame(1, $this->holdings($decider, $program));
    }

    public function test_a_decider_who_holds_them_through_the_certification_or_within_an_area_is_refused_and_a_system_admin_accepts(): void
    {
        [$id, $applicant, , $program] = $this->opened();
        $this->instructor($program);
        $this->carry($this->certificationOf($program), [Permission::AccessAreaView]);
        [$holder, $asHolder] = $this->signedIn([...self::DECIDING, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $this->instructor($program, $holder);
        [$limited, $asLimited] = $this->signedIn([...self::DECIDING, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $this->grantWithin($limited, [Permission::AccessAreaView], new GrantLimit(HoldingLimitType::Area, $this->app->make(AreaFixture::class)->area()->id));
        [, $asAdmin] = $this->signedIn([Permission::SystemGlobalAdmin]);

        $this->accept($id, $asHolder)->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld')
            ->assertJsonPath('error.message', "You can't grant {$this->certificationOf($program)->name}: it carries permissions you don't hold by a role. A person who holds them by a role, or a system admin, can grant it.");
        $this->accept($id, $asLimited)->assertJsonPath('error.code', 'permissionNotHeld');
        $this->assertNull($this->applicationRecord($id)->ended_as, 'It stays open.');

        $this->accept($id, $asAdmin)->assertStatus(200)->assertJsonPath('status', 'accepted');
        $this->assertSame(1, $this->holdings($applicant, $program));
    }

    /**
     * Add a person to a program's instructors through the operation.
     *
     * @param  Program  $program  The program.
     * @param  Person  $person  Who is added.
     * @param  array<string, string>  $as  Who calls.
     * @return TestResponse<Response>
     */
    private function add(Program $program, Person $person, array $as): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/programs/'.$program->public_id.'/instructors', ['personId' => $person->public_id], $as);
    }

    /**
     * A program's instructor certification, as stored now.
     *
     * @param  Program  $program  The program, with one.
     */
    private function certificationOf(Program $program): Certification
    {
        $program->refresh();

        return $this->stored(Certification::class)->whereKey($program->instructor_certification_id)->sole();
    }

    /**
     * How many holdings a person has of a program's instructor certification, revoked ones included.
     *
     * @param  Person  $person  The person.
     * @param  Program  $program  The program.
     */
    private function holdings(Person $person, Program $program): int
    {
        return $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $this->certificationOf($program)->id)->count();
    }
}
