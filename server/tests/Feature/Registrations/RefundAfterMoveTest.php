<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Sessions\SessionPlaceType;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledSession;
use App\Listeners\Registrations\TellRegistrationsOfMovedSession;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Audit\MigrationWindow;
use App\Services\PaymentReports\RefundOrders;
use App\Services\Registrations\RegistrationFullRefundColumn;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionTermsReader;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Memberships\Money;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedule;
use App\Support\Sessions\SessionTermsSettings;
use App\Support\Sessions\SessionTimesInput;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The full refund after a move is for the people who were in the session when it moved (docs/design.md
 * EVT-8, EVT-7, P6): a registration whose seat was taken before the session's last move gives back
 * everything to a cancel until the session, as moved, starts; one made after it has the session's own terms,
 * the deadline and the share after it. Each further move, a move back included, gives the same to everyone
 * in the session at that move. The session's public terms are its own and a move changes nothing of them. What
 * a person is told, the registration's own `fullRefundUntil` and the calendar's `yours`, is what the cancel
 * then gives back, for a person's own cancel, an admin's, and a chain canceled together, each by its own
 * terms. The notice of a move offers the full refund only to a person for whom it holds. A seat taken at
 * or after the very moment of a move has the session's own terms. A canceled session gives back everything to
 * everyone, once, whether its person, an admin or the worker cancels first, and a cancel that met the
 * session's own cancel is made whole by the worker, and so is one made before it, given only the share,
 * which is told once of the rest; less what an admin gave back meanwhile, and all of it where its own
 * refund failed. A cancel in time, and one of a free seat, are given nothing more and told nothing. A cancel is judged by the terms that held when it was
 * made, which it writes beside its moment: a late cancel stays late, and a no-show, and one in time stays
 * in time, though the session moves afterwards, once or twice, or is canceled. A guardian who paid for a
 * child's seat is answered what its cancel gives back. A registration that cost nothing is told nothing of
 * a refund when the session moves.
 */
final class RefundAfterMoveTest extends OnItsWayTestCase
{
    /** The share given back after the deadline, in whole percent. */
    private const int SHARE = 40;

    /** The member's price of the class, in minor units. */
    private const int PRICE = 2500;

    /** What a cancel past the deadline gives back of the price, in minor units. */
    private const int SHARE_GIVEN = 1000;

    public function test_a_seat_taken_before_the_move_is_refunded_in_full_until_the_start_and_one_taken_after_has_the_events_terms(): void
    {
        $session = $this->movableClass(10);
        [$before, $alsoBefore] = [$this->registeredMember($session), $this->registeredMember($session)];
        $start = CarbonImmutable::instance($this->at(12));
        $this->move($session, $start);
        [$after, $alsoAfter] = [$this->registeredMember($session), $this->registeredMember($session)];

        $this->assertSame(self::moment($start->subHours(24)), $this->read($session, $after)->json('effectiveTerms.fullRefundUntil'), 'The event\'s terms are its own.');
        $this->assertCancel($session, $before, self::moment($start), self::PRICE, 'Before the deadline, registered before the move.');
        $this->assertCancel($session, $after, self::moment($start->subHours(24)), self::PRICE, 'Before the deadline, registered after the move.');
        $this->travelTo($start->subHours(12));
        $this->assertCancel($session, $alsoBefore, self::moment($start), self::PRICE, 'After the deadline, registered before the move.');
        $this->assertCancel($session, $alsoAfter, self::moment($start->subHours(24)), intdiv(self::PRICE * self::SHARE, 100), 'After the deadline, registered after the move.');
    }

    public function test_after_two_moves_everyone_in_the_event_at_the_last_one_is_refunded_in_full(): void
    {
        $session = $this->movableClass(10);
        $first = $this->registeredMember($session);
        $this->move($session, CarbonImmutable::instance($this->at(11)));
        $between = $this->registeredMember($session);
        $start = CarbonImmutable::instance($this->at(12));
        $this->move($session, $start);
        $last = $this->registeredMember($session);
        $this->travelTo($start->subHours(12));

        $this->assertCancel($session, $first, self::moment($start), self::PRICE, 'In the event at both moves.');
        $this->assertCancel($session, $between, self::moment($start), self::PRICE, 'In the event at the second move.');
        $this->assertCancel($session, $last, self::moment($start->subHours(24)), intdiv(self::PRICE * self::SHARE, 100), 'Registered after the last move.');
    }

    public function test_a_move_back_refunds_in_full_everyone_in_the_event_at_it_and_nobody_who_registers_afterwards(): void
    {
        $session = $this->movableClass(10);
        $start = CarbonImmutable::instance($this->at(10));
        $first = $this->registeredMember($session);
        $this->move($session, CarbonImmutable::instance($this->at(12)));
        $between = $this->registeredMember($session);
        $this->move($session, $start);
        $last = $this->registeredMember($session);

        $this->assertSame(self::moment($start->subHours(24)), $this->read($session, $last)->json('effectiveTerms.fullRefundUntil'), 'The terms are as they were set.');
        $this->travelTo($start->subHours(12));
        $this->assertCancel($session, $first, self::moment($start), self::PRICE, 'In the event at the move back.');
        $this->assertCancel($session, $between, self::moment($start), self::PRICE, 'Registered between the moves, and in the event at the move back.');
        $this->assertCancel($session, $last, self::moment($start->subHours(24)), intdiv(self::PRICE * self::SHARE, 100), 'Registered after the move back.');
    }

    public function test_an_event_nobody_is_in_moved_keeps_its_terms_for_whoever_registers_afterwards(): void
    {
        $session = $this->movableClass(10);
        $start = CarbonImmutable::instance($this->at(11));
        $this->move($session, $start);
        $member = $this->registeredMember($session);

        $this->assertSame(self::moment($start->subHours(24)), $this->read($session, $member)->json('effectiveTerms.fullRefundUntil'));
        $this->travelTo($start->subHours(12));
        $this->assertCancel($session, $member, self::moment($start->subHours(24)), intdiv(self::PRICE * self::SHARE, 100), 'Nobody was in it when it moved.');
    }

    public function test_an_admins_cancel_gives_back_by_the_registrations_own_terms(): void
    {
        $session = $this->movableClass(10);
        $before = $this->registeredMember($session);
        $start = CarbonImmutable::instance($this->at(11));
        $this->move($session, $start);
        $after = $this->registeredMember($session);
        $this->travelTo($start->subHours(12));
        [, $admin] = $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel]);

        $this->cancel($this->registrationOf($session, $before), $admin)->assertStatus(200)->assertJsonPath('registration.state', 'canceled');
        $this->cancel($this->registrationOf($session, $after), $admin)->assertStatus(200)->assertJsonPath('registration.state', 'canceled');

        $this->assertSame(self::PRICE, (int) $this->stored(RefundOrder::class)->where('person_id', $before->id)->value('amount'), 'Registered before the move.');
        $this->assertSame(intdiv(self::PRICE * self::SHARE, 100), (int) $this->stored(RefundOrder::class)->where('person_id', $after->id)->value('amount'), 'Registered after the move.');
    }

    public function test_a_chain_canceled_together_gives_back_each_registration_by_its_own_terms(): void
    {
        // Both classes take a deadline a month before they start, so a cancel now is past it.
        $this->terms(24 * 30);
        $earlierProgram = $this->program(self::PRICE);
        $safety = $this->grants($earlierProgram);
        $earlier = $this->classOf($earlierProgram, 3);
        $later = $this->classOf($this->program(2000, $safety), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        foreach ([$earlier, $later] as $session) {
            $this->register($member, $session, $as)->assertStatus(201);
            $this->work();
        }
        $this->move($earlier, CarbonImmutable::instance($this->at(3, 17)));

        $this->assertSame(self::moment(CarbonImmutable::instance($this->at(3, 17))), $this->registrationResponse($this->registrationOf($earlier, $member), $member)->json('fullRefundUntil'));
        $this->cancel($this->registrationOf($earlier, $member), $as, ['cancelLinked' => true])->assertStatus(200)
            ->assertJsonPath('canceled.0.givenBack.amount', self::PRICE)
            ->assertJsonPath('canceled.1.givenBack.amount', intdiv(2000 * self::SHARE, 100));
    }

    public function test_a_canceled_event_gives_back_everything_to_everyone(): void
    {
        $session = $this->movableClass(10);
        $start = CarbonImmutable::instance($this->at(11));
        $this->move($session, $start);
        $after = $this->registeredMember($session);
        $this->travelTo($start->subHours(12));
        $canceled = $this->app->make(SessionRepository::class)->cancel($this->stored(Session::class)->whereKey($session->id)->sole(), 'The instructor is ill.');
        $this->assertInstanceOf(Session::class, $canceled);

        $this->app->make(CancelRegistrationsOfCanceledSession::class)->handle(new HookAnnouncement($this->unknownId(), HookName::SessionCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], [], [], null, null, null));

        $this->assertNotNull($this->registrationOf($session, $after)->canceled_at);
        $this->assertSame(self::PRICE, (int) $this->stored(RefundOrder::class)->where('person_id', $after->id)->value('amount'), 'Registered after the move and past the deadline, everything goes back.');
    }

    public function test_the_notice_of_a_move_offers_the_full_refund_only_to_a_person_who_was_in_the_event_when_it_moved(): void
    {
        $session = $this->movableClass(10);
        $before = $this->registeredMember($session);
        $this->move($session, CarbonImmutable::instance($this->at(11)));
        $after = $this->registeredMember($session);
        $hook = new HookAnnouncement($this->unknownId(), HookName::SessionChanged, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], ['startsAt', 'endsAt'], [], null, null, null);

        $this->app->make(TellRegistrationsOfMovedSession::class)->handle($hook);

        foreach ([[$before, RegistrationNotices::FULL_REFUND_WORDS, 'In the event when it moved.'], [$after, '', 'Registered after the move: the new time and nothing of a refund.']] as [$member, $words, $why]) {
            $registration = $this->registrationOf($session, $member);
            $this->assertContains(RegistrationNotices::CHANGED, $this->noticesFor($registration->public_id), 'Everyone registered is told of the move.');
            $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::CHANGED, $registration->public_id, $hook->hookId->value));
            $sent = end($this->notifier->sent);
            $this->assertIsArray($sent);
            $this->assertSame($words, $sent['target']->parameters['fullRefund'], $why);
        }
    }

    public function test_a_registration_of_a_canceled_event_canceled_by_its_person_or_an_admin_before_the_worker_gives_back_everything_once(): void
    {
        $session = $this->movableClass(10);
        [$own, $byAdmin, $left] = [$this->registeredMember($session), $this->registeredMember($session), $this->registeredMember($session)];
        $start = CarbonImmutable::instance($this->at(10));
        $this->travelTo($start->subHours(12));
        $this->cancelSession($session);
        [, $admin] = $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel]);
        [, $as] = $this->signedIn(person: $own);

        $this->read($session, $own)->assertJsonPath('yours.registration.mayCancel', true)->assertJsonPath('yours.registration.fullRefundUntil', self::moment($start));
        $this->cancel($this->registrationOf($session, $own), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::PRICE);
        $this->cancel($this->registrationOf($session, $byAdmin), $admin)->assertStatus(200)->assertJsonPath('registration.state', 'canceled');
        $this->workerCancels($session);

        foreach ([$own, $byAdmin, $left] as $member) {
            $this->assertSame([self::PRICE], array_map(intval(...), $this->stored(RefundOrder::class)->where('person_id', $member->id)->pluck('amount')->all()), 'Everything, once.');
        }
    }

    public function test_a_registration_the_worker_canceled_first_is_answered_as_it_stands_and_given_nothing_twice(): void
    {
        $session = $this->movableClass(10);
        $member = $this->registeredMember($session);
        $this->travelTo(CarbonImmutable::instance($this->at(10))->subHours(12));
        $this->cancelSession($session);
        $this->workerCancels($session);
        [, $as] = $this->signedIn(person: $member);

        $this->cancel($this->registrationOf($session, $member), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::PRICE);

        $this->assertSame(1, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count());
    }

    public function test_a_cancel_is_judged_by_the_terms_when_it_was_made_and_one_in_the_event_at_the_move_is_in_time_until_the_start(): void
    {
        $session = $this->movableClass(10);
        [$lateBefore, $inTheMove, $registeredAfter] = [$this->registeredMember($session), $this->registeredMember($session), null];
        $start = CarbonImmutable::instance($this->at(10));
        $this->travelTo($start->subHours(12));
        [, $as] = $this->signedIn(person: $lateBefore);
        $this->cancel($this->registrationOf($session, $lateBefore), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', intdiv(self::PRICE * self::SHARE, 100));
        $moved = $start->addHour();
        $this->move($session, $moved);
        $registeredAfter = $this->registeredMember($session);
        $this->travelTo($moved->subHours(12));
        $this->assertCancel($session, $inTheMove, self::moment($moved), self::PRICE, 'In the event at the move, past the deadline.');
        $this->assertCancel($session, $registeredAfter, self::moment($moved->subHours(24)), intdiv(self::PRICE * self::SHARE, 100), 'Registered after the move, past the deadline.');

        $this->submit($this->stored(Session::class)->whereKey($session->id)->sole());

        $this->assertSame('noShow', $this->registrationResponse($this->registrationOf($session, $lateBefore), $lateBefore)->json('attendance'), 'Canceled late before the move: the move changes nothing of it.');
        $this->assertNull($this->registrationResponse($this->registrationOf($session, $inTheMove), $inTheMove)->json('attendance'), 'In the event at the move: in time until the start.');
        $this->assertSame('noShow', $this->registrationResponse($this->registrationOf($session, $registeredAfter), $registeredAfter)->json('attendance'), 'Registered after the move: the event\'s deadline.');
    }

    public function test_a_seat_taken_before_the_moment_of_the_move_has_the_full_refund_and_one_taken_at_or_after_it_the_events_terms(): void
    {
        $session = $this->movableClass(10);
        $this->move($session, CarbonImmutable::instance($this->at(11)));
        $moved = $this->stored(Session::class)->whereKey($session->id)->sole();
        $movedAt = $moved->moved_at?->toDateTimeImmutable();
        $this->assertNotNull($movedAt);
        $start = $moved->starts_at->toDateTimeImmutable();
        $reader = $this->app->make(SessionTermsReader::class);

        $this->assertEquals($start, $reader->termsOf($moved, $movedAt->modify('-1 microsecond'))->fullRefundUntil, 'A microsecond before the move.');
        $this->assertEquals($start->modify('-24 hours'), $reader->termsOf($moved, $movedAt)->fullRefundUntil, 'At the moment of the move.');
        $this->assertEquals($start->modify('-24 hours'), $reader->termsOf($moved, $movedAt->modify('+1 microsecond'))->fullRefundUntil, 'After the move.');
        $this->assertEquals($start->modify('-24 hours'), $reader->termsOf($moved)->fullRefundUntil, 'The event\'s own terms.');
    }

    public function test_registration_closes_the_events_hours_before_it_starts_and_a_move_moves_the_close_with_it(): void
    {
        $session = $this->movableClass(10);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->change($session, new SessionInput(['registrationClosesHoursBefore'], registrationClosesHoursBefore: 5)));
        $closesAt = fn (): \DateTimeImmutable => $this->app->make(SessionTermsReader::class)->termsOf($this->stored(Session::class)->whereKey($session->id)->sole())->closesAt;
        $this->assertEquals(CarbonImmutable::instance($this->at(10))->subHours(5)->toDateTimeImmutable(), $closesAt());

        $this->move($session, CarbonImmutable::instance($this->at(12)));

        $this->assertEquals(CarbonImmutable::instance($this->at(12))->subHours(5)->toDateTimeImmutable(), $closesAt(), 'Five hours before the start it has now.');
    }

    public function test_a_late_cancel_stays_late_when_the_class_then_moves_later_and_nothing_changes_what_it_was_judged_by(): void
    {
        $session = $this->movableClass(10);
        $member = $this->registeredMember($session);
        $start = CarbonImmutable::instance($this->at(10));
        $this->travelTo($start->subHours(12));
        [, $as] = $this->signedIn(person: $member);
        $this->cancel($this->registrationOf($session, $member), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', intdiv(self::PRICE * self::SHARE, 100));
        $kept = $this->keptFor($session, $member);
        $this->assertEquals($start->subHours(24), $kept, 'The deadline of the event\'s own terms, written at the cancel.');

        $this->cancel($this->registrationOf($session, $member), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', intdiv(self::PRICE * self::SHARE, 100));
        $moved = $start->addDays(2);
        $this->move($session, $moved);
        $this->assertEquals($kept, $this->keptFor($session, $member), 'Neither a second cancel nor a move changes it.');
        $this->submit($this->stored(Session::class)->whereKey($session->id)->sole());

        $this->assertSame('noShow', $this->registrationResponse($this->registrationOf($session, $member), $member)->json('attendance'), 'Canceled 12 hours before the start it had: late, though the class moved two days later.');
        $this->assertSame([intdiv(self::PRICE * self::SHARE, 100)], array_map(intval(...), $this->stored(RefundOrder::class)->where('person_id', $member->id)->pluck('amount')->all()));
    }

    public function test_a_cancel_in_time_stays_in_time_when_the_class_then_moves_earlier(): void
    {
        $session = $this->movableClass(10);
        $member = $this->registeredMember($session);
        [, $as] = $this->signedIn(person: $member);
        $this->cancel($this->registrationOf($session, $member), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::PRICE);
        $this->move($session, CarbonImmutable::now()->addHours(12));
        $this->submit($this->stored(Session::class)->whereKey($session->id)->sole());

        $this->assertNull($this->registrationResponse($this->registrationOf($session, $member), $member)->json('attendance'), 'Canceled ten days ahead: in time, though the class moved up to start 12 hours after the cancel.');
    }

    public function test_a_cancel_between_two_moves_keeps_the_terms_of_the_person_who_made_it(): void
    {
        $from = 0;
        foreach (['an hour' => 1, 'three days' => 72] as $case => $hours) {
            $session = $this->movableClass($from + 10);
            $inTheMove = $this->registeredMember($session);
            $firstStart = CarbonImmutable::instance($this->at($from + 10))->addHour();
            $this->move($session, $firstStart);
            $afterTheMove = $this->registeredMember($session);
            $this->travelTo($firstStart->subHours(12));
            $this->assertCancel($session, $inTheMove, self::moment($firstStart), self::PRICE, "In the class at the first move ({$case}).");
            $this->assertCancel($session, $afterTheMove, self::moment($firstStart->subHours(24)), intdiv(self::PRICE * self::SHARE, 100), "Registered after the first move ({$case}).");
            $this->assertEquals($firstStart, $this->keptFor($session, $inTheMove));
            $this->assertEquals($firstStart->subHours(24), $this->keptFor($session, $afterTheMove));
            $this->move($session, $firstStart->addHours($hours));
            $this->submit($this->stored(Session::class)->whereKey($session->id)->sole());

            $this->assertNull($this->registrationResponse($this->registrationOf($session, $inTheMove), $inTheMove)->json('attendance'), "Told the full refund ran to the start, and canceled before it: in time, the second move {$case} later.");
            $this->assertSame('noShow', $this->registrationResponse($this->registrationOf($session, $afterTheMove), $afterTheMove)->json('attendance'), "Canceled past the event's deadline: late, the second move {$case} later.");
            // The next case starts at noon on a day well past this one's class, as the first did.
            $from += 30;
            $this->travelTo($this->today->addDays($from)->setTime(12, 0));
        }
    }

    public function test_a_late_cancel_made_before_the_class_is_canceled_is_given_the_rest_once_and_told_once(): void
    {
        $session = $this->movableClass(10);
        $member = $this->registeredMember($session);
        $this->travelTo(CarbonImmutable::instance($this->at(10))->subHours(12));
        [, $as] = $this->signedIn(person: $member);
        $this->cancel($this->registrationOf($session, $member), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::SHARE_GIVEN);
        $kept = $this->keptFor($session, $member);
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $this->cancelSession($session);
        $this->workerCancels($session);
        $this->workerCancels($session);

        $this->assertEquals($kept, $this->keptFor($session, $member), 'The event\'s cancel changes nothing of what the cancel was judged by.');
        $this->assertSame([self::SHARE_GIVEN, self::PRICE - self::SHARE_GIVEN], $this->refundsTo($member), 'The share, then the rest, once over two deliveries.');
        $registration = $this->registrationOf($session, $member);
        $told = $this->canceledNoticesOf($registration->public_id);
        $this->assertCount(1, $told, 'Told once.');
        $this->assertNotNull($told[0]);
        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::CANCELED, $registration->public_id, $told[0]));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertSame('It was canceled already, and the rest of what was paid for it, $15.00, is being refunded to the card it was paid with.', $sent['target']->parameters['refund']);
    }

    public function test_a_cancel_in_time_or_of_a_free_seat_before_the_class_is_canceled_is_given_nothing_more_and_told_nothing(): void
    {
        $session = $this->movableClass(10);
        $inTime = $this->registeredMember($session);
        $free = $this->classOf($this->program(0), 10);
        $freeMember = $this->registeredMember($free);
        foreach ([[$session, $inTime], [$free, $freeMember]] as [$one, $member]) {
            [, $as] = $this->signedIn(person: $member);
            $this->cancel($this->registrationOf($one, $member), $as)->assertStatus(200);
        }
        $this->travelTo(CarbonImmutable::now()->addMinute());
        foreach ([$session, $free] as $one) {
            $this->cancelSession($one);
            $this->workerCancels($one);
        }

        $this->assertSame([self::PRICE], $this->refundsTo($inTime), 'Everything went back at the cancel.');
        $this->assertSame([], $this->refundsTo($freeMember), 'Nothing was paid.');
        foreach ([[$session, $inTime], [$free, $freeMember]] as [$one, $member]) {
            $this->assertSame([], $this->canceledNoticesOf($this->registrationOf($one, $member)->public_id), 'Nothing given, nobody told.');
        }
    }

    public function test_an_admins_own_refund_after_a_late_cancel_is_counted_and_the_class_cancel_gives_what_is_left(): void
    {
        $session = $this->movableClass(10);
        $member = $this->registeredMember($session);
        $this->travelTo(CarbonImmutable::instance($this->at(10))->subHours(12));
        [, $as] = $this->signedIn(person: $member);
        $this->cancel($this->registrationOf($session, $member), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::SHARE_GIVEN);
        $share = $this->stored(RefundOrder::class)->where('person_id', $member->id)->sole();
        $payment = $this->stored(Payment::class)->whereKey($share->payment_id)->sole();
        $admin = $this->people->withSignIn();
        $refunds = $this->app->make(RefundOrders::class);
        $ordered = $refunds->order($payment, new Money(500, $payment->currency), null, 'A goodwill refund.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $ordered);
        $this->assertInstanceOf(RefundOrder::class, $refunds->confirm($ordered, ActedBy::person($admin)));
        $this->travelTo(CarbonImmutable::now()->addMinute());

        $this->cancelSession($session);
        $this->workerCancels($session);

        $this->assertSame([self::SHARE_GIVEN, 500, self::PRICE - self::SHARE_GIVEN - 500], $this->refundsTo($member), 'What is left, and no more than was paid.');
    }

    public function test_a_late_cancel_whose_refund_failed_is_given_everything_by_the_class_cancel_once(): void
    {
        $session = $this->movableClass(10);
        $member = $this->registeredMember($session);
        $this->travelTo(CarbonImmutable::instance($this->at(10))->subHours(12));
        [, $as] = $this->signedIn(person: $member);
        $this->cancel($this->registrationOf($session, $member), $as)->assertStatus(200);
        $share = $this->stored(RefundOrder::class)->where('person_id', $member->id)->sole();
        DB::transaction(function () use ($share): void {
            $failed = $this->stored(RefundOrder::class)->whereKey($share->id)->lockForUpdate()->sole();
            $failed->forceFill(['state' => PaymentReportsRefundState::Failed, 'failure_reason' => PaymentFailureReason::NeverWorks]);
            $failed->save();
        });
        $this->travelTo(CarbonImmutable::now()->addMinute());

        $this->cancelSession($session);
        $this->workerCancels($session);
        $this->workerCancels($session);

        $this->assertSame([self::SHARE_GIVEN, self::PRICE], $this->refundsTo($member), 'The failed share gave nothing, so everything goes back, once.');
        $told = $this->canceledNoticesOf($this->registrationOf($session, $member)->public_id);
        $this->assertCount(1, $told);
        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::CANCELED, $this->registrationOf($session, $member)->public_id, $told[0]));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertSame('It was canceled already, and what was paid for it, $25.00, is being refunded to the card it was paid with.', $sent['target']->parameters['refund']);
    }

    public function test_a_cancel_that_met_the_classs_own_cancel_is_made_whole_by_the_worker_once(): void
    {
        $session = $this->movableClass(10);
        [$member, $byAdmin] = [$this->registeredMember($session), $this->registeredMember($session)];
        $cancelAt = CarbonImmutable::instance($this->at(10))->subHours(12);
        // The member's cancel read the class before its cancel was committed, so it gave the share; the
        // class's cancel is written a moment before the member's.
        $this->travelTo($cancelAt);
        [, $as] = $this->signedIn(person: $member);
        $this->cancel($this->registrationOf($session, $member), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', intdiv(self::PRICE * self::SHARE, 100));
        $this->travelTo($cancelAt->subSecond());
        $this->cancelSession($session);
        $this->travelTo($cancelAt->addMinute());
        [, $admin] = $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel]);
        $this->cancel($this->registrationOf($session, $byAdmin), $admin)->assertStatus(200);

        $this->workerCancels($session);
        $this->workerCancels($session);

        $this->assertSame([intdiv(self::PRICE * self::SHARE, 100), self::PRICE - intdiv(self::PRICE * self::SHARE, 100)], array_map(intval(...), $this->stored(RefundOrder::class)->where('person_id', $member->id)->orderBy('id')->pluck('amount')->all()), 'Made whole, once, over two deliveries.');
        $this->assertSame([self::PRICE], array_map(intval(...), $this->stored(RefundOrder::class)->where('person_id', $byAdmin->id)->pluck('amount')->all()));
        foreach ([$member, $byAdmin] as $each) {
            $registration = $this->registrationOf($session, $each);
            $this->assertSame([RegistrationNotices::CANCELED], array_values(array_filter($this->noticesFor($registration->public_id), static fn (string $key): bool => $key === RegistrationNotices::CANCELED)), 'Everyone registered when the class was canceled is told, once.');
            $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::CANCELED, $registration->public_id));
            $sent = end($this->notifier->sent);
            $this->assertIsArray($sent);
            $this->assertStringContainsString('$25.00', $sent['target']->parameters['refund'], 'They are told of everything given back.');
        }
    }

    public function test_the_notice_of_a_move_says_nothing_of_a_refund_to_a_registration_that_cost_nothing(): void
    {
        $this->terms(24);
        $session = $this->classOf($this->program(0), 10);
        $member = $this->registeredMember($session);
        $this->move($session, CarbonImmutable::instance($this->at(11)));

        $registration = $this->registrationOf($session, $member);
        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::CHANGED, $registration->public_id, $this->unknownId()->value));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertSame('', $sent['target']->parameters['fullRefund']);
    }

    public function test_a_guardian_who_paid_is_answered_what_a_cancel_of_their_childs_registration_gives_back(): void
    {
        $session = $this->movableClass(10);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->fixture->inGoodStanding(holder: $guardian);
        $this->savedFake($guardian, $this->plugin, 'succeeded');
        $this->signAgreement($guardian);
        $this->signAgreement($child, $guardian);
        [, $as] = $this->signedIn(person: $guardian);
        $this->register($guardian, $session, $as, ['attendeeIds' => [$child->public_id]])->assertStatus(201);
        $this->work();

        $this->cancel($this->registrationOf($session, $child), $as)->assertStatus(200)
            ->assertJsonPath('givenBack.amount', self::PRICE)
            ->assertJsonPath('canceled.0.givenBack.amount', self::PRICE)
            ->assertJsonPath('registration.price.amount', self::PRICE);
    }

    public function test_a_cancel_while_the_column_of_what_it_was_judged_by_is_pending_is_judged_as_before(): void
    {
        $session = $this->movableClass(10);
        $member = $this->registeredMember($session);
        [, $as] = $this->signedIn(person: $member);

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE registrations DROP COLUMN full_refund_until');
            });
            $this->swap(RegistrationFullRefundColumn::class, new RegistrationFullRefundColumn($this->app->make(ConnectionResolverInterface::class)));

            $this->cancel($this->registrationOf($session, $member), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', self::PRICE);
            $this->callOperation('GET', '/api/v1/registrations/'.$this->registrationOf($session, $member)->public_id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'canceled');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The amounts of every refund ordered to a member, the oldest first.
     *
     * @param  Person  $member  The member.
     * @return list<int>
     */
    private function refundsTo(Person $member): array
    {
        return array_values(array_map(intval(...), $this->stored(RefundOrder::class)->where('person_id', $member->id)->orderBy('id')->pluck('amount')->all()));
    }

    /**
     * The cause of each notice that a registration's session was canceled, pushed and not yet sent.
     *
     * @param  string  $registrationId  The registration's public id.
     * @return list<?string>
     */
    private function canceledNoticesOf(string $registrationId): array
    {
        $causes = [];
        foreach (DB::table('jobs')->where('payload', 'like', '%'.$registrationId.'%')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendRegistrationNotice::class]]) : null;
            if ($sent instanceof SendRegistrationNotice && $sent->registrationId === $registrationId && $sent->notice === RegistrationNotices::CANCELED) {
                $causes[] = $sent->cause;
            }
        }

        return $causes;
    }

    /**
     * Cancel a class as an admin does, the worker not yet run.
     *
     * @param  Session  $session  The class.
     */
    private function cancelSession(Session $session): void
    {
        $canceled = $this->app->make(SessionRepository::class)->cancel($this->stored(Session::class)->whereKey($session->id)->sole(), 'The instructor is ill.');
        $this->assertInstanceOf(Session::class, $canceled);
    }

    /**
     * Run the worker that cancels every registration of a canceled session.
     *
     * @param  Session  $session  The class.
     */
    private function workerCancels(Session $session): void
    {
        $this->app->make(CancelRegistrationsOfCanceledSession::class)->handle(new HookAnnouncement($this->unknownId(), HookName::SessionCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], [], [], null, null, null));
    }

    /**
     * Set the terms a class made from now on states: the hours of its full refund and the share after.
     *
     * @param  int  $hours  The hours before the start that the full refund ends.
     */
    private function terms(int $hours): void
    {
        $this->settings->set(SessionTermsSettings::CANCEL_HOURS_BEFORE, $hours);
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 100 - self::SHARE);
    }

    /**
     * A published session at the member's price, a day's notice for a full refund, and the share after it.
     *
     * @param  int  $days  How many days from now it starts.
     */
    private function movableClass(int $days): Session
    {
        $this->terms(24);

        return $this->classOf($this->program(self::PRICE), $days);
    }

    /**
     * A member registered for a class through the API, with their payment worked, a minute after the last
     * thing the test did, so the moment their seat was taken is apart from a move's.
     *
     * @param  Session  $session  The class.
     */
    private function registeredMember(Session $session): Person
    {
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->register($member, $session, $as)->assertStatus(201);
        $this->work();
        $this->travelTo(CarbonImmutable::now()->addMinute());

        return $member;
    }

    /**
     * Move a class to another start, as an admin does, a minute after the last thing the test did.
     *
     * @param  Session  $session  The class.
     * @param  CarbonImmutable  $start  Its new start.
     */
    private function move(Session $session, CarbonImmutable $start): void
    {
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $stored = $this->stored(Session::class)->whereKey($session->id)->sole();
        $moved = $this->app->make(SessionRepository::class)->schedule($stored, SessionSchedule::whole(new SessionTimesInput($start->toDateTimeImmutable(), $start->addHours(2)->toDateTimeImmutable(), [new BookedAreaInput($this->ground->area()->id)]),
            new SessionPlaceInput(SessionPlaceType::Area),
            'The room is being painted',
        ));
        $this->assertInstanceOf(Session::class, $moved);
        $this->assertNotNull($moved->moved_at);
    }

    /**
     * The calendar's read of the class to a member.
     *
     * @param  Session  $session  The class.
     * @param  Person  $member  The member.
     * @return TestResponse<Response>
     */
    private function read(Session $session, Person $member): TestResponse
    {
        [, $as] = $this->signedIn(person: $member);

        return $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200);
    }

    /**
     * A registration's own read, to its person.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $member  Its person.
     * @return TestResponse<Response>
     */
    private function registrationResponse(Registration $registration, Person $member): TestResponse
    {
        [, $as] = $this->signedIn(person: $member);

        return $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->assertStatus(200);
    }

    /**
     * What a member is told of their registration, by the calendar and by its own read, then their own
     * cancel of it, which gives back what they were told.
     *
     * @param  Session  $session  The class.
     * @param  Person  $member  The member.
     * @param  string  $until  The moment they are told a cancel gives back everything until.
     * @param  int  $amount  What the cancel gives back now, in minor units.
     * @param  string  $why  The case.
     */
    private function assertCancel(Session $session, Person $member, string $until, int $amount, string $why): void
    {
        $registration = $this->registrationOf($session, $member);
        $this->read($session, $member)->assertJsonPath('yours.registration.fullRefundUntil', $until)->assertJsonPath('yours.registration.mayCancel', true);
        $this->registrationResponse($registration, $member)->assertJsonPath('fullRefundUntil', $until);
        $full = CarbonImmutable::now() <= CarbonImmutable::parse($until);
        $this->assertSame($full, $amount === self::PRICE, $why.' What they are told is what the cancel gives back.');
        [, $as] = $this->signedIn(person: $member);

        $this->cancel($registration, $as)->assertStatus(200)->assertJsonPath('givenBack.amount', $amount);

        $this->registrationResponse($registration, $member)->assertJsonPath('fullRefundUntil', null);
    }

    /**
     * The moment a member's registration of a class was written, at its cancel, to have its full refund run to.
     *
     * @param  Session  $session  The class.
     * @param  Person  $member  The member.
     */
    private function keptFor(Session $session, Person $member): CarbonImmutable
    {
        $kept = $this->registrationOf($session, $member)->full_refund_until;
        $this->assertNotNull($kept, 'A cancel writes it.');

        return $kept;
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
