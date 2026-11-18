<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledEvent;
use App\Models\Closures\Closure;
use App\Models\Events\Event;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Support\Hooks\HookAnnouncement;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * Declaring a closure (docs/design.md EVT-27, EVT-8, D107): each event marked to cancel is canceled with the
 * closure's reason as an admin's cancel does it, its registrations canceled and refunded; each event whose
 * instructor is asked and each event left out is kept as it is; the closure is kept with who declared it,
 * audited, and announced with its id and period. A repeat with its key declares once and cancels once. One
 * event that cannot be canceled leaves nothing changed. Each refusal names its field and changes nothing.
 * Closures are listed newest first, each with where it stands, worked out.
 */
final class ClosureDeclarationsTest extends ClosuresTestCase
{
    public function test_a_closure_cancels_what_is_marked_asks_what_is_asked_and_keeps_what_is_left_out(): void
    {
        $canceled = $this->aClass(2);
        $member = $this->member();
        $registration = $this->registered($canceled, $member);
        [$asked, $teacher] = [$this->aClass(4), $this->people->withSignIn()];
        $this->teach($asked, [$teacher]);
        $kept = $this->aClass(6);
        [$admin, $as] = $this->signedIn([Permission::EventsClosureDeclare]);

        $response = $this->declareClosure($this->closureBody([[$canceled, 'cancel'], [$asked, 'askInstructor']]), $as)->assertStatus(201);

        $closure = $this->closureOf($response);
        $this->assertSame([$admin->id, 'A storm is coming.', 'The space is closed while the storm passes.', null], [$closure->declared_by_person_id, $closure->reason, $closure->announcement, $closure->lifted_at]);
        $stored = $this->stored(Event::class)->whereKey($canceled->id)->sole();
        $this->assertNotNull($stored->canceled_at);
        $this->assertSame('A storm is coming.', $stored->cancel_reason);
        $this->assertNull($this->stored(Event::class)->whereKey($asked->id)->sole()->canceled_at, 'An event whose instructor is asked is not canceled.');
        $this->assertNull($this->stored(Event::class)->whereKey($kept->id)->sole()->canceled_at, 'An event left out is kept as it is.');
        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::EventCanceled->value)->whereRaw("ids->>'eventId' = ?", [$canceled->public_id])->count());
        $this->assertSame(0, DB::table('hook_outbox')->where('name', HookName::EventCanceled->value)->whereRaw("ids->>'eventId' = ?", [$kept->public_id])->count());
        $hook = DB::table('hook_outbox')->where('name', HookName::ClosureDeclared->value)->whereRaw("ids->>'closureId' = ?", [$closure->public_id])->sole();
        $facts = json_decode((string) $hook->facts, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([self::iso($closure->starts_at), self::iso($closure->ends_at)], [$facts['startsAt'] ?? null, $facts['endsAt'] ?? null]);
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'closure')->where('record_public_id', $closure->public_id)->where('action', 'created')->count());
        $response->assertJsonPath('state', 'declared')->assertJsonPath('announcement', 'The space is closed while the storm passes.');
        $this->assertArrayNotHasKey('events', (array) $response->json());

        $book = $this->app->make(EventBook::class);
        $this->asJobs(function () use ($canceled, $admin): void {
            $this->app->make(CancelRegistrationsOfCanceledEvent::class)->handle(new HookAnnouncement($this->unknownId(), HookName::EventCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $canceled->public_id], [], [], null, $admin->public_id, null));
        });
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at, 'Its registrations are canceled, as for any cancel.');
        $this->assertNotNull($book->find($canceled->public_id));
    }

    public function test_a_repeat_with_its_key_declares_once_and_cancels_once(): void
    {
        $event = $this->aClass(3);
        $as = $this->boardAdmin();
        $headers = [...$as, 'Idempotency-Key' => 'closure-'.$this->unknownId()->value];
        $before = $this->stored(Closure::class)->count();

        // One body, sent twice: a body built again a second later would be another body under the same key.
        $body = $this->closureBody([[$event, 'cancel']]);
        $first = $this->declareClosure($body, $headers)->assertStatus(201);
        $second = $this->declareClosure($body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame($before + 1, $this->stored(Closure::class)->count());
        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::EventCanceled->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->count());
        $this->assertSame(1, $this->closureHooks(HookName::ClosureDeclared, (string) $first->json('id')));
    }

    public function test_an_event_that_cannot_be_canceled_leaves_nothing_changed(): void
    {
        $later = $this->aClass(3);
        $over = $this->aClass(1);
        $this->travelTo($this->meetings($over)[0]->ends_at->addHour());
        $as = $this->boardAdmin();
        $before = $this->stored(Closure::class)->count();

        $this->answered($this->declareClosure($this->closureBody([[$later, 'cancel'], [$over, 'cancel']], -2), $as), 409, 'one event over')
            ->assertJsonPath('error.code', 'eventEnded')->assertJsonPath('error.fields', ['events.1.eventId' => 'This event is over.']);

        $this->assertSame($before, $this->stored(Closure::class)->count());
        $this->assertNull($this->stored(Event::class)->whereKey($later->id)->sole()->canceled_at, 'The event canceled before it is put back.');
        $this->assertSame(0, DB::table('hook_outbox')->where('name', HookName::EventCanceled->value)->whereRaw("ids->>'eventId' = ?", [$later->public_id])->count());
        $this->travelBack();
    }

    public function test_each_refusal_names_its_field_and_changes_nothing(): void
    {
        $event = $this->aClass(3);
        $draft = $this->events->event('Draft class', [$this->category], EventFixture::area($this->ground->area()), $this->at(5), publish: false);
        $gone = $this->aClass(7);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($gone, 'The room flooded.'));
        $far = $this->aClass(30);
        $as = $this->boardAdmin();
        $before = $this->stored(Closure::class)->count();
        $body = $this->closureBody([[$event, 'cancel']]);

        $refusals = [
            'an end before the start' => [['endsAt' => self::iso(CarbonImmutable::now()->subDay())], 400, 'malformed', 'endsAt'],
            'longer than 366 days' => [['endsAt' => self::iso(CarbonImmutable::now()->addDays(400))], 400, 'malformed', 'endsAt'],
            'an event named twice' => [['events' => [['eventId' => $event->public_id, 'action' => 'cancel'], ['eventId' => $event->public_id, 'action' => 'askInstructor']]], 400, 'malformed', 'events.1.eventId'],
            'an instructor asked of an event nobody teaches' => [['events' => [['eventId' => $event->public_id, 'action' => 'askInstructor']]], 400, 'malformed', 'events.0.action'],
            'a draft' => [['events' => [['eventId' => $draft->public_id, 'action' => 'cancel']]], 422, 'unknownReference', 'events.0.eventId'],
            'one canceled already' => [['events' => [['eventId' => $event->public_id, 'action' => 'cancel'], ['eventId' => $gone->public_id, 'action' => 'cancel']]], 422, 'unknownReference', 'events.1.eventId'],
            'one with no meeting in the period' => [['events' => [['eventId' => $far->public_id, 'action' => 'cancel']]], 422, 'unknownReference', 'events.0.eventId'],
            'one that is not on record' => [['events' => [['eventId' => $this->unknownId()->value, 'action' => 'cancel']]], 422, 'unknownReference', 'events.0.eventId'],
        ];
        foreach ($refusals as $what => [$change, $status, $code, $field]) {
            $response = $this->answered($this->declareClosure([...$body, ...$change], $as), $status, $what)->assertJsonPath('error.code', $code);
            $this->assertArrayHasKey($field, (array) $response->json('error.fields'), $what);
        }

        $this->assertSame($before, $this->stored(Closure::class)->count());
        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at);
    }

    public function test_closures_are_listed_newest_first_each_with_where_it_stands(): void
    {
        $as = $this->boardAdmin();
        $ended = (string) $this->declareClosure($this->closureBody([], 0, 1), $as)->assertStatus(201)->json('id');
        $lifted = (string) $this->declareClosure($this->closureBody(), $as)->assertStatus(201)->json('id');
        $declared = (string) $this->declareClosure($this->closureBody(), $as)->assertStatus(201)->json('id');
        $this->lift($lifted, $as)->assertStatus(200);
        $this->travelTo(CarbonImmutable::now()->addDays(2));
        $as = $this->boardAdmin();

        $items = (array) $this->callOperation('GET', '/api/v1/closures?limit=200', headers: $as)->assertStatus(200)->json('items');

        $states = [];
        foreach ($items as $item) {
            $states[(string) $item['id']] = (string) $item['state'];
        }
        $ids = array_keys($states);
        $this->assertSame([$declared, $lifted, $ended], array_values(array_intersect($ids, [$declared, $lifted, $ended])));
        $this->assertSame(['declared', 'lifted', 'ended'], [$states[$declared], $states[$lifted], $states[$ended]]);
        $this->callOperation('GET', '/api/v1/closures/'.$ended, headers: $as)->assertStatus(200)->assertJsonPath('state', 'ended');
        $this->travelBack();
    }

    /**
     * Run some work as a queued job does.
     *
     * @param  callable(): void  $work  The work.
     */
    private function asJobs(callable $work): void
    {
        $this->actors->actingAs(FakeActorContext::job('queuedJob:test'), static function () use ($work): bool {
            $work();

            return true;
        });
    }
}
