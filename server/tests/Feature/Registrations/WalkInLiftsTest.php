<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Sessions\WaitlistMode;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\WalkInCode;
use App\Models\Sessions\Session;
use App\Support\Sessions\WaitlistSettings;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;

/**
 * What a walk-in code lifts (docs/design.md EVT-40, EVT-3, EVT-4, EVT-12, CERT-5): registration that
 * has closed, a session that has started or ended until its attendance is submitted, a full session, a seat
 * open for the waiting list alone, a certification the program requires or its refresher asks, and a session for members. Each is
 * refused without the code and taken with it, three ways: a member with a saved method, a member who pays
 * with another card, and a visitor. Each seat taken with a code is confirmed only once it is paid.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class WalkInLiftsTest extends WalkInsTestCase
{
    public function test_a_class_whose_registration_has_closed_because_it_started_is_lifted(): void
    {
        $this->liftedEachWay(fn (): Session => $this->openClass(seats: 5), 'registrationClosed', static fn (Session $first): CarbonImmutable => CarbonImmutable::instance($first->starts_at)->addMinutes(5));
    }

    public function test_a_class_that_has_ended_is_lifted_until_its_attendance_is_submitted(): void
    {
        $this->liftedEachWay(fn (): Session => $this->openClass(seats: 5), 'sessionEnded', static fn (Session $first): CarbonImmutable => CarbonImmutable::instance($first->ends_at)->addMinutes(5));
    }

    public function test_a_full_class_is_lifted_for_the_one_seat(): void
    {
        $this->liftedEachWay(function (): Session {
            $session = $this->openClass(seats: 1);
            $this->registrations->registered($session, $this->member());
            $this->work();

            return $session;
        }, 'sessionFull');
    }

    public function test_a_seat_open_for_the_waiting_list_alone_is_lifted(): void
    {
        $this->settings->set(WaitlistSettings::MODE, WaitlistMode::Everyone->value);
        $this->liftedEachWay(function (): Session {
            [$session, [$registration]] = $this->fullClass();
            $this->join($session, $this->visitor())->assertStatus(201);
            $this->cancelOne($registration);

            return $session;
        }, 'sessionFull');
    }

    public function test_a_certification_the_program_requires_is_lifted(): void
    {
        $this->liftedEachWay(fn (): Session => $this->requiringClass(), 'certificationRequired');
    }

    public function test_a_refresher_is_lifted_for_a_person_who_does_not_hold_what_it_refreshes(): void
    {
        $this->liftedEachWay(fn (): Session => $this->refresherClass(), 'certificationRequired');
    }

    public function test_an_event_for_members_is_lifted_for_a_person_who_holds_no_membership(): void
    {
        $this->liftedEachWay(fn (): Session => $this->membersClass(seats: 3), 'audienceExcludes', members: false);
    }

    /**
     * Each of the three ways, on a class of its own made as the check needs: refused without a code, then
     * taken with one, its seat awaiting payment until it is paid, and confirmed once it is.
     *
     * @param  \Closure(): Session  $make  Makes the class.
     * @param  string  $refused  The code it is refused with without a walk-in code.
     * @param  ?\Closure(Session): CarbonImmutable  $when  The moment to travel to before registering, from the class; null for now.
     * @param  bool  $members  Whether the people are members; false for people who hold no membership.
     */
    private function liftedEachWay(\Closure $make, string $refused, ?\Closure $when = null, bool $members = true): void
    {
        foreach (['saved method', 'another card', 'visitor'] as $way) {
            $session = $make();
            $teacher = $this->people->withSignIn();
            $this->teach($session, [$teacher]);
            if ($when !== null) {
                $this->travelTo($when($session));
            }
            $code = $this->code($session, $teacher);
            $registration = match ($way) {
                'saved method' => $this->bySavedMethod($session, $code, $refused, $members ? $this->member() : $this->nonmemberWithCard()),
                'another card' => $this->byAnotherCard($session, $code, $refused, $members ? $this->member(null) : $this->signedInNonmember()),
                default => $this->byVisitor($session, $code, $refused),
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
     * @param  Session  $session  The class.
     * @param  array{id: string, secret: string}  $code  The code.
     * @param  string  $refused  The code it is refused with without one.
     * @param  Person  $person  Who registers.
     */
    private function bySavedMethod(Session $session, array $code, string $refused, Person $person): Registration
    {
        $this->assertSame($refused, $this->registerWith($person, $session, null)->json('error.code'), 'saved method, without the code');
        $made = $this->registerWith($person, $session, $code);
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
     * @param  Session  $session  The class.
     * @param  array{id: string, secret: string}  $code  The code.
     * @param  string  $refused  The code it is refused with without one.
     * @param  Person  $person  Who buys.
     */
    private function byAnotherCard(Session $session, array $code, string $refused, Person $person): Registration
    {
        $this->assertSame($refused, $this->buyWith($session, null, $person)->json('error.code'), 'another card, without the code');
        $opened = $this->buyWith($session, $code, $person);
        $this->answered($opened, 201, 'another card, with the code');
        $this->assertSame('paying', $this->statusOf($code));
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $person->id)->where('session_id', $session->id)->count(), 'Nobody is registered before it is paid.');

        return $this->paid($opened, $person);
    }

    /**
     * A visitor types who they are: refused without the code, a purchase with it, then a registration
     * confirmed once it is paid.
     *
     * @param  Session  $session  The class.
     * @param  array{id: string, secret: string}  $code  The code.
     * @param  string  $refused  The code it is refused with without one.
     */
    private function byVisitor(Session $session, array $code, string $refused): Registration
    {
        $this->assertSame($refused, $this->buyWith($session, null)->json('error.code'), 'visitor, without the code');
        $opened = $this->buyWith($session, $code);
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
        $key = $registration->walk_in_code_id;

        return $key === null ? null : (string) $this->stored(WalkInCode::class)->whereKey($key)->value('public_id');
    }
}
