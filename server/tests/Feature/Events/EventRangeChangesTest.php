<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\EventGround\MeetingAttendance;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use Illuminate\Support\Facades\DB;

/**
 * A change of the facts or of the instructors of this event, this and following events, or all events of a
 * run (docs/design.md EVT-15, EVT-1, EVT-11): each event of the range is changed by the rules of one event,
 * a published one announcing its own change, those that have started, are canceled or hold attendance are
 * left as they are, one refusal anywhere changes none of them, where a run is posted and when registration
 * closes are not set from another event, a range with no fact and a canceled event named are refused, an
 * event of no run is refused the two ranges past itself, and an event that keeps a repeat of its own with no
 * other event yet takes them. What the registrations open follows the range as the other facts do, alone or
 * beside them, announces nothing of its own, and is changed on no event where any part of the change is
 * refused.
 */
final class EventRangeChangesTest extends EventsTestCase
{
    public function test_an_edit_of_this_and_following_events_changes_the_event_and_those_after_it_each_announced(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(4);
        $this->hooks->announced = [];

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[1]->public_id, ['title' => 'Range night, upstairs', 'range' => 'thisAndFollowing'], $as)
            ->assertStatus(200)->assertJsonPath('id', $run[1]->public_id)->assertJsonPath('title', 'Range night, upstairs');

        $this->assertSame(['Range night', 'Range night, upstairs', 'Range night, upstairs', 'Range night, upstairs'], array_map(fn (Event $event): string => $this->titleOf($event), $run));
        $this->assertSame(array_map(static fn (Event $event): array => [$event->public_id, ['title']], array_slice($run, 1)), $this->changes());

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[0]->public_id, ['title' => 'Range night, first', 'range' => 'thisEvent'], $as)->assertStatus(200);
        $this->assertSame(['Range night, first', 'Range night, upstairs'], [$this->titleOf($run[0]), $this->titleOf($run[1])]);
    }

    public function test_an_edit_of_all_events_leaves_an_event_started_and_one_canceled(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(4);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[2]->public_id.'/cancel', ['reason' => 'The room is closed.'], $as)->assertStatus(200);
        $this->travelTo($this->stored(EventMeeting::class)->where('event_id', $run[0]->id)->sole()->starts_at->addHour());
        [, $as] = $this->admin();
        $this->hooks->announced = [];

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[3]->public_id, ['note' => 'Bring a jacket.', 'range' => 'allEvents'], $as)->assertStatus(200);

        $this->assertSame([null, 'Bring a jacket.', null, 'Bring a jacket.'], array_map(fn (Event $event): ?string => $this->fresh($event)->note, $run));
        $this->assertSame([[$run[1]->public_id, ['note']], [$run[3]->public_id, ['note']]], $this->changes());
    }

    public function test_one_refusal_in_a_range_of_edits_changes_no_event_and_a_listing_choice_with_a_range_is_refused(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(3, publish: false);
        $this->assertInstanceOf(Event::class, $this->events->publish($run[2]));
        $course = $this->ground->membersCourse($this->money(2500), 4);
        $this->hooks->announced = [];

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[0]->public_id, ['courseId' => $course->id, 'range' => 'allEvents'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'courseFixed');
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[0]->public_id, ['title' => 'Range night, renamed', 'listingChoices' => [], 'range' => 'thisAndFollowing'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields', ['listingChoices' => 'Where a run is posted is set on its first event.']);

        $this->assertSame([null, null, null], array_map(fn (Event $event): ?int => $this->fresh($event)->course_id, $run));
        $this->assertSame(['Range night', 'Range night', 'Range night'], array_map(fn (Event $event): string => $this->titleOf($event), $run));
        $this->assertSame([], $this->changes());
    }

    public function test_the_access_follows_each_range_alone_or_beside_the_facts_and_announces_only_the_facts(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(4);
        $this->hooks->announced = [];

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[1]->public_id, ['access' => self::window(300), 'range' => 'thisAndFollowing'], $as)
            ->assertStatus(200)->assertJsonPath('access.startsBeforeSeconds', 300);
        $this->assertSame([900, 300, 300, 300], $this->windowsOf($run));
        $this->assertSame([], $this->changes(), 'The access announces nothing.');

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[0]->public_id, ['note' => 'Bring a jacket.', 'access' => self::window(1200), 'range' => 'thisEvent'], $as)->assertStatus(200);
        $this->assertSame([1200, 300, 300, 300], $this->windowsOf($run));
        $this->assertSame([[$run[0]->public_id, ['note']]], $this->changes(), 'The facts are announced once, without the access.');

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[1]->public_id, ['note' => 'Bring a lamp.', 'range' => 'allEvents'], $as)->assertStatus(200);
        $this->assertSame([1200, 300, 300, 300], $this->windowsOf($run), 'A change naming no access leaves each event\'s own.');

        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[2]->public_id.'/cancel', ['reason' => 'The room is closed.'], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[3]->public_id, ['access' => self::window(60), 'range' => 'allEvents'], $as)->assertStatus(200);
        $this->assertSame([60, 60, 300, 60], $this->windowsOf($run), 'A canceled event is left as it is.');
    }

    public function test_one_refusal_in_a_range_changes_the_access_of_no_event(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(3, publish: false);
        $this->assertInstanceOf(Event::class, $this->events->publish($run[2]));
        $course = $this->ground->membersCourse($this->money(2500), 4);
        $before = $this->auditEntries();

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[0]->public_id, ['courseId' => $course->id, 'access' => self::window(300), 'range' => 'allEvents'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'courseFixed');
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[0]->public_id, ['note' => 'Bring a jacket.', 'access' => [...self::window(300), 'areaIds' => [$this->unknownId()->value]], 'range' => 'allEvents'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame([900, 900, 900], $this->windowsOf($run));
        $this->assertSame([null, null, null], array_map(fn (Event $event): ?string => $this->fresh($event)->note, $run));
        $this->assertSame($before, $this->auditEntries());
    }

    public function test_instructors_of_this_and_following_events_and_of_all_events_replace_each_one_s_list(): void
    {
        [, $as] = $this->namingAdmin();
        $run = $this->classRunOf(4);
        [$first, $second] = [$this->people->person(), $this->people->person()];
        $this->onCourseList($run[0], [$first, $second]);
        $path = '/api/v1/events/'.$run[2]->public_id.'/instructors';

        $this->callOperationFromRead('PUT', $path, ['personIds' => [$first->public_id], 'range' => 'thisAndFollowing'], $as)->assertStatus(200);
        $taught = $this->teachersOf($run);
        $this->assertSame([[$first->id], [$first->id]], array_slice($taught, 2));
        $this->assertNotContains($first->id, $taught[0]);
        $this->assertNotContains($first->id, $taught[1]);

        $this->callOperationFromRead('PUT', $path, ['personIds' => [$second->public_id], 'range' => 'allEvents'], $as)->assertStatus(200);
        $this->assertSame([[$second->id], [$second->id], [$second->id], [$second->id]], $this->teachersOf($run));
    }

    public function test_a_person_not_on_the_course_s_list_refused_for_one_event_of_the_range_sets_nobody_on_any(): void
    {
        [, $as] = $this->namingAdmin();
        $run = $this->classRunOf(3);
        [$listed, $unlisted] = [$this->people->person(), $this->people->person()];
        $this->onCourseList($run[0], [$listed]);
        // Named on the first event already, before the course's list was asked, so it stays there unasked.
        DB::transaction(static fn (): bool => (new EventInstructor(['event_id' => $run[0]->id, 'person_id' => $unlisted->id]))->save());
        $before = $this->teachersOf($run);

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[0]->public_id.'/instructors', ['personIds' => [$listed->public_id, $unlisted->public_id], 'range' => 'allEvents'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'notCourseInstructor');

        $this->assertSame($before, $this->teachersOf($run), 'Nobody is set on any event, the first included.');
    }

    public function test_an_event_of_no_run_is_refused_the_two_ranges_of_an_edit_and_of_its_instructors(): void
    {
        [, $as] = $this->namingAdmin();
        $event = $this->events->event('Range evening', [$this->ground->category()], self::elsewhere(), $this->at(3), ['registration' => EventRegistration::None]);
        $host = $this->people->person();

        foreach (['thisAndFollowing', 'allEvents'] as $range) {
            $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['title' => 'Range evening, renamed', 'range' => $range], $as)
                ->assertStatus(400)->assertJsonPath('error.fields', ['range' => 'This event is not part of a run.']);
            $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/instructors', ['personIds' => [$host->public_id], 'range' => $range], $as)
                ->assertStatus(400)->assertJsonPath('error.fields', ['range' => 'This event is not part of a run.']);
        }

        $this->assertSame('Range evening', $this->titleOf($event));
        $this->assertSame([[]], $this->teachersOf([$event]));
    }

    public function test_a_moment_registration_closes_with_a_range_and_a_range_with_no_fact_are_refused_and_change_nothing(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(3);
        $path = '/api/v1/events/'.$run[0]->public_id;
        $closes = self::iso($this->at(1));

        $this->callOperationFromRead('PATCH', $path, ['registrationClosesAt' => $closes, 'range' => 'thisAndFollowing'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields', ['registrationClosesAt' => 'When registration closes is set on each event.']);
        $this->callOperationFromRead('PATCH', $path, ['range' => 'allEvents'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->assertSame([null, null, null], array_map(fn (Event $event): mixed => $this->fresh($event)->registration_closes_at, $run));
        $this->callOperationFromRead('PATCH', $path, ['registrationClosesAt' => $closes, 'range' => 'thisEvent'], $as)->assertStatus(200);
    }

    public function test_a_canceled_event_named_with_a_range_is_refused_and_changes_no_event(): void
    {
        [, $as] = $this->admin();
        $run = $this->runOf(3);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[1]->public_id.'/cancel', ['reason' => 'The room is closed.'], $as)->assertStatus(200);

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[1]->public_id, ['title' => 'Range night, renamed', 'range' => 'allEvents'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');

        $this->assertSame(['Range night', 'Range night', 'Range night'], array_map(fn (Event $event): string => $this->titleOf($event), $run));
    }

    public function test_an_event_that_holds_attendance_is_left_as_it_is_by_an_edit_and_by_instructors_of_all_events(): void
    {
        [, $as] = $this->namingAdmin();
        $run = $this->classRunOf(3);
        $teacher = $this->people->person();
        $this->onCourseList($run[0], [$teacher]);
        $held = array_values(array_map(intval(...), $this->stored(EventMeeting::class)->where('event_id', $run[1]->id)->pluck('id')->all()));
        $this->app->instance(MeetingAttendance::class, new class($held) implements MeetingAttendance
        {
            /**
             * Which meetings hold attendance, whatever is recorded at them.
             *
             * @param  list<int>  $held  The row keys of the meetings that hold attendance.
             */
            public function __construct(private readonly array $held) {}

            /**
             * Of some meetings, those given as holding attendance.
             *
             * @param  list<int>  $meetingKeys  The meetings' row keys.
             * @return list<int>
             */
            #[\Override]
            public function holdingAttendance(array $meetingKeys): array
            {
                return array_values(array_intersect($meetingKeys, $this->held));
            }
        });
        $before = $this->teachersOf([$run[1]])[0];

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$run[0]->public_id, ['note' => 'Bring gloves.', 'range' => 'allEvents'], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[0]->public_id.'/instructors', ['personIds' => [$teacher->public_id], 'range' => 'allEvents'], $as)->assertStatus(200);

        $this->assertSame(['Bring gloves.', null, 'Bring gloves.'], array_map(fn (Event $event): ?string => $this->fresh($event)->note, $run));
        $this->assertSame([[$teacher->id], $before, [$teacher->id]], $this->teachersOf($run));
    }

    public function test_instructors_of_all_events_leave_an_event_that_has_started(): void
    {
        $run = $this->classRunOf(3);
        $teacher = $this->people->person();
        $this->onCourseList($run[0], [$teacher]);
        $before = $this->teachersOf([$run[0]])[0];
        $this->travelTo($this->stored(EventMeeting::class)->where('event_id', $run[0]->id)->sole()->starts_at->addHour());
        [, $as] = $this->namingAdmin();

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[2]->public_id.'/instructors', ['personIds' => [$teacher->public_id], 'range' => 'allEvents'], $as)->assertStatus(200);

        $this->assertSame([$before, [$teacher->id], [$teacher->id]], $this->teachersOf($run));
    }

    public function test_an_event_that_keeps_a_repeat_with_no_other_event_yet_takes_the_two_ranges_of_an_edit_and_of_its_instructors(): void
    {
        [, $as] = $this->namingAdmin();
        [$event] = $this->repeated($this->events->event('Range season', [$this->ground->category()], self::elsewhere(), $this->at(2), ['registration' => EventRegistration::None]), ['frequency' => 'yearly']);
        $this->assertNotNull($this->fresh($event)->recurrence);
        $this->assertSame(0, $this->stored(Event::class)->where('first_of_run_event_id', $event->id)->count(), 'A run of one.');
        $host = $this->people->person();

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['title' => 'Range season, renamed', 'range' => 'allEvents'], $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/instructors', ['personIds' => [$host->public_id], 'range' => 'thisAndFollowing'], $as)->assertStatus(200);

        $this->assertSame('Range season, renamed', $this->titleOf($event));
        $this->assertSame([[$host->id]], $this->teachersOf([$event]));
    }

    /**
     * An admin who runs events and may see each person they name, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function namingAdmin(): array
    {
        return $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * A run of a general event made by a weekly repeat through the API, from two days on, its first event first.
     *
     * @param  int  $count  How many events it holds, its first among them.
     * @param  bool  $publish  Whether it is published.
     * @return list<Event>
     */
    private function runOf(int $count, bool $publish = true): array
    {
        $first = $this->events->event('Range night', [$this->ground->category()], self::elsewhere(), $this->at(2), ['registration' => EventRegistration::None], publish: $publish);

        return $this->repeated($first, ['frequency' => 'weekly', 'count' => $count]);
    }

    /**
     * A run of a published class made by a weekly repeat through the API, from two days on, its first event first.
     *
     * @param  int  $count  How many events it holds, its first among them.
     * @return list<Event>
     */
    private function classRunOf(int $count): array
    {
        $course = $this->ground->membersCourse($this->money(2500), 4);
        $first = $this->events->event('Range class', [$this->ground->category()], self::elsewhere(), $this->at(2), ['courseId' => $course->id]);

        return $this->repeated($first, ['frequency' => 'weekly', 'count' => $count]);
    }

    /**
     * An event repeated through the API, and the run it makes, its first event first.
     *
     * @param  Event  $first  The event.
     * @param  array<string, mixed>  $recurrence  The recurrence as the repeat takes it.
     * @return list<Event>
     */
    private function repeated(Event $first, array $recurrence): array
    {
        [, $as] = $this->admin();
        $this->callOperation('POST', '/api/v1/events/'.$first->public_id.'/repeat', ['recurrence' => $recurrence], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);

        return [$this->fresh($first), ...$this->stored(Event::class)->where('first_of_run_event_id', $first->id)->orderBy('id')->get()->all()];
    }

    /**
     * An event's title as it is stored.
     *
     * @param  Event  $event  The event.
     */
    private function titleOf(Event $event): string
    {
        return (string) $this->fresh($event)->title;
    }

    /**
     * Who teaches each event, by their row keys, ascending.
     *
     * @param  list<Event>  $events  The events.
     * @return list<list<int>>
     */
    private function teachersOf(array $events): array
    {
        return array_map(fn (Event $event): array => array_values(array_map(intval(...), $this->stored(EventInstructor::class)->where('event_id', $event->id)->orderBy('person_id')->pluck('person_id')->all())), $events);
    }

    /**
     * What an event's registrations open with no place: a window from so long before each meeting, a quarter of
     * an hour after, and an outside door that waits.
     *
     * @param  int  $before  The seconds before each meeting.
     * @return array<string, mixed>
     */
    private static function window(int $before): array
    {
        return ['areaIds' => [], 'tools' => [], 'startsBeforeSeconds' => $before, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true];
    }

    /**
     * How long before each meeting each event's window opens, as stored.
     *
     * @param  list<Event>  $events  The events.
     * @return list<int>
     */
    private function windowsOf(array $events): array
    {
        return array_map(fn (Event $event): int => $this->fresh($event)->access_starts_before_seconds, $events);
    }

    /**
     * The `event.changed` hooks announced since the record was emptied: each event's public id and the fields it says changed.
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    private function changes(): array
    {
        $changes = [];
        foreach ($this->hooks->announced as [$name, $about, $fields]) {
            if ($name === HookName::EventChanged) {
                $changes[] = [(string) $about['eventId'], $fields];
            }
        }

        return $changes;
    }
}
