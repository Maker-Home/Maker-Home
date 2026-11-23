<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Events\WaitlistMode;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\EventWalkInCode;
use App\Models\Registrations\Registration;
use App\Support\EventGround\WaitlistSettings;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;

/**
 * What an event walk-in code lifts (docs/design.md EVT-40, EVT-3, EVT-4, EVT-12, CERT-5): registration that
 * has closed, an event that has started or ended until its attendance is submitted, a full event, a seat
 * open for the waiting list alone, a certification the course requires or its refresher asks, and an event for members. Each is
 * refused without the code and taken with it, three ways: a member with a saved method, a member who pays
 * with another card, and a visitor. Each seat taken with a code is confirmed only once it is paid.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class EventWalkInLiftsTest extends EventWalkInsTestCase
{
    public function test_a_class_whose_registration_has_closed_because_it_started_is_lifted(): void
    {
        $this->liftedEachWay(fn (): Event => $this->openClass(seats: 5), 'registrationClosed', static fn (EventMeeting $first): CarbonImmutable => CarbonImmutable::instance($first->starts_at)->addMinutes(5));
    }

    public function test_a_class_that_has_ended_is_lifted_until_its_attendance_is_submitted(): void
    {
        $this->liftedEachWay(fn (): Event => $this->openClass(seats: 5), 'eventEnded', static fn (EventMeeting $first): CarbonImmutable => CarbonImmutable::instance($first->ends_at)->addMinutes(5));
    }

    public function test_a_full_class_is_lifted_for_the_one_seat(): void
    {
        $this->liftedEachWay(function (): Event {
            $event = $this->openClass(seats: 1);
            $this->registrations->registered($event, $this->member());
            $this->work();

            return $event;
        }, 'eventFull');
    }

    public function test_a_seat_open_for_the_waiting_list_alone_is_lifted(): void
    {
        $this->settings->set(WaitlistSettings::MODE, WaitlistMode::Everyone->value);
        $this->liftedEachWay(function (): Event {
            [$event, [$registration]] = $this->fullClass();
            $this->join($event, $this->visitor())->assertStatus(201);
            $this->cancelOne($registration);

            return $event;
        }, 'eventFull');
    }

    public function test_a_certification_the_course_requires_is_lifted(): void
    {
        $this->liftedEachWay(fn (): Event => $this->requiringClass(), 'certificationRequired');
    }

    public function test_a_refresher_is_lifted_for_a_person_who_does_not_hold_what_it_refreshes(): void
    {
        $this->liftedEachWay(fn (): Event => $this->refresherClass(), 'certificationRequired');
    }

    public function test_an_event_for_members_is_lifted_for_a_person_who_holds_no_membership(): void
    {
        $this->liftedEachWay(fn (): Event => $this->membersClass(seats: 3), 'audienceExcludes', members: false);
    }

    /**
     * Each of the three ways, on a class of its own made as the check needs: refused without a code, then
     * taken with one, its seat awaiting payment until it is paid, and confirmed once it is.
     *
     * @param  \Closure(): Event  $make  Makes the class.
     * @param  string  $refused  The code it is refused with without a walk-in code.
     * @param  ?\Closure(EventMeeting): CarbonImmutable  $when  The moment to travel to before registering, from its first meeting; null for now.
     * @param  bool  $members  Whether the people are members; false for people who hold no membership.
     */
    private function liftedEachWay(\Closure $make, string $refused, ?\Closure $when = null, bool $members = true): void
    {
        foreach (['saved method', 'another card', 'visitor'] as $way) {
            $event = $make();
            $teacher = $this->people->withSignIn();
            $this->teach($event, [$teacher]);
            if ($when !== null) {
                $first = $this->stored(EventMeeting::class)->where('event_id', $event->id)->orderBy('starts_at')->firstOrFail();
                $this->assertInstanceOf(EventMeeting::class, $first);
                $this->travelTo($when($first));
            }
            $code = $this->code($event, $teacher);
            $registration = match ($way) {
                'saved method' => $this->bySavedMethod($event, $code, $refused, $members ? $this->member() : $this->nonmemberWithCard()),
                'another card' => $this->byAnotherCard($event, $code, $refused, $members ? $this->member(null) : $this->signedInNonmember()),
                default => $this->byVisitor($event, $code, $refused),
            };
            $this->assertNotNull($registration->confirmed_at, "{$way}: confirmed once paid.");
            $this->assertSame('used', $this->statusOf($code), "{$way}: the code is used.");
            $this->travelBack();
        }
    }

    /**
     * A person registers with their saved method: refused without the code, awaiting payment with it, then
     * confirmed once the charge is paid.
     *
     * @param  Event  $event  The class.
     * @param  array{id: string, secret: string}  $code  The code.
     * @param  string  $refused  The code it is refused with without one.
     * @param  Person  $person  Who registers.
     */
    private function bySavedMethod(Event $event, array $code, string $refused, Person $person): Registration
    {
        $this->assertSame($refused, $this->registerWith($person, $event, null)->json('error.code'), 'saved method, without the code');
        $made = $this->registerWith($person, $event, $code);
        $this->answered($made, 201, 'saved method, with the code');
        $this->assertSame('awaitingPayment', $made->json('registrations.0.state'), 'Not confirmed before it is paid.');
        $registration = $this->stored(Registration::class)->where('public_id', (string) $made->json('registrations.0.id'))->sole();
        $this->assertSame($code['id'], $this->codeIdOf($registration), 'The registration names its code.');
        $this->assertSame('paying', $this->statusOf($code));
        $this->work();

        return $registration->refresh();
    }

    /**
     * A member signed in pays with another card: refused without the code, a purchase with it, then a
     * registration confirmed once it is paid.
     *
     * @param  Event  $event  The class.
     * @param  array{id: string, secret: string}  $code  The code.
     * @param  string  $refused  The code it is refused with without one.
     * @param  Person  $person  Who buys.
     */
    private function byAnotherCard(Event $event, array $code, string $refused, Person $person): Registration
    {
        $this->assertSame($refused, $this->buyWith($event, null, $person)->json('error.code'), 'another card, without the code');
        $opened = $this->buyWith($event, $code, $person);
        $this->answered($opened, 201, 'another card, with the code');
        $this->assertSame('paying', $this->statusOf($code));
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $person->id)->where('event_id', $event->id)->count(), 'Nobody is registered before it is paid.');

        return $this->paid($opened, $person);
    }

    /**
     * A visitor types who they are: refused without the code, a purchase with it, then a registration
     * confirmed once it is paid.
     *
     * @param  Event  $event  The class.
     * @param  array{id: string, secret: string}  $code  The code.
     * @param  string  $refused  The code it is refused with without one.
     */
    private function byVisitor(Event $event, array $code, string $refused): Registration
    {
        $this->assertSame($refused, $this->buyWith($event, null)->json('error.code'), 'visitor, without the code');
        $opened = $this->buyWith($event, $code);
        $this->answered($opened, 201, 'visitor, with the code');
        $this->assertSame('paying', $this->statusOf($code));

        return $this->paid($opened);
    }

    /**
     * A person signed in who holds no membership and has signed the agreement.
     */
    private function signedInNonmember(): Person
    {
        $person = $this->people->withSignIn();
        $this->signAgreement($person);

        return $person;
    }

    /**
     * The public id of the code a registration was made with, itself.
     *
     * @param  Registration  $registration  The registration.
     */
    private function codeIdOf(Registration $registration): ?string
    {
        $key = $registration->event_walk_in_code_id;

        return $key === null ? null : (string) $this->stored(EventWalkInCode::class)->whereKey($key)->value('public_id');
    }
}
