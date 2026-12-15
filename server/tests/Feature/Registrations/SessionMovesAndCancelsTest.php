<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HookName;
use App\Enums\Sessions\SessionPlaceType;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledSession;
use App\Listeners\Registrations\TellRegistrationsOfMovedSession;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Sessions\SessionRepository;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookListeners;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedule;
use App\Support\Sessions\SessionTimesInput;
use Carbon\CarbonImmutable;

/**
 * When the organization moves or cancels a session (docs/design.md EVT-8, MSG-2; proposal N8 of the plan): a
 * canceled session cancels every registration with everything paid given back, once, though its hook is
 * delivered twice, and tells each person; a moved session tells each person registered when and where it now
 * is and why, and lets them cancel for a full refund until it starts, whatever the deadline; a change that
 * is not a move tells nobody.
 */
final class SessionMovesAndCancelsTest extends RegistrationsTestCase
{
    public function test_both_listeners_are_registered_on_the_first_slices_hooks(): void
    {
        $listeners = $this->app->make(HookListeners::class);

        $this->assertContains(CancelRegistrationsOfCanceledSession::class, $listeners->of(HookName::SessionCanceled));
        $this->assertContains(TellRegistrationsOfMovedSession::class, $listeners->of(HookName::SessionChanged));
    }

    public function test_a_canceled_event_refunds_every_registration_once_though_the_hook_is_delivered_twice(): void
    {
        [$admin] = $this->signedIn();
        $session = $this->membersClass(seats: 4, price: 2500);
        $first = $this->member();
        $second = $this->member();
        $mine = $this->registrations->registered($session, $first)->registrations[0];
        $theirs = $this->registrations->registered($session, $second)->registrations[0];
        $this->work();
        $book = $this->app->make(SessionRepository::class);
        $canceled = $book->cancel($session, 'The instructor is ill.');
        $this->assertInstanceOf(Session::class, $canceled);
        $hook = $this->hook(HookName::SessionCanceled, $session, [], $admin->public_id);
        $listener = $this->app->make(CancelRegistrationsOfCanceledSession::class);

        $listener->handle($hook);
        $listener->handle($hook);

        foreach ([[$mine, $first], [$theirs, $second]] as [$registration, $person]) {
            $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
            $this->assertNotNull($stored->canceled_at);
            $this->assertSame(1, $this->stored(RefundOrder::class)->where('person_id', $person->id)->count(), 'One refund for one registration, however often the hook comes.');
            $this->assertSame(2500, (int) $this->stored(RefundOrder::class)->where('person_id', $person->id)->value('amount'));
            $this->assertSame([RegistrationNotices::CANCELED], array_values(array_filter($this->noticesFor($registration->public_id), static fn (string $key): bool => $key === RegistrationNotices::CANCELED)));
        }
        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::CANCELED, $mine->public_id));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertSame('The instructor is ill', $sent['target']->parameters['reason']);
        $this->assertStringContainsString('25.00', $sent['target']->parameters['refund']);
    }

    public function test_a_moved_event_tells_each_person_and_lets_them_cancel_for_a_full_refund_inside_the_deadline(): void
    {
        $member = $this->member();
        $other = $this->member();
        $session = $this->sessions->membersClass($this->ground->area(), $this->category, $this->ground->membersProgram($this->money(2500), 4), CarbonImmutable::now()->addHours(30)->startOfHour()->toDateTimeImmutable());
        $registration = $this->registrations->registered($session, $member)->registrations[0];
        $kept = $this->registrations->registered($session, $other)->registrations[0];
        $this->work();
        // The clock stands still in a test: the move comes a minute after the seats were taken, as it would.
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $newStart = CarbonImmutable::now()->addHours(10)->startOfHour()->toDateTimeImmutable();
        $book = $this->app->make(SessionRepository::class);
        $area = $this->ground->area();
        $moved = $book->schedule($session, SessionSchedule::whole(new SessionTimesInput($newStart, $newStart->modify('+2 hours'), [new BookedAreaInput($area->id)]), new SessionPlaceInput(SessionPlaceType::Area), 'The room is being painted'));
        $this->assertInstanceOf(Session::class, $moved);
        $hook = $this->hook(HookName::SessionChanged, $session, ['startsAt', 'endsAt'], null);
        $listener = $this->app->make(TellRegistrationsOfMovedSession::class);

        $listener->handle($hook);
        $listener->handle($hook);

        $this->assertSame([RegistrationNotices::CHANGED, RegistrationNotices::CHANGED], array_values(array_filter($this->noticesFor($kept->public_id), static fn (string $key): bool => $key === RegistrationNotices::CHANGED)), 'Pushed twice, both for the one move, which the notifier sends once.');
        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::CHANGED, $kept->public_id, $hook->hookId->value));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertSame(RegistrationNotices::CHANGED.'.'.$kept->public_id.'.'.$hook->hookId->value, $sent['origin']);
        $this->assertSame('The room is being painted', $sent['target']->parameters['reason']);
        $this->assertSame($area->name, $sent['target']->parameters['where']);

        $canceled = $this->registrations->canceled($registration, $member);

        $this->assertSame(2500, $canceled->refund?->amount, 'Ten hours before a moved event, inside the deadline, everything goes back.');
    }

    public function test_a_change_that_is_not_a_move_tells_nobody(): void
    {
        $member = $this->member();
        $session = $this->membersClass(price: 0);
        $registration = $this->registrations->registered($session, $member)->registrations[0];

        $this->app->make(TellRegistrationsOfMovedSession::class)->handle($this->hook(HookName::SessionChanged, $session, ['description'], null));

        $this->assertNotContains(RegistrationNotices::CHANGED, $this->noticesFor($registration->public_id));
    }

    /**
     * A hook as a listener is handed it.
     *
     * @param  HookName  $name  The hook.
     * @param  Session  $session  The session it names.
     * @param  list<string>  $changed  The fields it says changed.
     * @param  ?string  $causedBy  The public id of the person who caused it; null for none.
     */
    private function hook(HookName $name, Session $session, array $changed, ?string $causedBy): HookAnnouncement
    {
        return new HookAnnouncement($this->unknownId(), $name, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], $changed, [], null, $causedBy, null);
    }
}
