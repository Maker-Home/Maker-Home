<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\EventWalkInCode;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Support\ActedBy;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\RateLimits\GuessesCountedOnce;

/**
 * What an event walk-in code never lifts, and when it does not let a person in (docs/design.md EVT-40,
 * EVT-12, AGE-8, AGR-6, SEC-13). With a code, a canceled event, a draft, a private one and one not
 * registered for here are refused as ever, and so are the age line, a guardian's part, a date of birth,
 * the waiver not set up, a person registered already and a suspension. A code seats one person: a child or
 * a guest with it is malformed. A code that is wrong, of another event, run out, used, being paid for,
 * replaced, or whose maker no longer teaches the class or whose attendance is submitted, is one refusal in
 * the same words and status, and a wrong one is written as a refused credential and counted once, as a
 * failure of the operation's class: by address to buy a seat, by person to register. The bounds on the seats
 * of one address are not asked of a code.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class EventWalkInKeptTest extends EventWalkInsTestCase
{
    use GuessesCountedOnce;

    public function test_a_canceled_a_draft_a_private_event_and_one_not_registered_for_here_are_refused_with_a_code(): void
    {
        $canceled = $this->openClass();
        $code = $this->code($canceled);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($canceled, 'The room flooded.'));
        // Its maker no longer teaches a canceled event, so its code ends, as the code's own rule has it.
        $this->assertRefusedCode($this->registerWith($this->member(), $canceled, $code), 'a canceled event');
        $this->assertRefusedCode($this->buyWith($canceled, $code), 'a canceled event, bought with');

        foreach (['draft' => ['published_at' => null], 'private' => ['private' => true, 'published_at' => null]] as $what => $columns) {
            $event = $this->openClass();
            $code = $this->code($event);
            $this->byHand($event, $columns);
            $this->assertSame('unknownReference', $this->registerWith($this->member(), $event, $code)->json('error.code'), $what);
            $this->assertSame('notFound', $this->buyWith($event, $code)->json('error.code'), $what);
        }

        $elsewhere = $this->openClass();
        $code = $this->code($elsewhere);
        $this->byHand($elsewhere, ['registration' => EventRegistration::None]);
        // Nobody teaches here an event not registered for here, so its code ends too.
        $this->assertRefusedCode($this->registerWith($this->member(), $elsewhere, $code), 'an event not registered for here');
        $this->assertRefusedCode($this->buyWith($elsewhere, $code), 'an event not registered for here, bought with');
        $this->assertSame(0, $this->stored(Registration::class)->whereIn('event_id', [$canceled->id, $elsewhere->id])->count(), 'Nobody is registered.');
    }

    public function test_the_age_line_a_guardians_part_and_a_date_of_birth_are_asked_with_a_code(): void
    {
        $closed = $this->eventWithAgeLines([['fromAge' => 0, 'line' => AgeLine::NotAtAll]], $this->at(5));
        ['guardian' => $parent, 'minor' => $teen] = $this->people->guardianAndMinor(15);
        $excluded = $this->callOperationFromRead('POST', '/api/v1/people/'.$teen->public_id.'/eventRegistrations', ['eventId' => $closed->public_id, 'walkInCode' => $this->code($closed), 'expectedTotal' => ['amount' => 4000, 'currency' => self::CURRENCY]], [...$this->signedIn(person: $parent)[1], 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
        $this->assertSame('ageLineExcludes', $this->answered($excluded, 422, 'not open to the age')->json('error.code'));
        $this->assertSame('ageLineExcludes', $this->buyWith($closed, $this->code($closed), more: ['dateOfBirth' => now()->subYears(15)->format('Y-m-d')])->json('error.code'));

        $withGuardian = $this->eventWithAgeLines([['fromAge' => 0, 'line' => AgeLine::WithGuardian]], $this->at(5));
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $alone = $this->callOperationFromRead('POST', '/api/v1/people/'.$child->public_id.'/eventRegistrations', ['eventId' => $withGuardian->public_id, 'walkInCode' => $this->code($withGuardian), 'expectedTotal' => ['amount' => 4000, 'currency' => self::CURRENCY]], [...$this->signedIn(person: $guardian)[1], 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
        $this->assertSame('guardianNeeded', $alone->json('error.code'), 'A child comes with a guardian, who comes in the same call, which a code does not take.');

        $asksAge = $this->eventWithAgeLines([['fromAge' => 0, 'line' => AgeLine::WithGuardian]], $this->at(5));
        $typed = $this->buy($asksAge, $this->nonmember(['walkInCode' => $this->code($asksAge)]));
        $this->answered($typed, 400, 'a visitor with no date of birth');
        $this->assertSame('malformed', $typed->json('error.code'));
        $this->assertArrayHasKey('dateOfBirth', (array) $typed->json('error.fields'));
    }

    public function test_the_waiver_not_set_up_a_person_registered_already_and_a_suspension_are_refused_with_a_code(): void
    {
        $asksWaiver = $this->membersClass();
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, '');
        $this->assertSame('agreementNeeded', $this->registerWith($this->member(), $asksWaiver, $this->code($asksWaiver))->json('error.code'));
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, $this->waiver->public_id);

        $event = $this->openClass(seats: 1);
        $member = $this->member();
        $this->registrations->registered($event, $member);
        $this->assertSame('alreadyRegistered', $this->registerWith($member, $event, $this->code($event))->json('error.code'));
        $this->assertSame('alreadyRegistered', $this->buyWith($event, $this->code($event), $member)->json('error.code'));

        $suspended = $this->member();
        $code = $this->code($event);
        $headers = [...$this->signedIn(person: $suspended)[1], 'Idempotency-Key' => 'register-'.$this->unknownId()->value];
        $this->app->make(Suspensions::class)->suspend($suspended, 'For the test.', ActedBy::person($this->people->withSignIn()));
        $refused = $this->callOperationFromRead('POST', '/api/v1/people/'.$suspended->public_id.'/eventRegistrations', ['eventId' => $event->public_id, 'walkInCode' => $code, 'expectedTotal' => ['amount' => 2500, 'currency' => self::CURRENCY]], $headers);
        $this->assertNotSame(201, $refused->getStatusCode(), 'A suspension is the permission function\'s, and a code does not lift it.');
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $suspended->id)->count());
        $this->assertSame('open', $this->statusOf($code));
    }

    public function test_a_code_seats_one_person_so_a_child_or_a_guest_with_it_is_malformed(): void
    {
        $event = $this->openClass(seats: 5);
        $member = $this->member();
        $guest = $this->registerWith($member, $event, $this->code($event), ['guestCount' => 1]);
        $this->answered($guest, 400, 'a guest with a code');
        $this->assertSame(['guestCount'], array_keys((array) $guest->json('error.fields')));

        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->signWaiver($guardian);
        $withChild = $this->buy($event, ['childIds' => [$child->public_id], 'walkInCode' => $this->code($event)], $this->signedIn(person: $guardian)[1]);
        $this->answered($withChild, 400, 'a child with a code');
        $this->assertSame(['childIds'], array_keys((array) $withChild->json('error.fields')));

        $typedChild = $this->buyWith($event, $this->code($event), more: ['children' => [['name' => 'Sample Child', 'dateOfBirth' => now()->subYears(10)->format('Y-m-d')]]]);
        $this->answered($typedChild, 400, 'a typed child with a code');
        $this->assertSame(['children'], array_keys((array) $typedChild->json('error.fields')));

        $notAttending = $this->buyWith($event, $this->code($event), more: ['attends' => false, 'children' => [['name' => 'Sample Child', 'dateOfBirth' => now()->subYears(10)->format('Y-m-d')]]]);
        $this->answered($notAttending, 400, 'a buyer who does not attend');
        $this->assertSame(0, $this->stored(Registration::class)->where('event_id', $event->id)->count());
    }

    public function test_every_cause_of_a_code_that_does_not_let_a_person_in_is_one_answer(): void
    {
        $event = $this->openClass(seats: 9, nonmember: 0, member: 0);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $code = $this->code($event, $teacher);
        $this->assertRefusedCode($this->registerWith($this->member(), $event, ['id' => $code['id'], 'secret' => 'NoSuchSecret0123456789']), 'a wrong secret');
        $this->assertRefusedCode($this->buyWith($event, ['id' => $this->unknownId()->value, 'secret' => $code['secret']]), 'an id that names no code');
        $other = $this->openClass();
        $this->assertRefusedCode($this->registerWith($this->member(), $other, $code), 'another event\'s code');

        $this->travelTo(CarbonImmutable::now()->addSeconds(601));
        $this->assertRefusedCode($this->registerWith($this->member(), $event, $code), 'a code run out');
        $this->assertRefusedCode($this->buyWith($event, $code), 'a code run out, bought with');
        $this->travelBack();

        $used = $this->code($event, $teacher);
        $this->registerWith($this->member(), $event, $used)->assertStatus(201);
        $this->assertRefusedCode($this->registerWith($this->member(), $event, $used), 'a code used');

        $priced = $this->openClass(seats: 9);
        $this->teach($priced, [$teacher]);
        $paying = $this->code($priced, $teacher);
        $this->buyWith($priced, $paying)->assertStatus(201);
        $this->assertRefusedCode($this->buyWith($priced, $paying), 'a code another person is paying with');
        $this->assertRefusedCode($this->registerWith($this->member(), $priced, $paying), 'a code another person is paying with, registered with');

        $replaced = $this->code($event, $teacher);
        $this->code($event, $teacher);
        $this->assertRefusedCode($this->registerWith($this->member(), $event, $replaced), 'a code its maker replaced');

        $takenOff = $this->code($event, $teacher);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, [$this->people->withSignIn()]));
        $this->assertRefusedCode($this->registerWith($this->member(), $event, $takenOff), 'a code whose maker no longer teaches the class');

        $started = $this->openClass(seats: 9, nonmember: 0, member: 0);
        $this->teach($started, [$teacher]);
        $first = $this->stored(EventMeeting::class)->where('event_id', $started->id)->firstOrFail();
        $this->assertInstanceOf(EventMeeting::class, $first);
        $this->travelTo(CarbonImmutable::instance($first->starts_at)->addMinutes(5));
        $submitted = $this->code($started, $teacher);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$started->public_id.'/attendanceSubmission', headers: $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $this->assertRefusedCode($this->registerWith($this->member(), $started, $submitted), 'a class whose attendance is submitted');
        $this->travelBack();
    }

    public function test_a_wrong_code_to_buy_a_seat_is_written_once_and_counted_once_by_address(): void
    {
        $event = $this->openClass(seats: 9);
        $code = $this->code($event);
        $wrong = ['id' => $code['id'], 'secret' => 'NoSuchSecret0123456789'];
        $address = $this->countGuessesOf(RateLimitClass::PublicWriting);

        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->buyWith($event, $wrong),
            [422, 'walkInCodeRefused'],
            fn (): TestResponse => $this->buyWith($event, $code),
            201,
            'NoSuchSecret0123456789',
            fn (): int => $this->stored(Purchase::class)->where('subject_reference', $event->public_id)->count(),
        );
        $this->travelBack();
    }

    public function test_a_wrong_code_to_register_is_written_once_and_counted_once_by_person(): void
    {
        $event = $this->openClass(seats: 9);
        $code = $this->code($event);
        $wrong = ['id' => $code['id'], 'secret' => 'NoSuchSecret0123456789'];
        $member = $this->member();
        $address = $this->countGuessesOf(RateLimitClass::SignedInMember);

        // The amount is sent as typed: a read with the wrong secret would be a guess of its own.
        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->registerWith($member, $event, $wrong, ['expectedTotal' => ['amount' => 2500, 'currency' => self::CURRENCY]]),
            [422, 'walkInCodeRefused'],
            fn (): TestResponse => $this->registerWith($member, $event, $code),
            201,
            'NoSuchSecret0123456789',
            fn (): int => $this->stored(Registration::class)->where('event_id', $event->id)->count(),
            fn (): TestResponse => $this->registerWith($this->member(), $event, null),
        );
        $this->travelBack();
    }

    public function test_the_bounds_on_the_seats_of_one_address_are_not_asked_of_a_code(): void
    {
        $this->settings->set(RegistrationSettings::SEATS_HELD_PER_ADDRESS, 1);
        $this->settings->set(RegistrationSettings::FREE_SEATS_PER_ADDRESS, 1);
        $event = $this->openClass(seats: 9);
        $this->buyWith($event, null)->assertStatus(201);
        $this->assertSame('overLimit', $this->buyWith($event, null)->json('error.code'), 'One address holds one seat here without a code.');
        $this->buyWith($event, $this->code($event))->assertStatus(201);
        $this->buyWith($event, $this->code($event))->assertStatus(201);

        $free = $this->openClass(seats: 9, nonmember: 0, member: 0);
        $this->buyWith($free, null)->assertStatus(201);
        $this->assertSame('overLimit', $this->buyWith($free, null)->json('error.code'), 'One address is given one free seat here without a code.');
        $this->buyWith($free, $this->code($free))->assertStatus(201);
        $this->assertSame(3, $this->stored(Purchase::class)->where('subject_reference', $event->public_id)->count());
        $this->assertSame(2, $this->stored(EventWalkInCode::class)->where('event_id', $event->id)->count());
    }
}
