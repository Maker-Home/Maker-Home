<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Registrations\RefundNotMadeCause;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionRegistration;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledSession;
use App\Listeners\Registrations\TellRegistrationsOfMovedSession;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Hooks\HookOutbox;
use App\Services\Registrations\RefundsNotMadeTaskList;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\RegistrationReader;
use App\Support\Sessions\AreaDetails;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * A cancel or a move of several sessions of a run, as the people registered on them meet it (docs/design.md
 * EVT-15, EVT-8, PAY-10): each session of the range is canceled or moved by the rules of one session, so each
 * registration of a canceled session is canceled and refunded in full to the method that paid, or waits in the
 * treasurer's list with nothing owed, and each person is told once for each session; a moved session keeps each
 * seat, tells each person, and gives everything back to one who cancels before it starts as moved. A session
 * that holds a check-in is left as it is, a move named from one is refused as its own move is, and one
 * refusal anywhere changes no session and announces nothing.
 * What each choice would change is said before the press, each person counted once.
 */
final class SessionRangeRefundsTest extends RegistrationsTestCase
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
        $this->provider->refundsEnd[$this->chargeOf($paid[4])->public_id] = 'neverWorks';
        [, $as] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $this->callOperation('GET', '/api/v1/sessions/'.$run[1]->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('ranges', ['thisSession' => ['sessions' => 1, 'people' => 2], 'thisAndFollowing' => ['sessions' => 2, 'people' => 3], 'allSessions' => ['sessions' => 3, 'people' => 3]]);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$run[1]->public_id.'/cancel', ['reason' => 'The instructor is ill.', 'range' => 'allSessions'], $as)->assertStatus(200);
        $this->assertSame([1, 1, 1, 0], array_map(fn (Session $session): int => $this->outbox(HookName::SessionCanceled, $session), $run));
        $this->fanOut(HookName::SessionCanceled, array_slice($run, 0, 3), CancelRegistrationsOfCanceledSession::class);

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
        $item = $this->app->make(RefundsNotMadeTaskList::class)->find($this->paymentOf($paid[4])->publicId());
        $this->assertSame(RefundNotMadeCause::RefundFailed, $item?->refundNotMade?->cause, 'A refund refused waits in the treasurer\'s list.');
        $this->assertNull($this->app->make(RefundsNotMadeTaskList::class)->find($this->paymentOf($paid[0])->publicId()));
        $this->assertNull($this->stored(Registration::class)->whereKey($kept->id)->sole()->canceled_at, 'An event that holds a check-in is left as it is.');
        $this->assertNull($this->stored(Session::class)->whereKey($run[3]->id)->sole()->canceled_at);
    }

    public function test_a_key_that_cancels_this_and_following_events_is_named_on_each_cancel_and_refund(): void
    {
        [$run] = $this->classRun(3, CarbonImmutable::now()->addDays(2)->startOfHour()->toDateTimeImmutable());
        $before = $this->paid($run[0], $this->member());
        $registrations = [$this->paid($run[1], $this->member()), $this->paid($run[2], $this->member())];
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$run[1]->public_id.'/cancel', ['reason' => 'The room is flooded.', 'range' => 'thisAndFollowing'], KeysAlone::headers($made))->assertStatus(200);
        $this->fanOut(HookName::SessionCanceled, array_slice($run, 1), CancelRegistrationsOfCanceledSession::class, $made->key->public_id);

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
        $start = CarbonImmutable::now()->addHours(10)->startOfHour();
        [, $as] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, [
            'startsAt' => self::iso($start), 'endsAt' => self::iso($start->addHours(2)), 'areas' => [['areaId' => $area->id]],
            'reason' => 'The room is being painted',
            'range' => 'allSessions',
        ], $as)->assertStatus(200);
        $this->assertSame([1, 1, 1], array_map(fn (Session $session): int => $this->outbox(HookName::SessionChanged, $session), $run));
        $this->fanOut(HookName::SessionChanged, $run, TellRegistrationsOfMovedSession::class);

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
        [, $as] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $start = $run[0]->starts_at->toDateTimeImmutable()->modify('+1 hour');

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, [
            'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+2 hours')), 'areas' => [['areaId' => $area->id]],
            'reason' => 'The room is being painted',
            'range' => 'allSessions',
        ], $as)->assertStatus(200);

        $after = array_map(fn (Session $session): string => $this->stored(Session::class)->whereKey($session->id)->sole()->starts_at->toIso8601String(), $run);
        $this->assertSame([$run[0]->starts_at->addHour()->toIso8601String(), $run[1]->starts_at->toIso8601String(), $run[2]->starts_at->addHour()->toIso8601String()], $after, 'The event that holds a check-in keeps its time.');
        $this->assertSame([1, 0, 1], array_map(fn (Session $session): int => $this->outbox(HookName::SessionChanged, $session), $run));
    }

    public function test_a_move_of_all_events_named_from_an_event_holding_a_check_in_is_refused_as_one_event_is_and_moves_nothing_sent_twice(): void
    {
        [$run, $area] = $this->classRun(3, CarbonImmutable::now()->addDays(2)->startOfHour()->toDateTimeImmutable());
        $this->checkedIn($this->paid($run[0], $this->member()), $run[0]);
        [, $as] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $start = $run[0]->starts_at->toDateTimeImmutable()->modify('+1 day');
        $path = '/api/v1/sessions/'.$run[0]->public_id;
        $body = [
            'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+2 hours')), 'areas' => [['areaId' => $area->id]],
            'reason' => 'The room is being painted',
            'range' => 'allSessions',
        ];
        $headers = $this->withTagOfWritten('PATCH', $path, $body, $as);
        $outbox = DB::table('hook_outbox')->count();

        foreach ([1, 2] as $send) {
            $this->callOperation('PATCH', $path, $body, $headers)->assertStatus(409)->assertJsonPath('error.code', 'attendanceTaken');
        }

        $this->assertSame(array_map(static fn (Session $session): string => $session->starts_at->toIso8601String(), $run), array_map(fn (Session $session): string => $this->stored(Session::class)->whereKey($session->id)->sole()->starts_at->toIso8601String(), $run), 'Nothing is moved.');
        $this->assertSame($outbox, DB::table('hook_outbox')->count(), 'Nothing is announced.');
    }

    public function test_one_refusal_anywhere_in_a_range_changes_no_event_and_announces_nothing(): void
    {
        [$run, $area] = $this->classRun(4, CarbonImmutable::now()->addDays(2)->startOfHour()->toDateTimeImmutable(), publish: false);
        // The third is published alone, so a move of the run is refused there, after the two before it.
        $this->assertInstanceOf(Session::class, $this->sessions->publish($run[2]));
        $this->sessions->event('Range neighbor', [$this->category], SessionFixture::areaById($area->id), $run[3]->starts_at->toDateTimeImmutable()->modify('+1 day'), ['registration' => SessionRegistration::None]);
        [, $as] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $start = $run[0]->starts_at->toDateTimeImmutable()->modify('+1 day');
        $move = fn (array $more): array => [
            'startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+2 hours')), 'areas' => [['areaId' => $area->id]],
            'range' => 'allSessions',
            ...$more,
        ];
        $outbox = DB::table('hook_outbox')->count();

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, $move(['reason' => 'The room is being painted']), $as)->assertStatus(409)->assertJsonPath('error.code', 'areaClash');
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, $move(['startsAt' => self::iso($start), 'endsAt' => self::iso($start->modify('+2 hours')), 'areas' => [['areaId' => $this->unknownId()->value]], 'reason' => 'The room is being painted']), $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$run[0]->public_id, $move(['allowDoubleBooking' => true]), $as)->assertStatus(400)->assertJsonPath('error.fields.reason', 'A published event says why it moves.');

        $this->assertSame(array_map(static fn (Session $session): string => $session->starts_at->toIso8601String(), $run), array_map(fn (Session $session): string => $this->stored(Session::class)->whereKey($session->id)->sole()->starts_at->toIso8601String(), $run));
        $this->assertSame($outbox, DB::table('hook_outbox')->count(), 'Nothing is announced.');
    }

    /**
     * A run of a class for members at a price, in an area of its own, made by a weekly repeat through the API,
     * its first session first.
     *
     * @param  int  $count  How many sessions it holds.
     * @param  \DateTimeImmutable  $start  When its first session starts.
     * @param  bool  $publish  Whether it is published.
     * @return array{0: list<Session>, 1: AreaDetails}
     */
    private function classRun(int $count, \DateTimeImmutable $start, bool $publish = true): array
    {
        $area = $this->ground->area('Range shop');
        $program = $this->ground->membersProgram($this->money(self::PRICE), 4);
        $first = $this->sessions->event('Range class', [$this->category], SessionFixture::areaById($area->id), $start, ['programId' => $program->id, 'audience' => ProgramAudience::Members], publish: $publish);
        [, $as] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $this->callOperation('POST', '/api/v1/sessions/'.$first->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => $count]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);

        return [[$first, ...$this->stored(Session::class)->where('first_of_run_session_id', $first->id)->orderBy('id')->get()->all()], $area];
    }

    /**
     * A registration a member paid for with their saved method.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  The member.
     */
    private function paid(Session $session, Person $person): Registration
    {
        $registration = $this->registrations->registered($session, $person)->registrations[0];
        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->confirmed_at);

        return $registration;
    }

    /**
     * Record a registration's person checked in at its session, as taking attendance does.
     *
     * @param  Registration  $registration  The registration.
     * @param  Session  $session  Its session.
     */
    private function checkedIn(Registration $registration, Session $session): void
    {
        DB::transaction(static function () use ($registration): void {
            (new CheckIn(['registration_id' => $registration->id, 'arrived_at' => CarbonImmutable::now(), 'checked_in_at' => CarbonImmutable::now(), 'late' => false, 'left_early' => false, 'guests_present' => 0]))->save();
        });
    }

    /**
     * How many hooks of one name the outbox holds about a session.
     *
     * @param  HookName  $hook  The hook.
     * @param  Session  $session  The session.
     */
    private function outbox(HookName $hook, Session $session): int
    {
        return DB::table('hook_outbox')->where('name', $hook->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->count();
    }

    /**
     * Hand each session's hook to a listener, as a worker does, twice, as a hook may be delivered.
     *
     * @param  HookName  $hook  The hook.
     * @param  list<Session>  $sessions  The sessions it was announced for.
     * @param  class-string<HookListener>  $listener  The listener.
     * @param  ?string  $keyId  The public id of the integration key the hook names as its cause; null to check it names the person signed in.
     */
    private function fanOut(HookName $hook, array $sessions, string $listener, ?string $keyId = null): void
    {
        $outbox = $this->app->make(HookOutbox::class);
        $handler = $this->app->make($listener);
        foreach ($sessions as $session) {
            $row = DB::table('hook_outbox')->where('name', $hook->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->sole();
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
