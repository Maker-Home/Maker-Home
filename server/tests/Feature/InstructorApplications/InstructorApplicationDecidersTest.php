<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\InstructorApplications\AcceptInstructorApplication;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\InstructorApplications\InstructorApplication;
use Illuminate\Routing\Router;
use Tests\Support\InstructorApplications\WithholdingPermissionAnswer;

/**
 * Who may call each operation of instructor applications (docs/design.md EVT-41, API-10, P12, PRM-14,
 * SEC-10): applying and withdrawing are a person's own acts on their own, reading is one's own or every
 * one for a role that sees events, and accepting and declining are decided by a person who holds
 * `events.instructorApplication.decide`, accepting also asking `events.course.manage` and a recent
 * reauthentication, and what the grant itself asks: granting the course's certification, and defining
 * one where the course names none. A person who decides may accept their own. Each is called by the person, another member, an admin with the permission and
 * without, an admin whose powers are not live, an admin who may not see the person's name, a personal
 * token and a key. Nobody refused makes, ends or announces anything.
 */
final class InstructorApplicationDecidersTest extends InstructorApplicationsTestCase
{
    public function test_applying_is_one_s_own_act_alone(): void
    {
        $course = $this->neededCourse();
        [$person, $as] = $this->member();
        [, $other] = $this->member();
        [, $global] = $this->signedIn(Permission::cases());
        [, $token] = $this->signedIn(scope: TokenScope::PersonalToken, person: $person);
        $body = ['courseId' => $course->public_id, 'note' => 'Me.'];

        $this->apply($person, $body, $other)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->apply($person, $body, $global)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->apply($person, $body, $this->key([Permission::MembersPersonView]))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->apply($person, $body, $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->assertSame(0, $this->stored(InstructorApplication::class)->where('person_id', $person->id)->count());
        $this->assertTrue(Permission::EventsInstructorApplicationApply->personOnly(), 'No key may hold it.');

        $this->apply($person, $body, $as)->assertStatus(201);
    }

    public function test_a_person_s_list_is_their_own_or_an_admin_s_who_sees_their_name(): void
    {
        [, $person, $as] = $this->opened();
        $path = '/api/v1/people/'.$person->public_id.'/instructorApplications';
        [, $other] = $this->member();
        [, $admin] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::MembersPersonView]);
        [, $blind] = $this->signedIn([Permission::EventsInstructorApplicationView]);
        [$lapsedAdmin] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::MembersPersonView]);
        $notLive = $this->callers->signedIn($lapsedAdmin, secondFactor: false)['headers'];
        [, $token] = $this->signedIn(scope: TokenScope::PersonalToken, person: $person);

        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', $path, headers: $admin)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', $path, headers: $this->key([Permission::EventsInstructorApplicationView, Permission::MembersPersonView]))->assertStatus(200)->assertJsonCount(1, 'items');
        foreach ([$other, $blind] as $refused) {
            $this->callOperation('GET', $path, headers: $refused)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        $this->callOperation('GET', $path, headers: $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->callOperation('GET', $path, headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_every_application_is_listed_for_an_admin_who_sees_events_alone(): void
    {
        [$id] = $this->opened();
        [, $asMember] = $this->member();
        [, $admin] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::MembersPersonView]);
        [, $without] = $this->signedIn([Permission::MembersPersonView]);
        [$lapsedAdmin] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::MembersPersonView]);
        $notLive = $this->callers->signedIn($lapsedAdmin, secondFactor: false)['headers'];
        [, $token] = $this->signedIn(scope: TokenScope::PersonalToken, person: $lapsedAdmin);

        $this->assertContains($id, array_column((array) $this->callOperation('GET', '/api/v1/instructorApplications?limit=200', headers: $admin)->assertStatus(200)->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/instructorApplications', headers: $this->key([Permission::EventsInstructorApplicationView, Permission::MembersPersonView]))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/instructorApplications', headers: $without)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/instructorApplications', headers: $asMember)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/instructorApplications', headers: $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->callOperation('GET', '/api/v1/instructorApplications', headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_withdrawing_is_the_person_s_own_act_on_their_own_alone(): void
    {
        [$id, $person, $as] = $this->opened();
        [$other, , $asOther] = $this->opened();
        [, $admin] = $this->eventsAdmin();
        [, $global] = $this->signedIn(Permission::cases());
        [, $token] = $this->signedIn(scope: TokenScope::PersonalToken, person: $person);

        $this->withdraw($other, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->withdraw($id, $asOther)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->withdraw($id, $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->withdraw($id, $global)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->withdraw($id, $this->key([Permission::MembersPersonView]))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->withdraw($id, $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->assertOpen($id, HookName::InstructorApplicationWithdrawn);
        $this->assertOpen($other, HookName::InstructorApplicationWithdrawn);

        $this->withdraw($id, $as)->assertStatus(200)->assertJsonPath('status', 'withdrawn');
        $this->assertSame($person->id, $this->applicationRecord($id)->ended_by_person_id);
    }

    public function test_accepting_is_for_a_person_who_decides_manages_courses_sees_the_name_and_reauthenticated(): void
    {
        [$id, $person, $as] = $this->opened();
        [$admin, $asAdmin] = $this->eventsAdmin();
        // Deciding and managing courses stand at one level of one area, so a role without one is without both.
        [, $notDeciding] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::CertificationsHoldingGrant, Permission::MembersPersonView]);
        [, $blind] = $this->signedIn(self::DECIDING);
        $notLive = $this->callers->signedIn($admin, secondFactor: false)['headers'];
        [, $token] = $this->signedIn(scope: TokenScope::PersonalToken, person: $admin);

        $this->accept($id, $notDeciding)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->accept($id, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->accept($id, $blind)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->accept($id, $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->accept($id, $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->accept($id, $this->key([...array_values(array_filter(self::DECIDING, static fn (Permission $permission): bool => ! $permission->personOnly())), Permission::MembersPersonView]))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = false;
        $this->accept($id, $asAdmin)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertOpen($id, HookName::InstructorApplicationAccepted);
        $this->assertTrue(Permission::EventsInstructorApplicationDecide->personOnly(), 'No key may hold it.');

        $this->reauthentications->given = true;
        $this->accept($id, $asAdmin)->assertStatus(200)->assertJsonPath('status', 'accepted');
        $this->assertSame($admin->id, $this->applicationRecord($id)->ended_by_person_id, 'A decided application names who decided it.');
        $this->assertSame($person->id, $this->applicationRecord($id)->person_id);

        [$second] = $this->opened();
        $this->app->instance(PermissionAnswer::class, new WithholdingPermissionAnswer($this->app->make(PermissionAnswer::class), Permission::EventsCourseManage));
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            if ($route->getControllerClass() === AcceptInstructorApplication::class) {
                $route->flushController();
            }
        }
        $this->accept($second, $asAdmin)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsCourseManage->value);
        $this->assertOpen($second, HookName::InstructorApplicationAccepted);
    }

    public function test_accepting_for_a_course_that_names_a_certification_asks_the_grant_of_it(): void
    {
        [$id, $person, , $course] = $this->opened();
        $this->instructor($course);
        // Defining a certification stands above granting one in its area, so a role without the grant is without both.
        [, $notGranting] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::EventsInstructorApplicationDecide, Permission::EventsCourseManage, Permission::EventsCourseView, Permission::CertificationsCertificationView, Permission::MembersPersonView]);

        $this->accept($id, $notGranting)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::CertificationsHoldingGrant->value);

        $this->assertOpen($id, HookName::InstructorApplicationAccepted);
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
    }

    public function test_accepting_for_a_course_that_names_no_certification_asks_the_definition_of_one(): void
    {
        [$id, $person, , $course] = $this->opened();
        $this->assertNull($course->instructor_certification_id);
        [, $notDefining] = $this->signedIn([...array_values(array_filter(self::DECIDING, static fn (Permission $permission): bool => $permission !== Permission::CertificationsCertificationManage)), Permission::MembersPersonView]);
        $certifications = $this->stored(Certification::class)->count();

        $this->accept($id, $notDefining)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::CertificationsCertificationManage->value);

        $this->assertOpen($id, HookName::InstructorApplicationAccepted);
        $this->assertNull($this->stored(Course::class)->whereKey($course->id)->value('instructor_certification_id'));
        $this->assertSame($certifications, $this->stored(Certification::class)->count(), 'No certification was defined.');
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
    }

    public function test_a_person_who_decides_accepts_their_own_application_as_they_may_add_themselves_to_the_instructors(): void
    {
        // Decided: a person who may decide can add themselves to a course's instructors directly, so taking
        // their own application is no wider and nothing refuses it.
        $course = $this->neededCourse();
        [$admin, $as] = $this->eventsAdmin();
        $this->fixture->inGoodStanding(holder: $admin);
        $id = (string) $this->apply($admin, ['courseId' => $course->public_id, 'note' => 'I teach it.'], $as)->assertStatus(201)->json('id');

        $this->accept($id, $as)->assertStatus(200)->assertJsonPath('status', 'accepted')->assertJsonPath('person.id', $admin->public_id);

        $this->assertSame($admin->id, $this->applicationRecord($id)->ended_by_person_id);
        $course->refresh();
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('certification_id', $course->instructor_certification_id)->where('person_id', $admin->id)->count());
    }

    public function test_declining_is_for_a_person_who_decides_and_sees_the_name(): void
    {
        [$id, , $as] = $this->opened();
        [$admin, $asAdmin] = $this->eventsAdmin();
        [, $notDeciding] = $this->signedIn([Permission::EventsInstructorApplicationView, Permission::MembersPersonView]);
        [, $blind] = $this->signedIn([Permission::EventsInstructorApplicationDecide]);
        $notLive = $this->callers->signedIn($admin, secondFactor: false)['headers'];
        [, $token] = $this->signedIn(scope: TokenScope::PersonalToken, person: $admin);
        $body = ['reason' => 'Not this term.'];

        $this->decline($id, $body, $notDeciding)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->decline($id, $body, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->decline($id, $body, $blind)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->decline($id, $body, $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->decline($id, $body, $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->decline($id, $body, $this->key([Permission::EventsInstructorApplicationView, Permission::MembersPersonView]))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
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
