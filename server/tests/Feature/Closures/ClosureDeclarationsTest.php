<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Closures\ClosureEventAction;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledEvent;
use App\Models\Announcements\Announcement;
use App\Models\Closures\Closure;
use App\Models\Events\Event;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;
use App\Services\Closures\ClosureRepository;
use App\Services\Events\EventRepository;
use App\Services\Hooks\HookOutbox;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Closures\ClosureEventChoice;
use App\Support\Closures\NewClosure;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * Declaring a closure (docs/design.md EVT-27, EVT-8, D107): each event marked to cancel is canceled with the
 * closure's reason as an admin's cancel does it, its registrations canceled and refunded; each event whose
 * instructor is asked and each event left out is kept as it is; the closure is kept with who declared it,
 * audited, and announced with its id and period. A paid class it cancels gives the money back once. A
 * repeat with its key declares once and cancels once; a call without a key, or with a key used for another
 * body, is refused. One event that cannot be canceled leaves nothing changed, in the book itself. A period
 * that has wholly passed is refused, and one that began before now is taken. Each refusal names its field
 * and changes nothing.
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
        [$admin, $as] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);

        $response = $this->declareClosure($this->closureBody([[$canceled, 'cancel'], [$asked, 'askInstructor']]), $as)->assertStatus(201);

        $closure = $this->closureOf($response);
        $this->assertSame([$admin->id, 'A storm is coming.', null], [$closure->declared_by_person_id, $closure->reason, $closure->lifted_at]);
        $stored = $this->stored(Event::class)->whereKey($canceled->id)->sole();
        $this->assertNotNull($stored->canceled_at);
        $this->assertSame('A storm is coming.', $stored->cancel_reason);
        $this->assertNull($this->stored(Event::class)->whereKey($asked->id)->sole()->canceled_at, 'An event whose instructor is asked is not canceled.');
        $this->assertNull($this->stored(Event::class)->whereKey($kept->id)->sole()->canceled_at, 'An event left out is kept as it is.');
        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::EventCanceled->value)->whereRaw("ids->>'eventId' = ?", [$canceled->public_id])->count());
        $this->assertSame(0, DB::table('hook_outbox')->where('name', HookName::EventCanceled->value)->whereRaw("ids->>'eventId' = ?", [$kept->public_id])->count());
        $hook = DB::table('hook_outbox')->where('name', HookName::ClosureDeclared->value)->whereRaw("ids->>'closureId' = ?", [$closure->public_id])->sole();
        $facts = json_decode((string) $hook->details, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([self::iso($closure->starts_at), self::iso($closure->ends_at)], [$facts['startsAt'] ?? null, $facts['endsAt'] ?? null]);
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'closure')->where('record_public_id', $closure->public_id)->where('action', 'created')->count());
        $response->assertJsonPath('state', 'declared')->assertJsonPath('announcementId', $this->stored(Announcement::class)->whereKey($closure->announcement_id)->sole()->public_id);
        $this->assertArrayNotHasKey('events', (array) $response->json());

        $book = $this->app->make(EventRepository::class);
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
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($gone, 'The room flooded.'));
        $far = $this->aClass(30);
        $as = $this->boardAdmin();
        $before = $this->stored(Closure::class)->count();
        $body = $this->closureBody([[$event, 'cancel']]);

        $refusals = [
            'an end before the start' => [['endsAt' => self::iso(CarbonImmutable::now()->subDay())], 400, 'invalidArgument', 'endsAt'],
            'a period that has wholly passed' => [['startsAt' => self::iso(CarbonImmutable::now()->subDays(3)), 'endsAt' => self::iso(CarbonImmutable::now()->subDay()), 'events' => []], 400, 'invalidArgument', 'endsAt'],
            'longer than 366 days' => [['endsAt' => self::iso(CarbonImmutable::now()->addDays(400))], 400, 'invalidArgument', 'endsAt'],
            'an event named twice' => [['events' => [['eventId' => $event->public_id, 'action' => 'cancel'], ['eventId' => $event->public_id, 'action' => 'askInstructor']]], 400, 'invalidArgument', 'events.1.eventId'],
            'an instructor asked of an event nobody teaches' => [['events' => [['eventId' => $event->public_id, 'action' => 'askInstructor']]], 400, 'invalidArgument', 'events.0.action'],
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
        $passed = $this->declareClosure([...$body, 'startsAt' => self::iso(CarbonImmutable::now()->subDays(3)), 'endsAt' => self::iso(CarbonImmutable::now()->subDay()), 'events' => []], $as);
        $this->assertSame('The end time must be in the future.', $passed->json('error.fields.endsAt'));
        $this->declareClosure($this->closureBody([], -1, 2), $as)->assertStatus(201);
    }

    public function test_a_declaration_refused_by_one_event_leaves_nothing_behind_in_the_book_itself(): void
    {
        $later = $this->aClass(3);
        [$asked, $teacher] = [$this->aClass(4), $this->people->withSignIn()];
        $this->teach($asked, [$teacher]);
        $over = $this->aClass(1);
        $this->travelTo($this->meetings($over)[0]->ends_at->addHour());
        [$admin] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);
        $now = CarbonImmutable::now()->utc();
        $announcement = new AnnouncementWriting('Closed for the storm', "The space is closed.\n", null, $now->addDays(20), AnnouncementWebsiteVisibility::SignedIn, [], []);
        $new = new NewClosure($now->subDays(2)->toDateTimeImmutable(), $now->addDays(20)->toDateTimeImmutable(), 'A storm is coming.', $announcement, [
            new ClosureEventChoice($later->public_id, ClosureEventAction::Cancel),
            new ClosureEventChoice($asked->public_id, ClosureEventAction::AskInstructor),
            new ClosureEventChoice($over->public_id, ClosureEventAction::Cancel),
        ]);
        $counts = static fn (): array => [
            'closures' => DB::table('closures')->count(),
            'announcements' => DB::table('announcements')->count(),
            'jobs' => DB::table('jobs')->count(),
            'hooks' => DB::table('hook_outbox')->count(),
            'audit entries' => DB::table('audit_entries')->count(),
        ];
        $before = $counts();

        // Called as the operation calls it, but outside the API's own transaction, which would hide a book that does not undo.
        $result = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(ClosureRepository::class)->declare($new, ActedBy::person($admin), static fn (): null => null));

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame('eventEnded', $result->code->value);
        $this->assertSame($before, $counts(), 'No closure, announcement, job, hook or audit entry is left.');
        $this->assertNull($this->stored(Event::class)->whereKey($later->id)->sole()->canceled_at, 'The event canceled before it is put back.');
        $this->travelBack();
    }

    public function test_a_paid_class_canceled_by_a_closure_gives_the_money_back_once(): void
    {
        $event = $this->membersClass(seats: 4, price: 2500, days: 3);
        $member = $this->member();
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $this->work();
        $this->assertSame('confirmed', $this->stored(Registration::class)->whereKey($registration->id)->sole()->state()->value);
        [$admin, $as] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);

        $this->declareClosure($this->closureBody([[$event, 'cancel']]), $as)->assertStatus(201);

        $hook = DB::table('hook_outbox')->where('name', HookName::EventCanceled->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->sole();
        $outbox = $this->app->make(HookOutbox::class);
        $found = DB::transaction(static fn (): ?array => $outbox->lockForFanOut((string) $hook->public_id));
        $this->assertIsArray($found);
        $this->assertSame($admin->public_id, $found['hook']->causedByPersonId, 'The cancel names who declared the closure.');
        $listener = $this->app->make(CancelRegistrationsOfCanceledEvent::class);
        $this->asJobs(static function () use ($listener, $found): void {
            $listener->handle($found['hook']);
            $listener->handle($found['hook']);
        });

        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at);
        $this->assertSame([2500], array_map(static fn (mixed $amount): int => (int) $amount, $this->stored(RefundOrder::class)->where('person_id', $member->id)->pluck('amount')->all()), 'One refund of the whole price, however often the hook comes.');
    }

    public function test_a_declaration_needs_its_key_and_a_key_is_not_used_for_another_body(): void
    {
        $first = $this->aClass(3);
        $second = $this->aClass(5);
        $as = $this->boardAdmin();
        $this->freshKeyForEachWrite = false;
        $before = $this->stored(Closure::class)->count();

        $this->answered($this->declareClosure($this->closureBody([[$first, 'cancel']]), $as), 400, 'no key')->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $keyed = [...$as, 'Idempotency-Key' => 'closure-'.$this->unknownId()->value];
        $this->declareClosure($this->closureBody([[$first, 'cancel']]), $keyed)->assertStatus(201);
        $this->answered($this->declareClosure($this->closureBody([[$second, 'cancel']]), $keyed), 409, 'another body')->assertJsonPath('error.code', 'idempotencyKeyReused');

        $this->assertSame($before + 1, $this->stored(Closure::class)->count());
        $this->assertNull($this->stored(Event::class)->whereKey($second->id)->sole()->canceled_at, 'The second body changed nothing.');
        $this->freshKeyForEachWrite = true;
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
