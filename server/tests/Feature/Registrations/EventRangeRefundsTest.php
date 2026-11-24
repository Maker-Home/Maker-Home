<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Registrations\RefundNotMadeCause;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledEvent;
use App\Listeners\Registrations\TellRegistrationsOfMovedEvent;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Hooks\HookOutbox;
use App\Services\Registrations\RefundsNotMadeQueue;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\RegistrationReader;
use App\Support\EventGround\AreaFacts;
use App\Support\Events\EventPlaceInput;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * A cancel or a move of several events of a run, as the people registered on them meet it (docs/design.md
 * EVT-15, EVT-8, PAY-10): each event of the range is canceled or moved by the rules of one event, so each
 * registration of a canceled event is canceled and refunded in full to the method that paid, or waits in the
 * treasurer's queue with nothing owed, and each person is told once for each event; a moved event keeps each
 * seat, tells each person, and gives everything back to one who cancels before it starts as moved. An event
 * that holds a check-in is left as it is, a move named from one is refused as its own move is, and one
 * refusal anywhere changes no event and announces nothing.
 * What each choice would change is said before the press, each person counted once.
 */
final class EventRangeRefundsTest extends RegistrationsTestCase
{
    private const int PRICE = 2500;

    public function test_all_events_cancels_and_refunds_every_registration_of_each_event_and_leaves_one_holding_a_check_in(): void
    {
        [$run] = $this->classRun(4, CarbonImmutable::now()->addDays(2)->startOfHour()->toDateTimeImmutable());
        [$first, $second, $declined] = [$this->member(), $this->member(), $this->member()];
        $paid = [
            $this->paid($run[0], $first), $this->paid($run[1], $first), $this->paid($run[2], $first),
            $this->paid($run[1], $second),
            $this->paid($run[2], $declined),
        ];
        $kept = $this->paid($run[3], $second);
        $this->checkedIn($kept, $run[3]);
        $this->company->refundsEnd[$this->chargeOf($paid[4])->public_id] = 'neverWorks';
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->callOperation('GET', '/api/v1/events/'.$run[1]->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('ranges', ['thisEvent' => ['events' => 1, 'people' => 2], 'thisAndFollowing' => ['events' => 2, 'people' => 3], 'allEvents' => ['events' => 3, 'people' => 3]]);

        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[1]->public_id.'/cancel', ['reason' => 'The instructor is ill.', 'range' => 'allEvents'], $as)->assertStatus(200);
        $this->assertSame([1, 1, 1, 0], array_map(fn (Event $event): int => $this->outbox(HookName::EventCanceled, $event), $run));
        $this->fanOut(HookName::EventCanceled, array_slice($run, 0, 3), CancelRegistrationsOfCanceledEvent::class);

        foreach ($paid as $registration) {
            $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at);
            $this->assertSame([RegistrationNotices::CANCELED], array_values(array_filter($this->noticesFor($registration->public_id), static fn (string $key): bool => $key === RegistrationNotices::CANCELED)), 'Each person is told once for each event.');
        }
        $this->travel(5)->minutes();
        $this->work();
        foreach ($paid as $registration) {
            $orders = $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($registration)->id)->get()->all();
            $this->assertCount(1, $orders, 'One refund for each registration.');
            $this->assertSame(self::PRICE, $orders[0]->amount);
        }
        $item = $this->app->make(RefundsNotMadeQueue::class)->find($this->paymentOf($paid[4])->publicId());
        $this->assertSame(RefundNotMadeCause::RefundFailed, $item?->refundNotMade?->cause, 'A refund refused waits in the treasurer\'s queue.');
        $this->assertNull($this->app->make(RefundsNotMadeQueue::class)->find($this->paymentOf($paid[0])->publicId()));
        $this->assertNull($this->stored(Registration::class)->whereKey($kept->id)->sole()->canceled_at, 'An event that holds a check-in is left as it is.');
        $this->assertNull($this->stored(Event::class)->whereKey($run[3]->id)->sole()->canceled_at);
    }

    public function test_a_key_that_cancels_this_and_following_events_is_named_on_each_cancel_and_refund(): void
    {
        [$run] = $this->classRun(3, CarbonImmutable::now()->addDays(2)->startOfHour()->toDateTimeImmutable());
        $before = $this->paid($run[0], $this->member());
        $registrations = [$this->paid($run[1], $this->member()), $this->paid($run[2], $this->member())];
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);

        $this->callOperationFromRead('POST', '/api/v1/events/'.$run[1]->public_id.'/cancel', ['reason' => 'The room is flooded.', 'range' => 'thisAndFollowing'], KeysAlone::headers($made))->assertStatus(200);
        $this->fanOut(HookName::EventCanceled, array_slice($run, 1), CancelRegistrationsOfCanceledEvent::class, $made->key->public_id);

        foreach ($registrations as $registration) {
            $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
            $this->assertSame([null, $made->key->id], [$stored->canceled_by_person_id, $stored->canceled_by_integration_key_id]);
            $order = $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($registration)->id)->sole();
            $this->assertSame([self::PRICE, null, $made->key->id], [$order->amount, $order->ordered_by_person_id, $order->ordered_by_integration_key_id]);
        }
        $this->assertNull($this->stored(Registration::class)->whereKey($before->id)->sole()->canceled_at);
    }

    public function test_a_move_of_all_events_tells_each_person_keeps_each_seat_and_gives_everything_back_after_it(): void
    {
        [$run, $area] = $this->classRun(3, CarbonImmutable::now()->addHours(30)->startOfHour()->toDateTimeImmutable());
        $member = $this->member();
        $other = $this->member();
        $soon = $this->paid($run[0], $member);
        $later = $this->paid($run[1], $other);
        // The clock stands still in a test: the move comes a minute after the seats were taken, as it would.
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $run[0]->id)->sole();
        $start = CarbonImmutable::now()->addHours(10)->startOfHour();
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[0]->public_id.'/meetings', [
            'meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($start->addHours(2))]],
            'place' => ['type' => 'area', 'areaId' => $area->id],
            'reason' => 'The room is being painted',
            'range' => 'allEvents',
        ], $as)->assertStatus(200);
        $this->assertSame([1, 1, 1], array_map(fn (Event $event): int => $this->outbox(HookName::EventChanged, $event), $run));
        $this->fanOut(HookName::EventChanged, $run, TellRegistrationsOfMovedEvent::class);

        foreach ([$soon, $later] as $registration) {
            $this->assertContains(RegistrationNotices::CHANGED, $this->noticesFor($registration->public_id));
            $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at, 'A moved event keeps the seat.');
        }
        $this->assertSame(self::PRICE, $this->registrations->canceled($soon, $member)->refund?->amount, 'Ten hours before an event moved, inside the deadline, everything goes back.');
        $this->assertSame(self::PRICE, $this->registrations->canceled($later, $other)->refund?->amount);
    }

    public function test_a_move_of_all_events_leaves_an_event_holding_a_check_in_and_moves_the_rest(): void
    {
        [$run, $area] = $this->classRun(3, CarbonImmutable::now()->addDays(2)->startOfHour()->toDateTimeImmutable());
        $this->checkedIn($this->paid($run[1], $this->member()), $run[1]);
        $meetings = array_map(fn (Event $event): EventMeeting => $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole(), $run);
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $start = $meetings[0]->starts_at->toDateTimeImmutable()->modify('+1 hour');

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[0]->public_id.'/meetings', [
            'meetings' => [['id' => $meetings[0]->public_id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+2 hours'))]],
            'place' => ['type' => 'area', 'areaId' => $area->id],
            'reason' => 'The room is being painted',
            'range' => 'allEvents',
        ], $as)->assertStatus(200);

        $after = array_map(fn (Event $event): string => $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole()->starts_at->toIso8601String(), $run);
        $this->assertSame([$meetings[0]->starts_at->addHour()->toIso8601String(), $meetings[1]->starts_at->toIso8601String(), $meetings[2]->starts_at->addHour()->toIso8601String()], $after, 'The event that holds a check-in keeps its time.');
        $this->assertSame([1, 0, 1], array_map(fn (Event $event): int => $this->outbox(HookName::EventChanged, $event), $run));
    }

    public function test_a_move_of_all_events_named_from_an_event_holding_a_check_in_is_refused_as_one_event_is_and_moves_nothing_sent_twice(): void
    {
        [$run, $area] = $this->classRun(3, CarbonImmutable::now()->addDays(2)->startOfHour()->toDateTimeImmutable());
        $this->checkedIn($this->paid($run[0], $this->member()), $run[0]);
        $meetings = array_map(fn (Event $event): EventMeeting => $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole(), $run);
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $start = $meetings[0]->starts_at->toDateTimeImmutable()->modify('+1 day');
        $path = '/api/v1/events/'.$run[0]->public_id.'/meetings';
        $body = [
            'meetings' => [['id' => $meetings[0]->public_id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+2 hours'))]],
            'place' => ['type' => 'area', 'areaId' => $area->id],
            'reason' => 'The room is being painted',
            'range' => 'allEvents',
        ];
        $headers = $this->withTagOfWritten('PUT', $path, $body, $as);
        $outbox = DB::table('hook_outbox')->count();

        foreach ([1, 2] as $send) {
            $this->callOperation('PUT', $path, $body, $headers)->assertStatus(409)->assertJsonPath('error.code', 'meetingHasAttendance');
        }

        $this->assertSame(array_map(static fn (EventMeeting $meeting): string => $meeting->starts_at->toIso8601String(), $meetings), array_map(fn (Event $event): string => $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole()->starts_at->toIso8601String(), $run), 'Nothing is moved.');
        $this->assertSame($outbox, DB::table('hook_outbox')->count(), 'Nothing is announced.');
    }

    public function test_one_refusal_anywhere_in_a_range_changes_no_event_and_announces_nothing(): void
    {
        [$run, $area] = $this->classRun(4, CarbonImmutable::now()->addDays(2)->startOfHour()->toDateTimeImmutable(), publish: false);
        // The third is published alone, so a move of the run is refused there, after the two before it.
        $this->assertInstanceOf(Event::class, $this->events->publish($run[2]));
        $meetings = array_map(fn (Event $event): EventMeeting => $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole(), $run);
        $this->events->event('Range neighbor', [$this->category], new EventPlaceInput(EventPlaceType::Area, areaId: $area->id), $meetings[3]->starts_at->toDateTimeImmutable()->modify('+1 day'), ['registration' => EventRegistration::None]);
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $start = $meetings[0]->starts_at->toDateTimeImmutable()->modify('+1 day');
        $move = fn (array $more): array => [
            'meetings' => [['id' => $meetings[0]->public_id, 'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+2 hours'))]],
            'place' => ['type' => 'area', 'areaId' => $area->id],
            'range' => 'allEvents',
            ...$more,
        ];
        $outbox = DB::table('hook_outbox')->count();

        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[0]->public_id.'/meetings', $move(['reason' => 'The room is being painted']), $as)->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[0]->public_id.'/meetings', $move(['place' => ['type' => 'area', 'areaId' => $this->unknownId()->value], 'reason' => 'The room is being painted']), $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$run[0]->public_id.'/meetings', $move(['allowDoubleBooking' => true]), $as)->assertStatus(400)->assertJsonPath('error.fields.reason', 'A published event says why it moves.');

        $this->assertSame(array_map(static fn (EventMeeting $meeting): string => $meeting->starts_at->toIso8601String(), $meetings), array_map(fn (Event $event): string => $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole()->starts_at->toIso8601String(), $run));
        $this->assertSame($outbox, DB::table('hook_outbox')->count(), 'Nothing is announced.');
    }

    /**
     * A run of a class for members at a price, in an area of its own, made by a weekly repeat through the API,
     * its first event first.
     *
     * @param  int  $count  How many events it holds.
     * @param  \DateTimeImmutable  $start  When its first event starts.
     * @param  bool  $publish  Whether it is published.
     * @return array{0: list<Event>, 1: AreaFacts}
     */
    private function classRun(int $count, \DateTimeImmutable $start, bool $publish = true): array
    {
        $area = $this->ground->area('Range shop');
        $course = $this->ground->membersCourse($this->money(self::PRICE), 4);
        $first = $this->events->event('Range class', [$this->category], new EventPlaceInput(EventPlaceType::Area, areaId: $area->id), $start, ['courseId' => $course->id, 'audience' => EventAudience::Members], publish: $publish);
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->callOperation('POST', '/api/v1/events/'.$first->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => $count]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);

        return [[$first, ...$this->stored(Event::class)->where('first_of_run_event_id', $first->id)->orderBy('id')->get()->all()], $area];
    }

    /**
     * A registration a member paid for with their saved method.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The member.
     */
    private function paid(Event $event, Person $person): Registration
    {
        $registration = $this->registrations->registered($event, $person)->registrations[0];
        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->confirmed_at);

        return $registration;
    }

    /**
     * Record a registration's person checked in at its event's meeting, as taking attendance does.
     *
     * @param  Registration  $registration  The registration.
     * @param  Event  $event  Its event.
     */
    private function checkedIn(Registration $registration, Event $event): void
    {
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
        DB::transaction(static function () use ($registration, $meeting): void {
            (new EventCheckIn(['event_registration_id' => $registration->id, 'event_meeting_id' => $meeting->id, 'arrived_at' => CarbonImmutable::now(), 'checked_in_at' => CarbonImmutable::now(), 'late' => false, 'left_early' => false, 'guests_present' => 0]))->save();
        });
    }

    /**
     * How many hooks of one name the outbox holds about an event.
     *
     * @param  HookName  $hook  The hook.
     * @param  Event  $event  The event.
     */
    private function outbox(HookName $hook, Event $event): int
    {
        return DB::table('hook_outbox')->where('name', $hook->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->count();
    }

    /**
     * Hand each event's hook to a listener, as a worker does, twice, as a hook may be delivered.
     *
     * @param  HookName  $hook  The hook.
     * @param  list<Event>  $events  The events it was announced for.
     * @param  class-string<HookListener>  $listener  The listener.
     * @param  ?string  $keyId  The public id of the integration key the hook names as its cause; null to check it names the person signed in.
     */
    private function fanOut(HookName $hook, array $events, string $listener, ?string $keyId = null): void
    {
        $outbox = $this->app->make(HookOutbox::class);
        $handler = $this->app->make($listener);
        foreach ($events as $event) {
            $row = DB::table('hook_outbox')->where('name', $hook->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->sole();
            $found = DB::transaction(static fn (): ?array => $outbox->lockForFanOut((string) $row->public_id));
            $this->assertIsArray($found);
            if ($keyId !== null) {
                $this->assertSame([null, $keyId], [$found['hook']->causedByPersonId, $found['hook']->causedByIntegrationKeyId]);
            }
            $this->actors->actingAs(FakeActorContext::job('queuedJob:hookListener'), static function () use ($handler, $found): bool {
                $handler->handle($found['hook']);
                $handler->handle($found['hook']);

                return true;
            });
        }
    }

    /**
     * The charge that paid a registration, its person's first.
     *
     * @param  Registration  $registration  The registration, paid by its person's only charge.
     */
    private function chargeOf(Registration $registration): Charge
    {
        return $this->stored(Charge::class)->where('person_id', $registration->person_id)->orderBy('id')->firstOrFail();
    }

    /**
     * The payment that paid a registration's first line.
     *
     * @param  Registration  $registration  The registration, paid.
     */
    private function paymentOf(Registration $registration): Payment
    {
        $line = $this->app->make(RegistrationReader::class)->linesOf($registration)[0];
        $this->assertInstanceOf(InvoiceLine::class, $line);

        return $this->stored(Payment::class)->whereIn('id', DB::table('payment_allocations')->select('payment_id')->where('invoice_line_id', $line->id))->sole();
    }

    /**
     * A moment as the API takes it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private static function iso(\DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
