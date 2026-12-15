<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Http\Controllers\Api\InstructorApplications\AcceptInstructorApplication;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\InstructorApplications\InstructorApplication;
use App\Models\Programs\Program;
use Illuminate\Routing\Router;
use Tests\Support\InstructorApplications\WithholdingAuthorizer;

/**
 * Who may call each operation of instructor applications (docs/design.md EVT-41, API-10, P12, PRM-14,
 * SEC-10): applying and withdrawing are a person's own acts on their own, reading is one's own or every
 * one for a role that sees sessions, and accepting and declining are decided by a person who holds
 * `events.instructorApplication.decide`, accepting also asking `events.program.manage` and a recent
 * reauthentication, and what the grant itself asks: granting the program's certification, and defining
 * one where the program names none. A person who decides may accept their own. Each is called by the person, another member, an admin with the permission and
 * without, an admin whose powers are not live, an admin who may not see the person's name, a personal
 * token and a key. Nobody refused makes, ends or announces anything.
 */
final class InstructorApplicationDecidersTest extends InstructorApplicationsTestCase
{
    public function test_applying_is_one_s_own_act_alone(): void
    {
        $program = $this->neededProgram();
        [$person, $as] = $this->member();
        [, $other] = $this->member();
        [, $global] = $this->signedIn(self::everyPermissionARoleCanBeGranted());
        $body = ['programId' => $program->public_id, 'note' => 'Me.'];

        $this->apply($person, $body, $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->apply($person, $body, $global)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->apply($person, $body, $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView]))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(InstructorApplication::class)->where('person_id', $person->id)->count());

        $this->apply($person, $body, $as)->assertStatus(201);
    }

    public function test_a_person_s_list_is_their_own_or_an_admin_s_who_sees_their_name(): void
    {
        [, $person, $as] = $this->opened();
        $path = '/api/v1/people/'.$person->public_id.'/instructorApplications';
        [, $other] = $this->member();
        [, $admin] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        [, $blind] = $this->signedIn([Permission::EventsInstructorApplicationView]);
        [$lapsedAdmin] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $notLive = $this->callers->signedIn($lapsedAdmin, secondFactor: false)['headers'];

        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', $path, headers: $admin)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', $path, headers: $this->key([Permission::EventsInstructorApplicationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]))->assertStatus(200)->assertJsonCount(1, 'items');
        foreach ([$other, $blind] as $refused) {
            $this->callOperation('GET', $path, headers: $refused)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->callOperation('GET', $path, headers: $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
    }

    public function test_every_application_is_listed_for_an_admin_who_sees_events_alone(): void
    {
        [$id] = $this->opened();
        [, $asMember] = $this->member();
        [, $admin] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        [, $without] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        [$lapsedAdmin] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $notLive = $this->callers->signedIn($lapsedAdmin, secondFactor: false)['headers'];

        $this->assertContains($id, array_column((array) $this->callOperation('GET', '/api/v1/instructorApplications?limit=200', headers: $admin)->assertStatus(200)->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/instructorApplications', headers: $this->key([Permission::EventsInstructorApplicationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/instructorApplications', headers: $without)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/instructorApplications', headers: $asMember)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/instructorApplications', headers: $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
    }

    public function test_withdrawing_is_the_person_s_own_act_on_their_own_alone(): void
    {
        [$id, $person, $as] = $this->opened();
        [$other, , $asOther] = $this->opened();
        [, $admin] = $this->sessionsAdmin();
        [, $global] = $this->signedIn(self::everyPermissionARoleCanBeGranted());

        $this->withdraw($other, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->withdraw($id, $asOther)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->withdraw($id, $admin)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->withdraw($id, $global)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->withdraw($id, $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView]))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertOpen($id, HookName::InstructorApplicationWithdrawn);
        $this->assertOpen($other, HookName::InstructorApplicationWithdrawn);

        $this->withdraw($id, $as)->assertStatus(200)->assertJsonPath('status', 'withdrawn');
        $this->assertSame($person->id, $this->applicationRecord($id)->ended_by_person_id);
    }

    public function test_accepting_is_for_a_person_who_decides_manages_programs_and_reauthenticated(): void
    {
        [$id, $person, $as] = $this->opened();
        [$admin, $asAdmin] = $this->sessionsAdmin();
        // Deciding and managing programs stand at one level of one area, so a role without one is without both.
        [, $notDeciding] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::CertificationsCertificationHoldingCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $notLive = $this->callers->signedIn($admin, secondFactor: false)['headers'];

        $this->accept($id, $notDeciding)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->accept($id, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->accept($id, $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->reauthentications->given = false;
        $this->accept($id, $asAdmin)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertOpen($id, HookName::InstructorApplicationAccepted);

        $this->reauthentications->given = true;
        $this->accept($id, $asAdmin)->assertStatus(200)->assertJsonPath('status', 'accepted');
        $this->assertSame($admin->id, $this->applicationRecord($id)->ended_by_person_id, 'A decided application names who decided it.');
        $this->assertSame($person->id, $this->applicationRecord($id)->person_id);

        [$second] = $this->opened();
        $this->swap(Authorizer::class, new WithholdingAuthorizer($this->app->make(Authorizer::class), Permission::EventsProgramInstructorCreate));
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            if ($route->getControllerClass() === AcceptInstructorApplication::class) {
                $route->flushController();
            }
        }
        $this->accept($second, $asAdmin)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsProgramInstructorCreate->value);
        $this->assertOpen($second, HookName::InstructorApplicationAccepted);
    }

    public function test_accepting_for_a_program_that_names_a_certification_asks_the_grant_of_it(): void
    {
        [$id, $person, , $program] = $this->opened();
        $this->instructor($program);
        // Defining a certification stands above granting one in its area, so a role without the grant is without both.
        [, $notGranting] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::EventsInstructorApplicationAccept, Permission::EventsInstructorApplicationDecline, Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView, Permission::CertificationsCertificationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);

        $this->accept($id, $notGranting)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::CertificationsCertificationHoldingCreate->value);

        $this->assertOpen($id, HookName::InstructorApplicationAccepted);
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
    }

    public function test_accepting_for_a_program_that_names_no_certification_asks_the_definition_of_one(): void
    {
        [$id, $person, , $program] = $this->opened();
        $this->assertNull($program->instructor_certification_id);
        [, $notDefining] = $this->signedIn([...array_values(array_filter(self::DECIDING, static fn (Permission $permission): bool => $permission !== Permission::CertificationsCertificationCreate)), Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $certifications = $this->stored(Certification::class)->count();

        $this->accept($id, $notDefining)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::CertificationsCertificationCreate->value);

        $this->assertOpen($id, HookName::InstructorApplicationAccepted);
        $this->assertNull($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'));
        $this->assertSame($certifications, $this->stored(Certification::class)->count(), 'No certification was defined.');
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
    }

    public function test_accepting_for_a_program_that_names_no_certification_is_permitted_to_a_caller_holding_what_the_route_declares(): void
    {
        [$id, $person, , $program] = $this->opened();
        $this->assertNull($program->instructor_certification_id);
        [, $declared] = $this->signedIn([Permission::EventsInstructorApplicationAccept, Permission::EventsProgramInstructorCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationCreate, Permission::MembersPersonView]);

        $this->accept($id, $declared)->assertStatus(200)->assertJsonPath('status', 'accepted');

        $this->assertNotNull($this->stored(Program::class)->whereKey($program->id)->value('instructor_certification_id'), 'The certification was defined.');
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
    }

    public function test_a_person_who_decides_accepts_their_own_application_as_they_may_add_themselves_to_the_instructors(): void
    {
        // Decided: a person who may decide can add themselves to a program's instructors directly, so taking
        // their own application is no wider and nothing refuses it.
        $program = $this->neededProgram();
        [$admin, $as] = $this->sessionsAdmin();
        $this->fixture->inGoodStanding(holder: $admin);
        $id = (string) $this->apply($admin, ['programId' => $program->public_id, 'note' => 'I teach it.'], $as)->assertStatus(201)->json('id');

        $this->accept($id, $as)->assertStatus(200)->assertJsonPath('status', 'accepted')->assertJsonPath('person.id', $admin->public_id);

        $this->assertSame($admin->id, $this->applicationRecord($id)->ended_by_person_id);
        $program->refresh();
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('certification_id', $program->instructor_certification_id)->where('person_id', $admin->id)->count());
    }

    public function test_declining_is_for_a_person_who_decides(): void
    {
        [$id, , $as] = $this->opened();
        [$admin, $asAdmin] = $this->sessionsAdmin();
        [, $notDeciding] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $notLive = $this->callers->signedIn($admin, secondFactor: false)['headers'];
        $body = ['reason' => 'Not this term.'];

        $this->decline($id, $body, $notDeciding)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->decline($id, $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->decline($id, $body, $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->decline($id, $body, $this->key([Permission::EventsInstructorApplicationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertOpen($id, HookName::InstructorApplicationDeclined);

        $this->decline($id, $body, $asAdmin)->assertStatus(200)->assertJsonPath('status', 'declined')->assertHeader('Cache-Control', 'no-store');
        $this->assertSame($admin->id, $this->applicationRecord($id)->ended_by_person_id);
    }

    /**
     * That an application is still open and its hook of an end was never announced.
     *
     * @param  string  $id  The application's public id.
     * @param  HookName  $hook  The hook of the end asked.
     */
    private function assertOpen(string $id, HookName $hook): void
    {
        $this->assertNull($this->applicationRecord($id)->ended_as);
        $this->assertSame([], $this->hooksOf($hook, $id));
    }
}
