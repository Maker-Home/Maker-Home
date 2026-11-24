<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\EventNoShow;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Feature\InstructorPay\EarningsTestCase;

/**
 * A class of an Onboarding course runs as any class (docs/design.md EVT-1, EVT-9, EVT-21, INS-3): a person
 * checked in, another marked a no-show, its attendance submitted and its instructor paid by the head leave
 * the same records as a class of a standard course. Only the page its instructors use differs.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class OnboardingClassRecordsTest extends EarningsTestCase
{
    public function test_an_onboarding_class_through_check_in_a_no_show_submitting_and_pay_by_the_head_ends_with_a_standard_classs_records(): void
    {
        $standard = $this->runClass('standard');
        $onboarding = $this->runClass('onboarding');

        $this->assertSame($standard, $onboarding);
        $this->assertSame(['checkedIn' => 1, 'noShows' => 1, 'submitted' => true, 'attendance' => ['attended', 'noShow'], 'pay' => [1000], 'heads' => [1]], ApiTestCase::withoutTags($standard));
    }

    /**
     * Run one class of a new course of a roster type: one person checked in, one marked a no-show, its
     * attendance submitted by its instructor, who is paid by the head; and what it leaves.
     *
     * @param  string  $rosterType  The course's roster type.
     * @return array{checkedIn: int, noShows: int, submitted: bool, attendance: list<?string>, pay: list<int>, heads: list<?int>}
     */
    private function runClass(string $rosterType): array
    {
        [, $manager] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete]);
        $course = $this->ground->membersCourse($this->money(0), 10);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['rosterType' => $rosterType], $manager)->assertStatus(200)->assertJsonPath('rosterType', $rosterType);
        $event = $this->aClass(courseId: $course->id);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'perAttendee', 'amount' => $this->amount(1000)]);
        $came = $this->registered($event);
        $absent = $this->registered($event);
        [$meeting] = $this->meetings($event);
        [, $reader] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView], person: $this->member(null));
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('rosterType', $rosterType);

        $this->checkedIn($event, $came, $meeting);
        $this->travelTo($meeting->starts_at->addMinutes(10));
        [, $instructor] = $this->signedIn(person: $teacher);
        $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$absent->public_id.'/noShows/'.$meeting->public_id, headers: $instructor)->assertStatus(200);
        $this->travelBack();
        $this->submitLast($event, $teacher);

        $rows = (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $this->eventsAdmin())->assertStatus(200)->json('items');
        $earnings = $this->earningsOf($event)[$teacher->id] ?? [];

        return [
            'checkedIn' => $this->stored(EventCheckIn::class)->where('event_meeting_id', $meeting->id)->whereNotNull('checked_in_at')->count(),
            'noShows' => $this->stored(EventNoShow::class)->where('event_meeting_id', $meeting->id)->count(),
            'submitted' => $this->fresh($event)->attendance_submitted_at !== null,
            'attendance' => array_values(array_map(static fn (array $row): ?string => $row['attendance'], $rows)),
            'pay' => array_map(static fn (InstructorEarning $line): int => $line->amount, $earnings),
            'heads' => array_map(static fn (InstructorEarning $line): ?int => $line->head_count, $earnings),
        ];
    }
}
