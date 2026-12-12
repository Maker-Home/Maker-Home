<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\Memberships\Membership;
use App\Support\Events\EventCategoryDetails;
use Carbon\CarbonImmutable;

/**
 * The calendar's filter on a class that needs a teacher (docs/design.md EVT-18, EVT-2, API-5): `true` keeps
 * only the coming classes of a course with nobody named to teach them, `false` every other event, by the
 * rule the admins' list of events filters by, in the query so that its pages stay whole. A class is
 * published only with an instructor, so a class that needs one here had its instructor taken off after.
 * The filter reads who teaches, which the short form of an event for members leaves out, so a caller
 * given that form is not listed such an event when they ask for it.
 */
final class NeedsTeacherOnTheCalendarTest extends EventsTestCase
{
    public function test_the_filter_keeps_the_classes_that_need_a_teacher_or_every_other_event_and_its_pages_stay_whole(): void
    {
        $category = $this->ground->category();
        $taught = $this->aClass($category, 2);
        $needing = $this->events->withoutInstructors($this->aClass($category, 3));
        $general = $this->events->event('Open night', [$category], self::elsewhere(), $this->at(4), ['registration' => EventRegistration::None]);
        $query = $this->span($category->id).'&limit=1';

        $this->assertSame([$needing->public_id], $this->listed($query.'&needsTeacher=true'));
        $this->assertSame([$taught->public_id, $general->public_id], $this->listed($query.'&needsTeacher=false'));
        $this->assertSame([$taught->public_id, $needing->public_id, $general->public_id], $this->listed($query));
        $this->callOperation('GET', '/api/v1/events?'.$query.'&needsTeacher=maybe')->assertStatus(400);
    }

    public function test_a_caller_given_the_short_form_is_not_listed_an_event_for_members_by_the_filter(): void
    {
        $category = $this->ground->category();
        $forMembers = $this->events->withoutInstructors($this->events->membersClass($this->ground->area(), $category, $this->ground->membersCourse($this->money(0)), $this->at(5)));
        [, $nonmember] = $this->signedIn();
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $today = CarbonImmutable::now()->utc();
        $span = 'from='.$today->addDays(4)->format('Y-m-d').'&until='.$today->addDays(6)->format('Y-m-d');
        $mine = fn (string $query, array $as): bool => in_array($forMembers->public_id, $this->listed($query, $as), true);

        $this->assertTrue($mine($span, $nonmember), 'Given in the short form without the filter.');
        $this->assertFalse($mine($span.'&needsTeacher=true', $nonmember));
        $this->assertTrue($mine($span.'&needsTeacher=true', $member));
    }

    /**
     * A published class of a course of its own open to everyone, some days from now, taught by a person
     * made for it.
     *
     * @param  EventCategoryDetails  $category  Its category.
     * @param  int  $days  How many days from now it starts.
     */
    private function aClass(EventCategoryDetails $category, int $days): Event
    {
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));

        return $this->events->event('A class', [$category], self::elsewhere(), $this->at($days), ['courseId' => $course->id]);
    }
}
