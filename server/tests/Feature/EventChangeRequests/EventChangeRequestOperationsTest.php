<?php

declare(strict_types=1);

namespace Tests\Feature\EventChangeRequests;

use App\Enums\Catalogue\TaskListKey;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The rest of what requests to move or cancel a class do (docs/design.md EVT-11, QUE-2, QUE-3, MEM-14): one
 * request of a class waits at a time, and a second is refused carrying the first; a move that changes nothing
 * is refused; a request is an item of the events role's task list while it waits and leaves when it is decided or
 * withdrawn; the class's answer names the request waiting to its instructor and to an admin who runs events,
 * and to nobody else; and the record passes the audit census with one request of a class pending at a time
 * held by the database. A move asked is bounded as an instructor's own scheduling is, a move of a class
 * that holds attendance is refused at asking, an end left out is worked out when the request is made and
 * kept, and a reason is as long as an admin's own.
 */
final class EventChangeRequestOperationsTest extends EventChangeRequestsTestCase
{
    public function test_a_second_request_while_one_waits_is_refused_carrying_it_and_a_move_that_changes_nothing_is_refused(): void
    {
        [$event, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        $this->ask($event, $this->moveBody($event, 0), $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $first = (string) $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(201)->json('id');

        $this->ask($event, $this->moveBody($event), $as)->assertStatus(409)->assertJsonPath('error.code', 'changeRequestPending')
            ->assertJsonPath('error.changeRequest', ['id' => $first, 'type' => 'cancel']);
    }

    public function test_a_move_asked_is_bounded_as_an_instructors_own_scheduling_is(): void
    {
        [$event, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        $move = fn (array $times): array => ['type' => 'move', 'reason' => 'I am away that week.', ...$this->inEventArea($event, $times)];
        $before = $this->stored(EventChangeRequest::class)->count();

        $this->ask($event, $move(['startsAt' => self::iso($event->starts_at->addDay()), 'endsAt' => self::iso($event->starts_at->addDays(61))]), $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['endsAt' => 'A class of '.$this->courseOf($event)->name.' is '.$this->lengthOf($event).' long.']);
        $this->ask($event, $move(['startsAt' => self::iso($this->at(366))]), $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['startsAt' => 'A class you schedule starts at most a year ahead.']);
        $this->ask($event, $move(['startsAt' => self::iso($this->at(-30))]), $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['startsAt' => 'The start time must be in the future.']);
        $this->ask($event, ['type' => 'cancel', 'reason' => str_repeat('a', 501)], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->assertSame($before, $this->stored(EventChangeRequest::class)->count(), 'Nothing is asked past a bound.');
        $this->ask($event, $move(['startsAt' => self::iso($event->starts_at->addDay()), 'endsAt' => self::iso($event->ends_at->addDay())]), $as)
            ->assertStatus(201)->assertJsonPath('move.endsAt', self::iso($event->ends_at->addDay()));
    }

    public function test_a_move_of_a_class_that_holds_attendance_is_refused_when_it_is_asked(): void
    {
        $event = $this->aClass(2);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event);
        $this->travelTo($event->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $this->checkIn($event, $registration, $as)->assertStatus(201);
        $before = $this->stored(EventChangeRequest::class)->count();

        $this->ask($event, ['type' => 'move', 'reason' => 'Later is better.', ...$this->inEventArea($event, ['startsAt' => self::iso($event->starts_at->addHour())])], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'attendanceTaken');

        $this->assertSame($before, $this->stored(EventChangeRequest::class)->count());
        $this->travelBack();
    }

    public function test_an_end_left_out_is_worked_out_when_it_is_asked_and_kept_so_a_later_length_changes_nothing(): void
    {
        [$event, $teacher] = $this->taughtClass(10);
        $length = $event->starts_at->diffInSeconds($event->ends_at);
        $asked = $this->ask($event, $this->moveBody($event, 3), $this->signedIn(person: $teacher)[1])->assertStatus(201)
            ->assertJsonPath('move.endsAt', self::iso($event->ends_at->addDays(3)));
        DB::transaction(function () use ($event): void {
            $course = $this->courseOf($event);
            $course->length_seconds = 86_400;
            $course->save();
        });

        $this->approve((string) $asked->json('id'), $this->eventsAdmin())->assertStatus(200);

        $moved = $this->stored(Event::class)->whereKey($event->id)->sole();
        $this->assertSame((int) $length, (int) $moved->starts_at->diffInSeconds($moved->ends_at), 'What is approved is what was asked.');
    }

    public function test_a_request_is_an_item_of_the_events_task_list_while_it_waits(): void
    {
        $taskList = $this->taskList();
        $this->assertSame(['Requests from instructors', ['Events']], [$taskList->name, $taskList->startingRoles]);
        $made = [];
        foreach (['decline', 'withdraw', 'approve'] as $end) {
            [$event, $teacher] = $this->taughtClass();
            [, $as] = $this->signedIn(person: $teacher);
            $made[$end] = [(string) $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->json('id'), $as];
        }
        $before = $taskList->reader()->count();

        foreach ($made as [$id]) {
            $item = $taskList->reader()->find($this->stored(EventChangeRequest::class)->where('public_id', $id)->sole()->publicId());
            $this->assertNotNull($item);
            $this->assertSame('eventChangeRequest', $item->type->value);
            $this->assertSame($this->stored(EventChangeRequest::class)->where('public_id', $id)->sole()->requested_by_person_id, $item->person?->id);
        }
        $this->decline($made['decline'][0], $this->eventsAdmin())->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/eventChangeRequests/'.$made['withdraw'][0], headers: $made['withdraw'][1])->assertStatus(200)->assertJsonPath('state', 'withdrawn');
        $this->approve($made['approve'][0], $this->eventsAdmin())->assertStatus(200);

        foreach ($made as [$id]) {
            $this->assertNull($taskList->reader()->find($this->stored(EventChangeRequest::class)->where('public_id', $id)->sole()->publicId()));
        }
        $this->assertSame($before - 3, $taskList->reader()->count());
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

    public function test_the_record_passes_the_census_and_the_database_holds_one_pending_request_of_a_class(): void
    {
        $this->assertSame([], AuditedModelCensus::findings([EventChangeRequest::class]));
        $this->assertContains('event_change_requests', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['event_change_requests']));
        $this->assertStringContainsString("WHERE (state = 'pending'::text)", (string) DB::scalar("select indexdef from pg_indexes where indexname = 'event_change_requests_one_pending'"));
    }

    /**
     * The task list of requests from instructors, as declared.
     */
    private function taskList(): TaskListDeclaration
    {
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::InstructorRequests);
        $this->assertNotNull($taskList);

        return $taskList;
    }

    /**
     * How long a class is, as the refusal of a wrong end words it: the fixture's courses are whole hours.
     *
     * @param  Event  $event  The class.
     */
    private function lengthOf(Event $event): string
    {
        $hours = intdiv((int) $event->starts_at->diffInSeconds($event->ends_at), 3600);

        return $hours.($hours === 1 ? ' hour' : ' hours');
    }
}
