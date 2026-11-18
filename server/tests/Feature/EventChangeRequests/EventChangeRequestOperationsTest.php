<?php

declare(strict_types=1);

namespace Tests\Feature\EventChangeRequests;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Models\EventChangeRequests\EventChangeRequest;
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
 * audit census with one request of a class pending at a time held by the database.
 */
final class EventChangeRequestOperationsTest extends EventChangeRequestsTestCase
{
    public function test_a_second_request_while_one_waits_is_refused_carrying_it_and_a_move_that_changes_nothing_is_refused(): void
    {
        [$event, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        $this->ask($event, $this->moveBody($event, 0), $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $first = (string) $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $as)->assertStatus(201)->json('id');

        $this->ask($event, $this->moveBody($event), $as)->assertStatus(409)->assertJsonPath('error.code', 'changeRequestPending')
            ->assertJsonPath('error.changeRequest', ['id' => $first, 'type' => 'cancel']);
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
        $this->callOperation('DELETE', '/api/v1/eventChangeRequests/'.$made['withdraw'][0], headers: $made['withdraw'][1])->assertStatus(204);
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
        [, $as] = $this->signedIn(person: $teacher);
        $id = (string) $this->ask($event, $this->moveBody($event), $as)->json('id');

        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->assertJsonPath('pendingChangeRequest', ['id' => $id, 'type' => 'move']);
        $this->callOperation('GET', '/api/v1/managedEvents/'.$event->public_id, headers: $this->eventsAdmin())->assertStatus(200)->assertJsonPath('event.pendingChangeRequest.id', $id);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $this->signedIn(person: $this->member(null))[1])->assertStatus(200)->assertJsonMissingPath('pendingChangeRequest');
    }

    public function test_a_merge_carries_who_asked_and_who_decided(): void
    {
        [$event, $teacher] = $this->taughtClass();
        $id = (string) $this->ask($event, ['type' => 'cancel', 'reason' => 'I have to be away.'], $this->signedIn(person: $teacher)[1])->json('id');
        [$admin, $as] = $this->signedIn([Permission::EventsEventManage]);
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
}
