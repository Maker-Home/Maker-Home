<?php

declare(strict_types=1);

namespace Tests\Feature\SessionChangeRequests;

use App\Enums\Catalogue\TaskListKey;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\Support\Database\CountsStatements;

/**
 * The rest of what requests to move or cancel a class do: one request of a class waits at a time, a move that changes
 * nothing is refused, a request is an item of the events role's task list while it waits, and the record passes the
 * audit census (EVT-11, QUE-2, QUE-3, MEM-14).
 */
final class SessionChangeRequestOperationsTest extends SessionChangeRequestsTestCase
{
    use CountsStatements;

    public function test_a_second_request_while_one_waits_is_refused_carrying_it_and_a_move_that_changes_nothing_is_refused(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        $this->ask($session, $this->moveBody($session, 0), $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $first = (string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(201)->json('id');

        $this->ask($session, $this->moveBody($session), $as)->assertStatus(409)->assertJsonPath('error.code', 'changeRequestPending')
            ->assertJsonPath('error.changeRequest', ['id' => $first, 'type' => 'cancel']);
    }

    public function test_a_page_of_four_requests_of_four_classes_costs_the_statements_of_one(): void
    {
        $as = $this->sessionsAdmin();
        $asked = function (): string {
            [$session, $teacher] = $this->taughtClass();

            return (string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $teacher)[1])->assertStatus(201)->json('id');
        };
        $page = fn (int $limit): \Closure => fn (): array => array_column((array) $this->callOperation('GET', '/api/v1/sessionChangeRequests?state=pending&limit='.$limit, headers: $as)->assertStatus(200)->json('items'), 'id');
        $made = [$asked()];
        $this->assertSame($made, $page(1)());
        $one = $this->statementCount($page(1));
        foreach (range(1, 3) as $more) {
            array_unshift($made, $asked());
        }

        $this->assertSame($made, $page(4)(), 'The newest four are the test\'s own, each of a class and an instructor of its own.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    public function test_a_move_asked_is_bounded_as_an_instructors_own_scheduling_is(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        $move = fn (array $times): array => ['type' => 'move', 'reason' => 'I am away that week.', ...$this->inSessionArea($session, $times)];
        $before = $this->stored(SessionChangeRequest::class)->count();

        $this->ask($session, $move(['startsAt' => self::iso($session->starts_at->addDay()), 'endsAt' => self::iso($session->starts_at->addDays(61))]), $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['endsAt' => 'A class of '.$this->programOf($session)->name.' is '.$this->lengthOf($session).' long.']);
        $this->ask($session, $move(['startsAt' => self::iso($this->at(366))]), $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['startsAt' => 'A class you schedule starts at most a year ahead.']);
        $this->ask($session, $move(['startsAt' => self::iso($this->at(-30))]), $as)
            ->assertStatus(400)->assertJsonPath('error.fields', ['startsAt' => 'The start time must be in the future.']);
        $this->ask($session, ['type' => 'cancel', 'reason' => str_repeat('a', 501)], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->assertSame($before, $this->stored(SessionChangeRequest::class)->count(), 'Nothing is asked past a bound.');
        $this->ask($session, $move(['startsAt' => self::iso($session->starts_at->addDay()), 'endsAt' => self::iso($session->ends_at->addDay())]), $as)
            ->assertStatus(201)->assertJsonPath('move.endsAt', self::iso($session->ends_at->addDay()));
    }

    public function test_a_move_of_a_class_that_holds_attendance_is_refused_when_it_is_asked(): void
    {
        $session = $this->aClass(2);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $registration = $this->registered($session);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $this->checkIn($session, $registration, $as)->assertStatus(201);
        $before = $this->stored(SessionChangeRequest::class)->count();

        $this->ask($session, ['type' => 'move', 'reason' => 'Later is better.', ...$this->inSessionArea($session, ['startsAt' => self::iso($session->starts_at->addHour())])], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'attendanceTaken');

        $this->assertSame($before, $this->stored(SessionChangeRequest::class)->count());
        $this->travelBack();
    }

    public function test_an_end_left_out_is_worked_out_when_it_is_asked_and_kept_so_a_later_length_changes_nothing(): void
    {
        [$session, $teacher] = $this->taughtClass(10);
        $length = $session->starts_at->diffInSeconds($session->ends_at);
        $asked = $this->ask($session, $this->moveBody($session, 3), $this->signedIn(person: $teacher)[1])->assertStatus(201)
            ->assertJsonPath('move.endsAt', self::iso($session->ends_at->addDays(3)));
        DB::transaction(function () use ($session): void {
            $program = $this->programOf($session);
            $program->length_seconds = 86_400;
            $program->save();
        });

        $this->approve((string) $asked->json('id'), $this->sessionsAdmin())->assertStatus(200);

        $moved = $this->stored(Session::class)->whereKey($session->id)->sole();
        $this->assertSame((int) $length, (int) $moved->starts_at->diffInSeconds($moved->ends_at), 'What is approved is what was asked.');
    }

    public function test_a_request_is_an_item_of_the_events_task_list_while_it_waits(): void
    {
        $taskList = $this->taskList();
        $this->assertSame(['Requests from instructors', ['Events']], [$taskList->name, $taskList->startingRoles]);
        $made = [];
        foreach (['decline', 'withdraw', 'approve'] as $end) {
            [$session, $teacher] = $this->taughtClass();
            [, $as] = $this->signedIn(person: $teacher);
            $made[$end] = [(string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->json('id'), $as];
        }
        $before = $taskList->reader()->count();

        foreach ($made as [$id]) {
            $item = $taskList->reader()->find($this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole()->publicId());
            $this->assertNotNull($item);
            $this->assertSame('sessionChangeRequest', $item->type->value);
            $this->assertSame($this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole()->requested_by_person_id, $item->person?->id);
        }
        $this->decline($made['decline'][0], $this->sessionsAdmin())->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/sessionChangeRequests/'.$made['withdraw'][0], headers: $made['withdraw'][1])->assertStatus(200)->assertJsonPath('state', 'withdrawn');
        $this->approve($made['approve'][0], $this->sessionsAdmin())->assertStatus(200);

        foreach ($made as [$id]) {
            $this->assertNull($taskList->reader()->find($this->stored(SessionChangeRequest::class)->where('public_id', $id)->sole()->publicId()));
        }
        $this->assertSame($before - 3, $taskList->reader()->count());
    }

    public function test_the_classs_answer_names_the_request_waiting_to_its_instructor_and_an_events_admin_alone(): void
    {
        $session = $this->aClass(5);
        $teacher = $this->member(null);
        $this->teach($session, [$teacher]);
        $this->registered($session);
        [, $as] = $this->signedIn(person: $teacher);
        $id = (string) $this->ask($session, $this->moveBody($session), $as)->json('id');

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonPath('pendingChangeRequest', ['id' => $id, 'type' => 'move']);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->sessionsAdmin())->assertStatus(200)->assertJsonPath('pendingChangeRequest.id', $id);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->signedIn(person: $this->member(null))[1])->assertStatus(200)->assertJsonMissingPath('pendingChangeRequest');
    }

    public function test_the_record_passes_the_census_and_the_database_holds_one_pending_request_of_a_class(): void
    {
        $this->assertSame([], AuditedModelCensus::findings([SessionChangeRequest::class]));
        $this->assertContains('session_change_requests', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['session_change_requests']));
        $this->assertStringContainsString("WHERE (state = 'pending'::text)", (string) DB::scalar("select indexdef from pg_indexes where indexname = 'session_change_requests_one_pending'"));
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
     * How long a class is, as the refusal of a wrong end words it: the fixture's programs are whole hours.
     *
     * @param  Session  $session  The class.
     */
    private function lengthOf(Session $session): string
    {
        $hours = intdiv((int) $session->starts_at->diffInSeconds($session->ends_at), 3600);

        return $hours.($hours === 1 ? ' hour' : ' hours');
    }
}
