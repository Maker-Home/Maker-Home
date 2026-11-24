<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who is told that an event is one of a repeating run (docs/design.md EVT-11, EVT-15): the full set, since it
 * widens what a caller learns. A caller who may set the event's links now (`yours.maySetLinks`), its instructor
 * on the whole answer and on the short one alike, and a caller who reads every event are given `inRun`, true for
 * the run's first event and for each repeat, and false for an event of no run; a visitor, a member not
 * registered, a person registered and a key that does not read every event are given nothing of a run, the field
 * left out. It is read from each event's own row, so a page of events makes no statement more for it.
 */
final class EventInRunReadersTest extends InstructorClassActsTestCase
{
    public function test_whoever_may_set_the_links_and_whoever_reads_every_event_are_told_it_is_of_a_run_and_nobody_else(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $repeat = $this->repeated($event, $admin)[0];
        $registrant = $this->member(null);
        $this->registered($event, $registrant);
        $asTeacher = $this->signedIn(person: $teacher)[1];

        $given = [
            'its instructor' => $asTeacher,
            'whoever reads every event' => $admin,
            'a key that reads every event' => KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsEventView, Permission::EventsEventPublisherView])),
        ];
        foreach ($given as $who => $as) {
            $this->assertTrue($this->read($event, $as)->json('inRun'), $who.', the run\'s first event.');
            $this->assertTrue($this->read($repeat, $as)->json('inRun'), $who.', a repeat.');
        }
        $notGiven = [
            'a visitor' => [],
            'a member not registered' => $this->signedIn(person: $this->member(null))[1],
            'a person registered' => $this->signedIn(person: $registrant)[1],
            'a key that does not read every event' => KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsEventTextEdit])),
        ];
        foreach ($notGiven as $who => $as) {
            foreach ([$event, $repeat] as $one) {
                $this->assertArrayNotHasKey('inRun', (array) $this->read($one, $as)->json(), $who);
            }
        }

        [$alone, $itsTeacher] = $this->taughtEvent(12);
        $this->read($alone, $this->signedIn(person: $itsTeacher)[1])->assertJsonPath('inRun', false);
        $this->read($alone, $admin)->assertJsonPath('inRun', false);
    }

    public function test_the_short_answer_tells_the_class_s_instructor_outside_its_audience_and_nobody_else_outside_it(): void
    {
        $class = $this->membersClass(days: 6);
        $teacher = $this->people->withSignIn();
        $this->teach($class, [$teacher]);
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->repeated($class, $admin);

        $this->read($class, $this->signedIn(person: $teacher)[1])->assertJsonPath('whole', false)->assertJsonPath('yours.maySetLinks', true)->assertJsonPath('inRun', true);
        $stranger = $this->read($class, $this->signedIn()[1])->assertJsonPath('whole', false);
        $this->assertArrayNotHasKey('inRun', (array) $stranger->json());
    }

    public function test_a_page_of_the_run_tells_its_instructor_with_no_statement_about_the_run(): void
    {
        [$event, $teacher] = $this->taughtEvent();
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->repeated($event, $admin);
        $asTeacher = $this->signedIn(person: $teacher)[1];
        $today = $this->at(0);
        $page = '/api/v1/events?from='.$today->modify('-1 day')->format('Y-m-d').'&until='.$today->modify('+60 days')->format('Y-m-d').'&instructorId='.$teacher->public_id;

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $items = (array) $this->callOperation('GET', $page, headers: $asTeacher)->assertStatus(200)->json('items');
            $statements = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains((string) $query['query'], 'first_of_run_event_id'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame([true, true, true], array_map(static fn (mixed $item): mixed => is_array($item) ? $item['inRun'] ?? null : null, $items));
        $this->assertSame([], array_values($statements), 'Nothing is read of the run but each event\'s own row.');
    }

    /**
     * Repeat an event twice more, weekly, by an admin, as the operation does.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $admin  The admin's headers.
     * @return list<Event> The repeats, in order.
     */
    private function repeated(Event $event, array $admin): array
    {
        $made = (array) $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$admin, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');

        return array_values(array_map(fn (mixed $one): Event => $this->stored(Event::class)->where('public_id', is_array($one) ? $one['id'] : '')->sole(), $made));
    }

    /**
     * Read an event by its id, as a caller.
     *
     * @param  Event  $event  The event.
     * @param  array<string, string>  $as  The caller's headers; none for a visitor.
     * @return TestResponse<Response>
     */
    private function read(Event $event, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200);
    }
}
