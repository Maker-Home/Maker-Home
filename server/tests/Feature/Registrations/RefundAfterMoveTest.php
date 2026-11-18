<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventPlaceType;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledEvent;
use App\Listeners\Registrations\TellRegistrationsOfMovedEvent;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\EventGround\EventTermsReader;
use App\Services\Events\EventBook;
use App\Services\Registrations\RegistrationNotices;
use App\Support\EventGround\EventTermsSettings;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingInput;
use App\Support\Hooks\HookAnnouncement;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The full refund after a move is for the people who were in the event when it moved (docs/design.md
 * EVT-8, EVT-7, P6): a registration whose seat was taken before the event's last move gives back
 * everything to a cancel until the event, as moved, starts; one made after it has the event's own terms,
 * the deadline and the share after it. Each further move, a move back included, gives the same to everyone
 * in the event at that move. The event's public terms are its own and a move changes nothing of them. What
 * a person is told, the registration's own `fullRefundUntil` and the calendar's `yours`, is what the cancel
 * then gives back, for a person's own cancel, an admin's, and a chain canceled together, each by its own
 * terms. The notice of a move offers the full refund only to a person for whom it holds. A seat taken at
 * or after the very moment of a move has the event's own terms. A canceled event gives back everything to
 * everyone, once, whether its person, an admin or the worker cancels first. A cancel is judged by the terms
 * that held when it was made: a late cancel stays late, and a no-show, though the event moves afterwards.
 */
final class RefundAfterMoveTest extends OnItsWayTestCase
{
    /** The share given back after the deadline, in whole percent. */
    private const int SHARE = 40;

    /** The member's price of the class, in minor units. */
    private const int PRICE = 2500;

    public function test_a_seat_taken_before_the_move_is_refunded_in_full_until_the_start_and_one_taken_after_has_the_events_terms(): void
    {
        $class = $this->movableClass(10);
        [$before, $alsoBefore] = [$this->registeredMember($class), $this->registeredMember($class)];
        $start = CarbonImmutable::instance($this->at(12));
        $this->move($class, $start);
        [$after, $alsoAfter] = [$this->registeredMember($class), $this->registeredMember($class)];

        $this->assertSame(self::moment($start->subHours(24)), $this->read($class, $after)->json('terms.fullRefundUntil'), 'The event\'s terms are its own.');
        $this->assertCancel($class, $before, self::moment($start), self::PRICE, 'Before the deadline, registered before the move.');
        $this->assertCancel($class, $after, self::moment($start->subHours(24)), self::PRICE, 'Before the deadline, registered after the move.');
        $this->travelTo($start->subHours(12));
        $this->assertCancel($class, $alsoBefore, self::moment($start), self::PRICE, 'After the deadline, registered before the move.');
        $this->assertCancel($class, $alsoAfter, self::moment($start->subHours(24)), intdiv(self::PRICE * self::SHARE, 100), 'After the deadline, registered after the move.');
    }

    public function test_after_two_moves_everyone_in_the_event_at_the_last_one_is_refunded_in_full(): void
    {
        $class = $this->movableClass(10);
        $first = $this->registeredMember($class);
        $this->move($class, CarbonImmutable::instance($this->at(11)));
        $between = $this->registeredMember($class);
        $start = CarbonImmutable::instance($this->at(12));
        $this->move($class, $start);
        $last = $this->registeredMember($class);
        $this->travelTo($start->subHours(12));

        $this->assertCancel($class, $first, self::moment($start), self::PRICE, 'In the event at both moves.');
        $this->assertCancel($class, $between, self::moment($start), self::PRICE, 'In the event at the second move.');
        $this->assertCancel($class, $last, self::moment($start->subHours(24)), intdiv(self::PRICE * self::SHARE, 100), 'Registered after the last move.');
    }

    public function test_a_move_back_refunds_in_full_everyone_in_the_event_at_it_and_nobody_who_registers_afterwards(): void
    {
        $class = $this->movableClass(10);
        $start = CarbonImmutable::instance($this->at(10));
        $first = $this->registeredMember($class);
        $this->move($class, CarbonImmutable::instance($this->at(12)));
        $between = $this->registeredMember($class);
        $this->move($class, $start);
        $last = $this->registeredMember($class);

        $this->assertSame(self::moment($start->subHours(24)), $this->read($class, $last)->json('terms.fullRefundUntil'), 'The terms are as they were set.');
        $this->travelTo($start->subHours(12));
        $this->assertCancel($class, $first, self::moment($start), self::PRICE, 'In the event at the move back.');
        $this->assertCancel($class, $between, self::moment($start), self::PRICE, 'Registered between the moves, and in the event at the move back.');
        $this->assertCancel($class, $last, self::moment($start->subHours(24)), intdiv(self::PRICE * self::SHARE, 100), 'Registered after the move back.');
    }

    public function test_an_event_nobody_is_in_moved_keeps_its_terms_for_whoever_registers_afterwards(): void
    {
        $class = $this->movableClass(10);
        $start = CarbonImmutable::instance($this->at(11));
        $this->move($class, $start);
        $member = $this->registeredMember($class);

        $this->assertSame(self::moment($start->subHours(24)), $this->read($class, $member)->json('terms.fullRefundUntil'));
        $this->travelTo($start->subHours(12));
        $this->assertCancel($class, $member, self::moment($start->subHours(24)), intdiv(self::PRICE * self::SHARE, 100), 'Nobody was in it when it moved.');
    }

    public function test_an_admins_cancel_gives_back_by_the_registrations_own_terms(): void
    {
        $class = $this->movableClass(10);
        $before = $this->registeredMember($class);
        $start = CarbonImmutable::instance($this->at(11));
        $this->move($class, $start);
        $after = $this->registeredMember($class);
        $this->travelTo($start->subHours(12));
        [, $admin] = $this->signedIn([Permission::EventsRegistrationManage, Permission::MembersPersonView]);

        $this->cancel($this->registrationOf($class, $before), $admin)->assertStatus(200)->assertJsonPath('registration.state', 'canceled');
        $this->cancel($this->registrationOf($class, $after), $admin)->assertStatus(200)->assertJsonPath('registration.state', 'canceled');

        $this->assertSame(self::PRICE, (int) $this->stored(RefundOrder::class)->where('person_id', $before->id)->value('amount'), 'Registered before the move.');
        $this->assertSame(intdiv(self::PRICE * self::SHARE, 100), (int) $this->stored(RefundOrder::class)->where('person_id', $after->id)->value('amount'), 'Registered after the move.');
    }

    public function test_a_chain_canceled_together_gives_back_each_registration_by_its_own_terms(): void
    {
        // Both classes take a deadline a month before they start, so a cancel now is past it.
        $this->terms(24 * 30);
        $earlierCourse = $this->course(self::PRICE);
        $safety = $this->grants($earlierCourse);
        $earlier = $this->classOf($earlierCourse, 3);
        $later = $this->classOf($this->course(2000, $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        foreach ([$earlier, $later] as $class) {
            $this->register($member, $class, $as)->assertStatus(201);
            $this->work();
        }
        $this->move($earlier, CarbonImmutable::instance($this->at(3, 17)));

        $this->assertSame(self::moment(CarbonImmutable::instance($this->at(3, 17))), $this->registrationAnswer($this->registrationOf($earlier, $member), $member)->json('fullRefundUntil'));
        $this->cancel($this->registrationOf($earlier, $member), $as, ['cancelLater' => true])->assertStatus(200)
            ->assertJsonPath('canceled.0.givenBack.amount', self::PRICE)
            ->assertJsonPath('canceled.1.givenBack.amount', intdiv(2000 * self::SHARE, 100));
    }

    public function test_a_canceled_event_gives_back_everything_to_everyone(): void
    {
        $class = $this->movableClass(10);
        $start = CarbonImmutable::instance($this->at(11));
        $this->move($class, $start);
        $after = $this->registeredMember($class);
        $this->travelTo($start->subHours(12));
        $canceled = $this->app->make(EventBook::class)->cancel($this->stored(Event::class)->whereKey($class->id)->sole(), 'The instructor is ill.');
        $this->assertInstanceOf(Event::class, $canceled);

        $this->app->make(CancelRegistrationsOfCanceledEvent::class)->handle(new HookAnnouncement($this->unknownId(), HookName::EventCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $class->public_id], [], [], null, null, null));

        $this->assertNotNull($this->registrationOf($class, $after)->canceled_at);
        $this->assertSame(self::PRICE, (int) $this->stored(RefundOrder::class)->where('person_id', $after->id)->value('amount'), 'Registered after the move and past the deadline, everything goes back.');
    }

    public function test_the_notice_of_a_move_offers_the_full_refund_only_to_a_person_who_was_in_the_event_when_it_moved(): void
    {
        $class = $this->movableClass(10);
        $before = $this->registeredMember($class);
        $this->move($class, CarbonImmutable::instance($this->at(11)));
        $after = $this->registeredMember($class);
        $hook = new HookAnnouncement($this->unknownId(), HookName::EventChanged, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $class->public_id], ['meetings', 'place'], [], null, null, null);

        $this->app->make(TellRegistrationsOfMovedEvent::class)->handle($hook);

        foreach ([[$before, RegistrationNotices::FULL_REFUND_WORDS, 'In the event when it moved.'], [$after, '', 'Registered after the move: the new time and nothing of a refund.']] as [$member, $words, $why]) {
            $registration = $this->registrationOf($class, $member);
            $this->assertContains(RegistrationNotices::CHANGED, $this->noticesFor($registration->public_id), 'Everyone registered is told of the move.');
            $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::CHANGED, $registration->public_id, $hook->hookId->value));
            $sent = end($this->notifier->sent);
            $this->assertIsArray($sent);
            $this->assertSame($words, $sent['target']->parameters['fullRefund'], $why);
        }
    }

    public function test_a_registration_of_a_canceled_event_canceled_by_its_person_or_an_admin_before_the_worker_gives_back_everything_once(): void
    {
        $class = $this->movableClass(10);
        [$own, $byAdmin, $left] = [$this->registeredMember($class), $this->registeredMember($class), $this->registeredMember($class)];
        $start = CarbonImmutable::instance($this->at(10));
        $this->travelTo($start->subHours(12));
        $this->cancelEvent($class);
        [, $admin] = $this->signedIn([Permission::EventsRegistrationManage, Permission::MembersPersonView]);
        [, $as] = $this->signedIn(person: $own);

        $this->read($class, $own)->assertJsonPath('yours.mayCancel', true)->assertJsonPath('yours.fullRefundUntil', self::moment($start));
        $this->cancel($this->registrationOf($class, $own), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::PRICE);
        $this->cancel($this->registrationOf($class, $byAdmin), $admin)->assertStatus(200)->assertJsonPath('registration.state', 'canceled');
        $this->workerCancels($class);

        foreach ([$own, $byAdmin, $left] as $member) {
            $this->assertSame([self::PRICE], array_map(intval(...), $this->stored(RefundOrder::class)->where('person_id', $member->id)->pluck('amount')->all()), 'Everything, once.');
        }
    }

    public function test_a_registration_the_worker_canceled_first_is_answered_as_it_stands_and_given_nothing_twice(): void
    {
        $class = $this->movableClass(10);
        $member = $this->registeredMember($class);
        $this->travelTo(CarbonImmutable::instance($this->at(10))->subHours(12));
        $this->cancelEvent($class);
        $this->workerCancels($class);
        [, $as] = $this->signedIn(person: $member);

        $this->cancel($this->registrationOf($class, $member), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::PRICE);

        $this->assertSame(1, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count());
    }

    public function test_a_cancel_is_judged_by_the_terms_when_it_was_made_and_one_in_the_event_at_the_move_is_in_time_until_the_start(): void
    {
        $class = $this->movableClass(10);
        [$lateBefore, $inTheMove, $registeredAfter] = [$this->registeredMember($class), $this->registeredMember($class), null];
        $start = CarbonImmutable::instance($this->at(10));
        $this->travelTo($start->subHours(12));
        [, $as] = $this->signedIn(person: $lateBefore);
        $this->cancel($this->registrationOf($class, $lateBefore), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', intdiv(self::PRICE * self::SHARE, 100));
        $moved = $start->addHour();
        $this->move($class, $moved);
        $registeredAfter = $this->registeredMember($class);
        $this->travelTo($moved->subHours(12));
        $this->assertCancel($class, $inTheMove, self::moment($moved), self::PRICE, 'In the event at the move, past the deadline.');
        $this->assertCancel($class, $registeredAfter, self::moment($moved->subHours(24)), intdiv(self::PRICE * self::SHARE, 100), 'Registered after the move, past the deadline.');

        $this->submit($this->stored(Event::class)->whereKey($class->id)->sole());

        $this->assertSame('noShow', $this->registrationAnswer($this->registrationOf($class, $lateBefore), $lateBefore)->json('attendance'), 'Canceled late before the move: the move changes nothing of it.');
        $this->assertNull($this->registrationAnswer($this->registrationOf($class, $inTheMove), $inTheMove)->json('attendance'), 'In the event at the move: in time until the start.');
        $this->assertSame('noShow', $this->registrationAnswer($this->registrationOf($class, $registeredAfter), $registeredAfter)->json('attendance'), 'Registered after the move: the event\'s deadline.');
    }

    public function test_a_seat_taken_before_the_moment_of_the_move_has_the_full_refund_and_one_taken_at_or_after_it_the_events_terms(): void
    {
        $class = $this->movableClass(10);
        $this->move($class, CarbonImmutable::instance($this->at(11)));
        $event = $this->stored(Event::class)->whereKey($class->id)->sole();
        $movedAt = $event->moved_at?->toDateTimeImmutable();
        $this->assertNotNull($movedAt);
        $meetings = $this->app->make(EventBook::class)->meetingsOf([$event])[$event->id];
        $start = $meetings[0]->starts_at->toDateTimeImmutable();
        $reader = $this->app->make(EventTermsReader::class);

        $this->assertEquals($start, $reader->termsOf($event, $meetings, $movedAt->modify('-1 microsecond'))->fullRefundUntil, 'A microsecond before the move.');
        $this->assertEquals($start->modify('-24 hours'), $reader->termsOf($event, $meetings, $movedAt)->fullRefundUntil, 'At the moment of the move.');
        $this->assertEquals($start->modify('-24 hours'), $reader->termsOf($event, $meetings, $movedAt->modify('+1 microsecond'))->fullRefundUntil, 'After the move.');
        $this->assertEquals($start->modify('-24 hours'), $reader->termsOf($event, $meetings)->fullRefundUntil, 'The event\'s own terms.');
    }

    /**
     * Cancel a class as an admin does, the worker not yet run.
     *
     * @param  Event  $class  The class.
     */
    private function cancelEvent(Event $class): void
    {
        $canceled = $this->app->make(EventBook::class)->cancel($this->stored(Event::class)->whereKey($class->id)->sole(), 'The instructor is ill.');
        $this->assertInstanceOf(Event::class, $canceled);
    }

    /**
     * Run the worker that cancels every registration of a canceled class.
     *
     * @param  Event  $class  The class.
     */
    private function workerCancels(Event $class): void
    {
        $this->app->make(CancelRegistrationsOfCanceledEvent::class)->handle(new HookAnnouncement($this->unknownId(), HookName::EventCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $class->public_id], [], [], null, null, null));
    }

    /**
     * Set the terms a class made from now on states: the hours of its full refund and the share after.
     *
     * @param  int  $hours  The hours before the start that the full refund ends.
     */
    private function terms(int $hours): void
    {
        $this->settings->set(EventTermsSettings::CANCEL_HOURS_BEFORE, $hours);
        $this->settings->set(EventTermsSettings::REFUND_AFTER_DEADLINE, self::SHARE);
    }

    /**
     * A published class at the member's price, a day's notice for a full refund, and the share after it.
     *
     * @param  int  $days  How many days from now it starts.
     */
    private function movableClass(int $days): Event
    {
        $this->terms(24);

        return $this->classOf($this->course(self::PRICE), $days);
    }

    /**
     * A member registered for a class through the API, with their payment worked, a minute after the last
     * thing the test did, so the moment their seat was taken is apart from a move's.
     *
     * @param  Event  $class  The class.
     */
    private function registeredMember(Event $class): Person
    {
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->register($member, $class, $as)->assertStatus(201);
        $this->work();
        $this->travelTo(CarbonImmutable::now()->addMinute());

        return $member;
    }

    /**
     * Move a class's one meeting to another start, as an admin does, a minute after the last thing the test did.
     *
     * @param  Event  $class  The class.
     * @param  CarbonImmutable  $start  Its new start.
     */
    private function move(Event $class, CarbonImmutable $start): void
    {
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $stored = $this->stored(Event::class)->whereKey($class->id)->sole();
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $class->id)->sole();
        $moved = $this->app->make(EventBook::class)->schedule($stored, new EventSchedule(
            [new MeetingInput($meeting->public_id, $start->toDateTimeImmutable(), $start->addHours(2)->toDateTimeImmutable())],
            new EventPlaceInput(EventPlaceType::Area, areaId: $this->ground->area()->id),
            'The room is being painted',
        ));
        $this->assertInstanceOf(Event::class, $moved);
        $this->assertNotNull($moved->moved_at);
    }

    /**
     * The calendar's read of the class to a member.
     *
     * @param  Event  $class  The class.
     * @param  Person  $member  The member.
     * @return TestResponse<Response>
     */
    private function read(Event $class, Person $member): TestResponse
    {
        [, $as] = $this->signedIn(person: $member);

        return $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $as)->assertStatus(200);
    }

    /**
     * A registration's own read, to its person.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $member  Its person.
     * @return TestResponse<Response>
     */
    private function registrationAnswer(Registration $registration, Person $member): TestResponse
    {
        [, $as] = $this->signedIn(person: $member);

        return $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(200);
    }

    /**
     * What a member is told of their registration, by the calendar and by its own read, then their own
     * cancel of it, which gives back what they were told.
     *
     * @param  Event  $class  The class.
     * @param  Person  $member  The member.
     * @param  string  $until  The moment they are told a cancel gives back everything until.
     * @param  int  $amount  What the cancel gives back now, in minor units.
     * @param  string  $why  The case.
     */
    private function assertCancel(Event $class, Person $member, string $until, int $amount, string $why): void
    {
        $registration = $this->registrationOf($class, $member);
        $this->read($class, $member)->assertJsonPath('yours.fullRefundUntil', $until)->assertJsonPath('yours.mayCancel', true);
        $this->registrationAnswer($registration, $member)->assertJsonPath('fullRefundUntil', $until);
        $full = CarbonImmutable::now() <= CarbonImmutable::parse($until);
        $this->assertSame($full, $amount === self::PRICE, $why.' What they are told is what the cancel gives back.');
        [, $as] = $this->signedIn(person: $member);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', $amount);

        $this->registrationAnswer($registration, $member)->assertJsonPath('fullRefundUntil', null);
    }

    /**
     * A moment as the API writes it.
     *
     * @param  CarbonImmutable  $moment  The moment.
     */
    private static function moment(CarbonImmutable $moment): string
    {
        return $moment->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
