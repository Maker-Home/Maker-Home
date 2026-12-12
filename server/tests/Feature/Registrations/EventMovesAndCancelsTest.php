<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HookName;
use App\Enums\Events\EventPlaceType;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledEvent;
use App\Listeners\Registrations\TellRegistrationsOfMovedEvent;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;
use App\Services\Events\EventRepository;
use App\Services\Registrations\RegistrationNotices;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingAreaInput;
use App\Support\Events\MeetingInput;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookListeners;
use Carbon\CarbonImmutable;

/**
 * When the organization moves or cancels an event (docs/design.md EVT-8, MSG-2; proposal N8 of the plan): a
 * canceled event cancels every registration with everything paid given back, once, though its hook is
 * delivered twice, and tells each person; a moved event tells each person registered when and where it now
 * is and why, and lets them cancel for a full refund until it starts, whatever the deadline; a change that
 * is not a move tells nobody.
 */
final class EventMovesAndCancelsTest extends RegistrationsTestCase
{
    public function test_both_listeners_are_registered_on_the_first_slices_hooks(): void
    {
        $listeners = $this->app->make(HookListeners::class);

        $this->assertContains(CancelRegistrationsOfCanceledEvent::class, $listeners->of(HookName::EventCanceled));
        $this->assertContains(TellRegistrationsOfMovedEvent::class, $listeners->of(HookName::EventChanged));
    }

    public function test_a_canceled_event_refunds_every_registration_once_though_the_hook_is_delivered_twice(): void
    {
        [$admin] = $this->signedIn();
        $event = $this->membersClass(seats: 4, price: 2500);
        $first = $this->member();
        $second = $this->member();
        $mine = $this->registrations->registered($event, $first)->registrations[0];
        $theirs = $this->registrations->registered($event, $second)->registrations[0];
        $this->work();
        $book = $this->app->make(EventRepository::class);
        $canceled = $book->cancel($event, 'The instructor is ill.');
        $this->assertInstanceOf(Event::class, $canceled);
        $hook = $this->hook(HookName::EventCanceled, $event, [], $admin->public_id);
        $listener = $this->app->make(CancelRegistrationsOfCanceledEvent::class);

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
        $event = $this->events->membersClass($this->ground->area(), $this->category, $this->ground->membersCourse($this->money(2500), 4), CarbonImmutable::now()->addHours(30)->startOfHour()->toDateTimeImmutable());
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $kept = $this->registrations->registered($event, $other)->registrations[0];
        $this->work();
        // The clock stands still in a test: the move comes a minute after the seats were taken, as it would.
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $newStart = CarbonImmutable::now()->addHours(10)->startOfHour()->toDateTimeImmutable();
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
        $book = $this->app->make(EventRepository::class);
        $area = $this->ground->area();
        $moved = $book->schedule($event, new EventSchedule([new MeetingInput($meeting->public_id, $newStart, $newStart->modify('+2 hours'), [new MeetingAreaInput($area->id)])], new EventPlaceInput(EventPlaceType::Area), 'The room is being painted'));
        $this->assertInstanceOf(Event::class, $moved);
        $hook = $this->hook(HookName::EventChanged, $event, ['meetings', 'place'], null);
        $listener = $this->app->make(TellRegistrationsOfMovedEvent::class);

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
        $event = $this->membersClass(price: 0);
        $registration = $this->registrations->registered($event, $member)->registrations[0];

        $this->app->make(TellRegistrationsOfMovedEvent::class)->handle($this->hook(HookName::EventChanged, $event, ['description'], null));

        $this->assertNotContains(RegistrationNotices::CHANGED, $this->noticesFor($registration->public_id));
    }

    /**
     * A hook as a listener is handed it.
     *
     * @param  HookName  $name  The hook.
     * @param  Event  $event  The event it names.
     * @param  list<string>  $changed  The fields it says changed.
     * @param  ?string  $causedBy  The public id of the person who caused it; null for none.
     */
    private function hook(HookName $name, Event $event, array $changed, ?string $causedBy): HookAnnouncement
    {
        return new HookAnnouncement($this->unknownId(), $name, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $event->public_id], $changed, [], null, $causedBy, null);
    }
}
