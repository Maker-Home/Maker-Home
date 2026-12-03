<?php

declare(strict_types=1);

namespace Tests\Feature\EventChangeRequests;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\EventMeeting;
use App\Services\EventChangeRequests\EventChangeRequestReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The rest of what requests to move or cancel a class do (docs/design.md EVT-11, QUE-2, QUE-3, MEM-14):
 * one request of a class waits at a time, and a second is refused carrying the first; a move that changes
 * nothing is refused; a request is an item of the events role's queue while it waits and leaves when it is
 * decided or withdrawn; the class's answer names the request waiting to its instructor and to an admin who
 * runs events, and to nobody else; a merge carries who asked and who decided; and the record passes the
 * audit census with one request of a class pending at a time held by the database. A move asked is bounded
 * as an instructor's own scheduling is, a move of a meeting that holds attendance is refused at asking, an
 * end left out is worked out when the request is made and kept, and a reason is as long as an admin's own.
 */
final class EventChangeRequestOperationsTest extends EventChangeRequestsTestCase
{
    /** What an admin who runs events and decides change requests holds. */
    private const array EVENTS_ADMIN = [Permission::EventsEventChangeRequestApprove, Permission::EventsEventChangeRequestDecline, Permission::EventsEventChangeRequestView, Permission::EventsEventChangeRequestListView, Permission::EventsEventView, Permission::EventsEventEdit, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventPublish, Permission::EventsEventPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView];

    public function test_a_second_request_while_one_waits_is_refused_carrying_it_and_a_move_that_changes_nothing_is_refused(): void
    {
        [$event, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        $this->ask($event, $this->moveBody($event, 0), $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $first = (string) $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(201)->json('id');

        $this->ask($event, $this->moveBody($event), $as)->assertStatus(409)->assertJsonPath('error.code', 'changeRequestPending')
            ->assertJsonPath('error.changeRequest', ['id' => $first, 'type' => 'cancel']);
    }

    public function test_a_move_asked_is_bounded_as_an_instructors_own_scheduling_is(): void
    {
        [$event, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        $meeting = $this->meetings($event)[0];
        $move = fn (array $meetings): array => ['type' => 'move', 'reason' => 'I am away that week.', 'meetings' => $this->inEventArea($event, $meetings)];
        $before = $this->stored(EventChangeRequest::class)->count();

        $this->ask($event, $move([['id' => $meeting->public_id, 'startsAt' => self::iso($meeting->starts_at->addDay()), 'endsAt' => self::iso($meeting->starts_at->addDays(61))]]), $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['meetings.0.endsAt' => 'A meeting of '.$this->courseOf($event)->name.' is '.$this->lengthOf($meeting).' long.']);
        $this->ask($event, $move(array_map(fn (int $day): array => ['startsAt' => self::iso($this->at($day))], range(2, 14))), $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['meetings']]]);
        $this->ask($event, $move([['id' => $meeting->public_id, 'startsAt' => self::iso($this->at(366))]]), $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['meetings.0.startsAt' => 'A class you schedule starts at most a year ahead.']);
        $this->ask($event, $move([['id' => $meeting->public_id, 'startsAt' => self::iso($this->at(-30))]]), $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['meetings.0.startsAt' => 'The start time must be in the future.']);
        $this->ask($event, ['type' => 'cancel', 'reason' => str_repeat('a', 501)], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->assertSame($before, $this->stored(EventChangeRequest::class)->count(), 'Nothing is asked past a bound.');
        $this->ask($event, $move([['id' => $meeting->public_id, 'startsAt' => self::iso($meeting->starts_at->addDay()), 'endsAt' => self::iso($meeting->ends_at->addDay())]]), $as)
            ->assertStatus(201)->assertJsonPath('move.meetings.0.endsAt', self::iso($meeting->ends_at->addDay()));
        $this->callOperationFromRead('DELETE', '/api/v1/eventChangeRequests/'.$this->stored(EventChangeRequest::class)->where('event_id', $event->id)->sole()->public_id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'withdrawn');

        [$under, $underTeacher] = [$this->aClass(1, meetings: 2), $this->people->withSignIn()];
        $this->teach($under, [$underTeacher]);
        [$first, $second] = $this->meetings($under);
        $this->travelTo($first->starts_at->addMinute());
        $this->ask($under, $move([['id' => $first->public_id, 'startsAt' => self::iso($first->starts_at)], ['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at->addDay())]]), $this->signedIn(person: $underTeacher)[1])
            ->assertStatus(201);
        $this->travelBack();
    }

    public function test_a_move_of_a_meeting_that_holds_attendance_is_refused_when_it_is_asked(): void
    {
        $event = $this->aClass(2, meetings: 2);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        [$first, $second] = $this->meetings($event);
        $this->travelTo($first->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $this->checkIn($event, $registration, $first, $as)->assertStatus(201);
        $before = $this->stored(EventChangeRequest::class)->count();

        $this->ask($event, ['type' => 'move', 'reason' => 'Later is better.', 'meetings' => $this->inEventArea($event, [
            ['id' => $first->public_id, 'startsAt' => self::iso($first->starts_at->addHour())],
            ['id' => $second->public_id, 'startsAt' => self::iso($second->starts_at)],
        ])], $as)->assertStatus(409)->assertJsonPath('error.code', 'meetingHasAttendance')->assertJsonStructure(['error' => ['fields' => ['meetings.0']]]);

        $this->assertSame($before, $this->stored(EventChangeRequest::class)->count());
        $this->travelBack();
    }

    public function test_an_end_left_out_is_worked_out_when_it_is_asked_and_kept_so_a_later_length_changes_nothing(): void
    {
        [$event, $teacher] = $this->taughtClass(10);
        $meeting = $this->meetings($event)[0];
        $length = $meeting->starts_at->diffInSeconds($meeting->ends_at);
        $asked = $this->ask($event, $this->moveBody($event, 3), $this->signedIn(person: $teacher)[1])->assertStatus(201)
            ->assertJsonPath('move.meetings.0.endsAt', self::iso($meeting->ends_at->addDays(3)));
        DB::transaction(function () use ($event): void {
            $course = $this->courseOf($event);
            $course->length_seconds = 86_400;
            $course->save();
        });

        $this->approve((string) $asked->json('id'), $this->eventsAdmin())->assertStatus(200);

        $moved = $this->meetings($event)[0];
        $this->assertSame((int) $length, (int) $moved->starts_at->diffInSeconds($moved->ends_at), 'What is approved is what was asked.');
    }

    public function test_a_request_is_an_item_of_the_events_queue_while_it_waits(): void
    {
        $queue = $this->queue();
        $this->assertSame(['Requests from instructors', ['Events']], [$queue->name, $queue->startingRoles]);
        $made = [];
        foreach (['decline', 'withdraw', 'approve'] as $end) {
            [$event, $teacher] = $this->taughtClass();
            [, $as] = $this->signedIn(person: $teacher);
            $made[$end] = [(string) $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->json('id'), $as];
        }
        $before = $queue->reader()->count();

        foreach ($made as [$id]) {
            $item = $queue->reader()->find($this->stored(EventChangeRequest::class)->where('public_id', $id)->sole()->publicId());
            $this->assertNotNull($item);
            $this->assertSame('eventChangeRequest', $item->type->value);
            $this->assertSame($this->stored(EventChangeRequest::class)->where('public_id', $id)->sole()->requested_by_person_id, $item->person?->id);
        }
        $this->decline($made['decline'][0], $this->eventsAdmin())->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/eventChangeRequests/'.$made['withdraw'][0], headers: $made['withdraw'][1])->assertStatus(200)->assertJsonPath('state', 'withdrawn');
        $this->approve($made['approve'][0], $this->eventsAdmin())->assertStatus(200);

        foreach ($made as [$id]) {
            $this->assertNull($queue->reader()->find($this->stored(EventChangeRequest::class)->where('public_id', $id)->sole()->publicId()));
        }
        $this->assertSame($before - 3, $queue->reader()->count());
    }

    public function test_the_classs_answer_names_the_request_waiting_to_its_instructor_and_an_events_admin_alone(): void
    {
        $event = $this->aClass(5);
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $this->registered($event);
        [, $as] = $this->signedIn(person: $teacher);
        $id = (string) $this->ask($event, $this->moveBody($event), $as)->json('id');

        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->assertJsonPath('pendingChangeRequest', ['id' => $id, 'type' => 'move']);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $this->eventsAdmin())->assertStatus(200)->assertJsonPath('pendingChangeRequest.id', $id);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $this->signedIn(person: $this->member(null))[1])->assertStatus(200)->assertJsonMissingPath('pendingChangeRequest');
    }

    public function test_a_merge_carries_who_asked_and_who_decided(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $id = (string) $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $teacher)[1])->json('id');
        [$admin, $as] = $this->signedIn(self::EVENTS_ADMIN);
        $this->decline($id, $as)->assertStatus(200);
        $keptTeacher = $this->people->person();
        $keptAdmin = $this->people->person();
        $holder = $this->app->make(EventChangeRequestReferenceHolder::class);

        $this->assertNull($holder->refusalToMerge(new PersonMerge($teacher, $keptTeacher, null)));
        DB::transaction(static function () use ($holder, $teacher, $keptTeacher, $admin, $keptAdmin): void {
            $holder->moveReferences(new PersonMerge($teacher, $keptTeacher, null));
            $holder->moveReferences(new PersonMerge($admin, $keptAdmin, null));
        });

        $stored = $this->stored(EventChangeRequest::class)->where('public_id', $id)->sole();
        $this->assertSame([$keptTeacher->id, $keptAdmin->id], [$stored->requested_by_person_id, $stored->decided_by_person_id]);
    }

    public function test_the_record_passes_the_census_and_the_database_holds_one_pending_request_of_a_class(): void
    {
        $this->assertSame([], AuditedModelCensus::findings([EventChangeRequest::class]));
        $this->assertContains('event_change_requests', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['event_change_requests']));
        $this->assertStringContainsString("WHERE (state = 'pending'::text)", (string) DB::scalar("select indexdef from pg_indexes where indexname = 'event_change_requests_one_pending'"));
    }

    /**
     * The queue of requests from instructors, as declared.
     */
    private function queue(): QueueDeclaration
    {
        $queue = $this->app->make(QueueDeclarations::class)->find(QueueKey::InstructorRequests);
        $this->assertNotNull($queue);

        return $queue;
    }

    /**
     * How long a meeting is, as the refusal of a wrong end words it: the fixture's courses are whole hours.
     *
     * @param  EventMeeting  $meeting  The meeting.
     */
    private function lengthOf(EventMeeting $meeting): string
    {
        $hours = intdiv((int) $meeting->starts_at->diffInSeconds($meeting->ends_at), 3600);

        return $hours.($hours === 1 ? ' hour' : ' hours');
    }
}
