<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\People\PersonMerger;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\People\Person;
use App\Services\Events\EventInstructors;
use App\Services\Permissions\PermissionFunction;
use App\Support\Refusal;

/**
 * The relationship `instructor` (docs/design.md EVT-11, PRM-15, SEC-2, SEC-10), through the one permission
 * function and the permission it gives, taking attendance: an instructor reaches their own class and
 * nothing of another, another class of the same course included; it holds only while their second factor
 * is live, and never for a personal token; a person taken off a class loses it at once; a merge carries it
 * to the person kept; and a role that may submit attendance reaches every event without it. Beside
 * taking attendance it gives reading the class's roster, and nothing else.
 */
final class InstructorRelationshipTest extends EventsTestCase
{
    private PermissionAnswer $answers;

    private EventInstructors $instructors;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->answers = $this->app->make(PermissionAnswer::class);
        $this->instructors = $this->app->make(EventInstructors::class);
    }

    public function test_an_instructor_reaches_their_own_class_and_nothing_of_another_class_of_the_same_course(): void
    {
        [$own, $sibling] = $this->twoClassesOfOneCourse();
        $teacher = $this->people->withSignIn();
        $this->teach($own, [$teacher]);
        $this->teach($sibling, [$this->people->person()]);
        $caller = $this->callers->caller($teacher);

        $this->assertTrue($this->answers->forOperation($caller, Permission::EventsEventMineSubmitAttendance), 'The operation is passed, and the record decides.');
        $this->assertTrue($this->answers->forRecord($caller, Permission::EventsEventMineSubmitAttendance, $own));
        $this->assertSame([Relationship::Instructor], $this->app->make(PermissionFunction::class)->reachedThrough($caller, Permission::EventsEventMineSubmitAttendance, $own));
        $this->assertRefused('permissionMissing', $this->answers->forRecord($caller, Permission::EventsEventMineSubmitAttendance, $sibling));
        $this->assertRefused('permissionMissing', $this->answers->forRecord($this->callers->caller($this->people->withSignIn()), Permission::EventsEventMineSubmitAttendance, $own), 'A person who teaches nothing reaches no class.');
    }

    public function test_teaching_a_class_gives_no_other_permission_on_it_than_the_roster(): void
    {
        [$own] = $this->twoClassesOfOneCourse();
        $teacher = $this->people->withSignIn();
        $this->teach($own, [$teacher]);
        $caller = $this->callers->caller($teacher);

        foreach ([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate] as $permission) {
            $this->assertNotTrue($this->answers->forRecord($caller, $permission, $own), $permission->value);
        }
    }

    public function test_it_holds_only_while_the_second_factor_is_live_and_a_personal_token_of_a_person_with_none_set_up_is_asked_it(): void
    {
        [$own] = $this->twoClassesOfOneCourse();
        $teacher = $this->people->withSignIn();
        $this->teach($own, [$teacher]);

        $this->assertRefused('secondFactorNeeded', $this->answers->forRecord($this->callers->caller($teacher, secondFactor: false), Permission::EventsEventMineSubmitAttendance, $own));
        $this->assertRefused('secondFactorNeeded', $this->answers->forRecord($this->callers->personalTokenCaller($teacher), Permission::EventsEventMineSubmitAttendance, $own));
        $this->assertTrue($this->answers->forRecord($this->callers->caller($teacher), Permission::EventsEventMineSubmitAttendance, $own));
    }

    public function test_a_person_taken_off_a_class_loses_it_at_once_and_one_added_has_it_at_once(): void
    {
        [$own] = $this->twoClassesOfOneCourse();
        $first = $this->people->withSignIn();
        $second = $this->people->withSignIn();
        $this->teach($own, [$first]);
        $firstCaller = $this->callers->caller($first);
        $secondCaller = $this->callers->caller($second);
        $this->assertTrue($this->answers->forRecord($firstCaller, Permission::EventsEventMineSubmitAttendance, $own));
        $this->assertRefused('permissionMissing', $this->answers->forRecord($secondCaller, Permission::EventsEventMineSubmitAttendance, $own));

        $this->teach($own, [$second]);

        $this->assertRefused('permissionMissing', $this->answers->forRecord($firstCaller, Permission::EventsEventMineSubmitAttendance, $own), 'Within the same caller\'s life, the next question reads who teaches again.');
        $this->assertTrue($this->answers->forRecord($secondCaller, Permission::EventsEventMineSubmitAttendance, $own));
    }

    public function test_a_merge_carries_teaching_to_the_person_kept(): void
    {
        [$own, $sibling] = $this->twoClassesOfOneCourse();
        $kept = $this->people->withSignIn();
        $merged = $this->people->person();
        $this->teach($own, [$merged]);
        $this->teach($sibling, [$merged, $kept]);

        $result = $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept);
        $this->assertInstanceOf(Person::class, $result, $result instanceof Refusal ? $result->devMessage : '');

        $caller = $this->callers->caller($kept);
        $this->assertTrue($this->answers->forRecord($caller, Permission::EventsEventMineSubmitAttendance, $own));
        $this->assertTrue($this->answers->forRecord($caller, Permission::EventsEventMineSubmitAttendance, $sibling));
        $this->assertSame(0, $this->stored(EventInstructor::class)->where('person_id', $merged->id)->count());
        $this->assertSame(1, $this->stored(EventInstructor::class)->where('event_id', $sibling->id)->count(), 'A class both taught is taught once.');
    }

    public function test_a_role_that_may_submit_attendance_takes_every_events_attendance_without_teaching(): void
    {
        [$own, $sibling] = $this->twoClassesOfOneCourse();
        [$admin] = $this->signedIn([Permission::EventsEventSubmitAttendance]);
        $caller = $this->callers->caller($admin);

        $this->assertTrue($this->answers->holdsForEveryRecord($caller, Permission::EventsEventSubmitAttendance));
        $this->assertTrue($this->answers->forRecord($caller, Permission::EventsEventSubmitAttendance, $own));
        $this->assertTrue($this->answers->forRecord($caller, Permission::EventsEventSubmitAttendance, $sibling));
    }

    /**
     * Two published classes of one course, a week apart.
     *
     * @return array{0: Event, 1: Event}
     */
    private function twoClassesOfOneCourse(): array
    {
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $category = $this->ground->category();

        return [
            $this->events->event('First', [$category], self::elsewhere(), $this->at(3), ['courseId' => $course->id]),
            $this->events->event('Second', [$category], self::elsewhere(), $this->at(10), ['courseId' => $course->id]),
        ];
    }

    /**
     * Set who teaches a class, as the events part sets it.
     *
     * @param  Event  $event  The class.
     * @param  list<Person>  $people  Who teaches it.
     */
    private function teach(Event $event, array $people): void
    {
        $this->onCourseList($event, $people);
        $this->assertTrue($this->instructors->set($event, $people));
    }

    /**
     * That an answer is a refusal with a code.
     *
     * @param  string  $code  The code.
     * @param  true|Refusal  $answer  The answer.
     */
    private function assertRefused(string $code, true|Refusal $answer, string $message = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $answer, $message);
        $this->assertSame($code, $answer->code->value, $message);
    }
}
