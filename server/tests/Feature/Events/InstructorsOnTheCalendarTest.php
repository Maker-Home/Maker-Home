<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventInstructors;
use App\Support\EventGround\EventCategoryFacts;
use Illuminate\Support\Facades\DB;

/**
 * Instructors on the calendar, through the API (docs/design.md EVT-2, EVT-11, PRM-8, SEC-2): listing what one
 * person teaches leaves out an event for members to a caller outside its audience; an instructor whose
 * second factor is not live is told on each class that they may not take its attendance; reading the
 * calendar stamps no role as used; a page costs as many statements whether its caller teaches one or all
 * of its classes, reads no roster's counts for a caller given none and asks who teaches once; and taking an instructor off a class is in the audit trail.
 */
final class InstructorsOnTheCalendarTest extends EventsTestCase
{
    public function test_listing_what_one_person_teaches_leaves_out_an_event_for_members_to_a_caller_outside_its_audience(): void
    {
        $category = $this->ground->category();
        $open = $this->aClass($category, 2);
        $forMembers = $this->events->membersClass($this->ground->area(), $category, $this->ground->membersCourse($this->money(0)), $this->at(4));
        $teacher = $this->people->person();
        $this->teach($open, [$teacher]);
        $this->teach($forMembers, [$teacher]);
        [, $nonmember] = $this->signedIn();

        $this->assertSame([$open->public_id], $this->listed($this->span($category->id).'&instructorId='.$teacher->public_id, $nonmember));
        $this->assertSame([$open->public_id], $this->listed($this->span($category->id).'&instructorId='.$teacher->public_id));
    }

    public function test_an_instructor_whose_second_factor_is_not_live_may_not_take_attendance(): void
    {
        $category = $this->ground->category();
        $own = $this->aClass($category, 2);
        $teacher = $this->people->withSignIn();
        $this->teach($own, [$teacher]);
        $notLive = $this->callers->signedIn($teacher, secondFactor: false)['headers'];

        $this->callOperation('GET', '/api/v1/events/'.$own->public_id, headers: $notLive)->assertStatus(200)->assertJsonPath('yours.mayTakeAttendance', false);
        $this->callOperation('GET', '/api/v1/events?'.$this->span($category->id), headers: $notLive)->assertStatus(200)->assertJsonPath('items.0.yours.mayTakeAttendance', false);
    }

    public function test_reading_the_calendar_stamps_no_role_as_used(): void
    {
        $category = $this->ground->category();
        $this->aClass($category, 2);
        [, $editor] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit]);
        $before = DB::table('role_grant_uses')->count();

        $this->callOperation('GET', '/api/v1/events?'.$this->span($category->id), headers: $editor)->assertStatus(200)->assertJsonPath('items.0.yours.mayTakeAttendance', true);

        $this->assertSame($before, DB::table('role_grant_uses')->count(), 'Showing whether attendance may be taken is no use of the role.');
    }

    public function test_a_page_costs_as_many_statements_however_many_of_its_classes_the_caller_teaches_and_no_roster_is_counted_for_one_who_teaches_none(): void
    {
        $category = $this->ground->category();
        $classes = array_map(fn (int $day): Event => $this->aClass($category, $day), range(1, 10));
        $none = $this->people->withSignIn();
        $one = $this->people->withSignIn();
        $all = $this->people->withSignIn();
        $this->teach($classes[0], [$one, $all]);
        foreach (array_slice($classes, 1) as $class) {
            $this->teach($class, [$all]);
        }
        $query = $this->span($category->id);

        $costs = array_map(fn (Person $person): int => $this->statementsOf($query, $this->callers->signedIn($person)['headers']), [$none, $one, $all]);

        $this->assertSame($costs[1], $costs[2], 'One and all ten taught cost the same.');
        $this->assertSame(0, $this->statementsOn($query, $this->callers->signedIn($none)['headers'], 'event_no_shows'), 'No roster is counted for a caller given no count.');
        $this->assertSame(1, $this->statementsOn($query, $this->callers->signedIn($one)['headers'], 'event_no_shows'), 'The counts of the one class taught are read once.');
        $this->assertSame(1, $this->statementsOn($query, $this->callers->signedIn($none)['headers'], '"event_instructors"."person_id" ='), 'Who teaches is asked once for both rights.');
    }

    public function test_taking_an_instructor_off_a_class_is_in_the_audit_trail(): void
    {
        [$admin, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $class = $this->aClass(null, 3);
        $first = $this->people->person();
        $second = $this->people->person();
        $this->onCourseList($class, [$first, $second]);
        $path = '/api/v1/events/'.$class->public_id.'/instructors';
        $this->callOperationFromRead('PUT', $path, ['personIds' => [$first->public_id, $second->public_id]], $as)->assertStatus(200);
        $deleted = fn (): int => DB::table('audit_entries')->where('record_type', 'eventInstructor')->where('operation_id', 'setEventInstructors')->where('actor_person_id', $admin->public_id)->where('action', 'deleted')->count();
        $this->assertSame(0, $deleted());

        $this->callOperationFromRead('PUT', $path, ['personIds' => [$second->public_id]], $as)->assertStatus(200);

        $this->assertSame(1, $deleted());
    }

    /**
     * How many statements one read of the calendar makes that name a text, after the same read once before.
     *
     * @param  string  $query  The calendar's query.
     * @param  array<string, string>  $headers  The header that names the caller.
     * @param  string  $text  What the statements counted name.
     */
    private function statementsOn(string $query, array $headers, string $text): int
    {
        $this->callOperation('GET', '/api/v1/events?'.$query, headers: $headers)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', '/api/v1/events?'.$query, headers: $headers)->assertStatus(200);

            return count(array_filter(DB::getQueryLog(), static fn (array $entry): bool => str_contains((string) $entry['query'], $text)));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * How many statements one read of the calendar makes, after the same read once before, so that what
     * a first read keeps is not counted.
     *
     * @param  string  $query  The calendar's query.
     * @param  array<string, string>  $headers  The header that names the caller.
     */
    private function statementsOf(string $query, array $headers): int
    {
        $this->callOperation('GET', '/api/v1/events?'.$query, headers: $headers)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', '/api/v1/events?'.$query, headers: $headers)->assertStatus(200)->assertJsonCount(10, 'items');

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * A published class open to everyone, some days from now, that nobody teaches: its instructor is
     * taken off once it is published.
     *
     * @param  ?EventCategoryFacts  $category  Its category; a new one when null.
     * @param  int  $days  How many days from now it starts.
     */
    private function aClass(?EventCategoryFacts $category, int $days): Event
    {
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));

        return $this->events->withoutInstructors($this->events->event('A class', [$category ?? $this->ground->category()], self::elsewhere(), $this->at($days), ['courseId' => $course->id]));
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
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, $people));
    }
}
