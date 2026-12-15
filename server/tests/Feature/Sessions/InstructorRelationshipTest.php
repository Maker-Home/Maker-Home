<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Permissions\PermissionFunction;
use App\Services\Sessions\SessionInstructors;
use App\Support\Refusal;

/**
 * The relationship `instructor` (docs/design.md EVT-11, PRM-15, SEC-2, SEC-10), through the one permission
 * function and the permission it gives, taking attendance: an instructor reaches their own class and nothing
 * of another, another session of the same program included; it holds only while their second factor is live, and
 * never for a personal token; a person taken off a class loses it at once; and a role that may submit
 * attendance reaches every event without it. Beside taking attendance it gives reading the session's roster,
 * and nothing else.
 */
final class InstructorRelationshipTest extends SessionsTestCase
{
    private Authorizer $authorizer;

    private SessionInstructors $instructors;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->authorizer = $this->app->make(Authorizer::class);
        $this->instructors = $this->app->make(SessionInstructors::class);
    }

    public function test_an_instructor_reaches_their_own_class_and_nothing_of_another_class_of_the_same_program(): void
    {
        [$own, $sibling] = $this->twoClassesOfOneProgram();
        $teacher = $this->people->withSignIn();
        $this->teach($own, [$teacher]);
        $this->teach($sibling, [$this->people->person()]);
        $caller = $this->callers->caller($teacher);

        $this->assertTrue($this->authorizer->checkOperation($caller, Permission::EventsSessionMineSubmitAttendance), 'The operation is passed, and the record decides.');
        $this->assertTrue($this->authorizer->checkRecord($caller, Permission::EventsSessionMineSubmitAttendance, $own));
        $this->assertSame([Relationship::Instructor], $this->app->make(PermissionFunction::class)->listGrantingRelationships($caller, Permission::EventsSessionMineSubmitAttendance, $own));
        $this->assertRefused('permissionMissing', $this->authorizer->checkRecord($caller, Permission::EventsSessionMineSubmitAttendance, $sibling));
        $this->assertRefused('permissionMissing', $this->authorizer->checkRecord($this->callers->caller($this->people->withSignIn()), Permission::EventsSessionMineSubmitAttendance, $own), 'A person who teaches nothing reaches no class.');
    }

    public function test_teaching_a_class_gives_no_other_permission_on_it_than_the_roster(): void
    {
        [$own] = $this->twoClassesOfOneProgram();
        $teacher = $this->people->withSignIn();
        $this->teach($own, [$teacher]);
        $caller = $this->callers->caller($teacher);

        foreach ([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate] as $permission) {
            $this->assertNotTrue($this->authorizer->checkRecord($caller, $permission, $own), $permission->value);
        }
    }

    public function test_it_holds_only_while_the_second_factor_is_live_and_a_personal_token_of_a_person_with_none_set_up_is_asked_it(): void
    {
        [$own] = $this->twoClassesOfOneProgram();
        $teacher = $this->people->withSignIn();
        $this->teach($own, [$teacher]);

        $this->assertRefused('secondFactorNeeded', $this->authorizer->checkRecord($this->callers->caller($teacher, secondFactor: false), Permission::EventsSessionMineSubmitAttendance, $own));
        $this->assertRefused('secondFactorNeeded', $this->authorizer->checkRecord($this->callers->personalTokenCaller($teacher), Permission::EventsSessionMineSubmitAttendance, $own));
        $this->assertTrue($this->authorizer->checkRecord($this->callers->caller($teacher), Permission::EventsSessionMineSubmitAttendance, $own));
    }

    public function test_a_person_taken_off_a_class_loses_it_at_once_and_one_added_has_it_at_once(): void
    {
        [$own] = $this->twoClassesOfOneProgram();
        $first = $this->people->withSignIn();
        $second = $this->people->withSignIn();
        $this->teach($own, [$first]);
        $firstCaller = $this->callers->caller($first);
        $secondCaller = $this->callers->caller($second);
        $this->assertTrue($this->authorizer->checkRecord($firstCaller, Permission::EventsSessionMineSubmitAttendance, $own));
        $this->assertRefused('permissionMissing', $this->authorizer->checkRecord($secondCaller, Permission::EventsSessionMineSubmitAttendance, $own));

        $this->teach($own, [$second]);

        $this->assertRefused('permissionMissing', $this->authorizer->checkRecord($firstCaller, Permission::EventsSessionMineSubmitAttendance, $own), 'Within the same caller\'s life, the next question reads who teaches again.');
        $this->assertTrue($this->authorizer->checkRecord($secondCaller, Permission::EventsSessionMineSubmitAttendance, $own));
    }

    public function test_a_role_that_may_submit_attendance_takes_every_events_attendance_without_teaching(): void
    {
        [$own, $sibling] = $this->twoClassesOfOneProgram();
        [$admin] = $this->signedIn([Permission::EventsSessionSubmitAttendance]);
        $caller = $this->callers->caller($admin);

        $this->assertTrue($this->authorizer->checkAllRecords($caller, Permission::EventsSessionSubmitAttendance));
        $this->assertTrue($this->authorizer->checkRecord($caller, Permission::EventsSessionSubmitAttendance, $own));
        $this->assertTrue($this->authorizer->checkRecord($caller, Permission::EventsSessionSubmitAttendance, $sibling));
    }

    /**
     * Two published classes of one program, a week apart.
     *
     * @return array{0: Session, 1: Session}
     */
    private function twoClassesOfOneProgram(): array
    {
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $category = $this->ground->category();

        return [
            $this->sessions->event('First', [$category], self::elsewhere(), $this->at(3), ['programId' => $program->id]),
            $this->sessions->event('Second', [$category], self::elsewhere(), $this->at(10), ['programId' => $program->id]),
        ];
    }

    /**
     * Set who teaches a class, as the events part sets it.
     *
     * @param  Session  $session  The class.
     * @param  list<Person>  $people  Who teaches it.
     */
    private function teach(Session $session, array $people): void
    {
        $this->onProgramList($session, $people);
        $this->assertTrue($this->instructors->set($session, $people));
    }

    /**
     * That an answer is a refusal with a code.
     *
     * @param  string  $code  The code.
     * @param  true|Refusal  $result  The answer.
     */
    private function assertRefused(string $code, true|Refusal $result, string $message = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $result, $message);
        $this->assertSame($code, $result->code->value, $message);
    }
}
