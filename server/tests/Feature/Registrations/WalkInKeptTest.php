<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Programs\Program;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Models\Registrations\WalkInCode;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\RateLimits\GuessesCountedOnce;

/**
 * What a walk-in code never lifts, and when it does not let a person in (docs/design.md EVT-40,
 * EVT-12, AGE-8, AGR-6, SEC-13). With a code, a canceled session, a draft, a private one and one not
 * registered for here are refused as ever, and so are the age line, a guardian's part, a date of birth,
 * a person registered already and a suspension, for each person of the party: a child whom the class takes
 * only with a guardian is refused alone and registered with the guardian. A guest with a code is malformed,
 * each way. A code that is wrong, of another event, run out, used, being paid for,
 * replaced, or whose maker no longer teaches the class or whose attendance is submitted, is one refusal in
 * the same words and status, and a wrong one is written as a refused credential and counted once, as a
 * failure of the operation's class: by address to buy a seat, by person to register. The bounds on the seats
 * of one address are not asked of a code.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class WalkInKeptTest extends WalkInsTestCase
{
    use GuessesCountedOnce;

    public function test_a_canceled_a_draft_a_private_event_and_one_not_registered_for_here_are_refused_with_a_code(): void
    {
        $canceled = $this->openClass();
        $code = $this->code($canceled);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($canceled, 'The room flooded.'));
        // Its maker no longer teaches a canceled session, so its code ends, as the code's own rule has it.
        $this->assertRefusedCode($this->registerWith($this->member(), $canceled, $code), 'a canceled event');
        $this->assertRefusedCode($this->buyWith($canceled, $code), 'a canceled event, bought with');

        foreach (['draft' => ['published_at' => null], 'private' => ['private' => true, 'published_at' => null]] as $what => $columns) {
            $session = $this->openClass();
            $code = $this->code($session);
            $this->byHand($session, $columns);
            $this->assertSame('unknownReference', $this->registerWith($this->member(), $session, $code)->json('error.code'), $what);
            $this->assertSame('permissionMissing', $this->buyWith($session, $code)->json('error.code'), $what);
        }

        $elsewhere = $this->openClass();
        $code = $this->code($elsewhere);
        $this->byHand($this->stored(Program::class)->whereKey($elsewhere->program_id)->sole(), ['registration' => SessionRegistration::None]);
        // Nobody teaches here a session not registered for here, so its code ends too.
        $this->assertRefusedCode($this->registerWith($this->member(), $elsewhere, $code), 'an event not registered for here');
        $this->assertRefusedCode($this->buyWith($elsewhere, $code), 'an event not registered for here, bought with');
        $this->assertSame(0, $this->stored(Registration::class)->whereIn('session_id', [$canceled->id, $elsewhere->id])->count(), 'Nobody is registered.');
    }

    public function test_the_age_line_a_guardians_part_and_a_date_of_birth_are_asked_with_a_code(): void
    {
        $closed = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::NotAtAll]], $this->at(5));
        ['guardian' => $parent, 'minor' => $teen] = $this->people->guardianAndMinor(15);
        $excluded = $this->callOperationFromRead('POST', '/api/v1/people/'.$teen->public_id.'/registrations', ['sessionId' => $closed->public_id, 'walkInCode' => $this->code($closed), 'expectedTotal' => ['amount' => 4000, 'currency' => self::CURRENCY]], [...$this->signedIn(person: $parent)[1], 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
        $this->assertSame('ageLineExcludes', $this->answered($excluded, 422, 'not open to the age')->json('error.code'));
        $this->assertSame('ageLineExcludes', $this->buyWith($closed, $this->code($closed), more: ['dateOfBirth' => now()->subYears(15)->format('Y-m-d')])->json('error.code'));

        $withGuardian = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::WithGuardian]], $this->at(5));
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $alone = $this->callOperationFromRead('POST', '/api/v1/people/'.$child->public_id.'/registrations', ['sessionId' => $withGuardian->public_id, 'walkInCode' => $this->code($withGuardian), 'expectedTotal' => ['amount' => 4000, 'currency' => self::CURRENCY]], [...$this->signedIn(person: $guardian)[1], 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
        $this->assertSame('guardianNeeded', $alone->json('error.code'), 'A child comes with a guardian, who comes in the same call.');
        $together = $this->callOperationFromRead('POST', '/api/v1/people/'.$guardian->public_id.'/registrations', ['sessionId' => $withGuardian->public_id, 'attendeeIds' => [$child->public_id], 'walkInCode' => $this->code($withGuardian), 'expectedTotal' => ['amount' => 0, 'currency' => self::CURRENCY]], [...$this->signedIn(person: $guardian)[1], 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
        $this->answered($together, 201, 'a child with the guardian, one code');
        $this->assertSame([$guardian->id, $child->id], array_map(static fn (Registration $registration): int => $registration->person_id, $this->stored(Registration::class)->where('session_id', $withGuardian->id)->orderBy('id')->get()->all()));

        $asksAge = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::WithGuardian]], $this->at(5));
        $typed = $this->buy($asksAge, $this->nonmember(['walkInCode' => $this->code($asksAge)]));
        $this->answered($typed, 400, 'a visitor with no date of birth');
        $this->assertSame('invalidArgument', $typed->json('error.code'));
        $this->assertArrayHasKey('dateOfBirth', (array) $typed->json('error.fields'));
    }

    public function test_a_person_registered_already_and_a_suspension_are_refused_with_a_code(): void
    {
        $session = $this->openClass(seats: 1);
        $member = $this->member();
        $this->registrations->registered($session, $member);
        $this->assertSame('alreadyRegistered', $this->registerWith($member, $session, $this->code($session))->json('error.code'));
        $this->assertSame('alreadyRegistered', $this->buyWith($session, $this->code($session), $member)->json('error.code'));

        $suspended = $this->member();
        $code = $this->code($session);
        $headers = [...$this->signedIn(person: $suspended)[1], 'Idempotency-Key' => 'register-'.$this->unknownId()->value];
        $this->app->make(SuspensionRepository::class)->suspend($suspended, 'For the test.', ActedBy::person($this->people->withSignIn()));
        $refused = $this->callOperationFromRead('POST', '/api/v1/people/'.$suspended->public_id.'/registrations', ['sessionId' => $session->public_id, 'walkInCode' => $code, 'expectedTotal' => ['amount' => 2500, 'currency' => self::CURRENCY]], $headers);
        $this->assertNotSame(201, $refused->getStatusCode(), 'A suspension is the permission function\'s, and a code does not lift it.');
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $suspended->id)->count());
        $this->assertSame('open', $this->statusOf($code));
    }

    public function test_a_guest_with_a_code_is_malformed_each_way(): void
    {
        $session = $this->openClass(seats: 5);
        $words = 'A walk-in code seats the person and the people registered with them, so no guest comes with it.';
        $registered = $this->registerWith($this->member(), $session, $this->code($session), ['guestCount' => 1]);
        $this->answered($registered, 400, 'a guest with a code, registered');
        $this->assertSame(['guestCount' => $words], self::withoutTags((array) $registered->json('error.fields')));

        $bought = $this->buyWith($session, $this->code($session), more: ['guestCount' => 1]);
        $this->answered($bought, 400, 'a guest with a code, bought');
        $this->assertSame(['guestCount' => $words], self::withoutTags((array) $bought->json('error.fields')));
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count());
        $this->assertSame(0, $this->stored(Purchase::class)->where('subject_reference', $session->public_id)->count());
    }

    public function test_every_cause_of_a_code_that_does_not_let_a_person_in_is_one_answer(): void
    {
        $session = $this->openClass(seats: 9, nonmember: 0, member: 0);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $code = $this->code($session, $teacher);
        $this->assertRefusedCode($this->registerWith($this->member(), $session, ['id' => $code['id'], 'secret' => 'NoSuchSecret0123456789']), 'a wrong secret');
        $this->assertRefusedCode($this->buyWith($session, ['id' => $this->unknownId()->value, 'secret' => $code['secret']]), 'an id that names no code');
        $other = $this->openClass();
        $this->assertRefusedCode($this->registerWith($this->member(), $other, $code), 'another event\'s code');

        $this->travelTo(CarbonImmutable::now()->addSeconds(601));
        $this->assertRefusedCode($this->registerWith($this->member(), $session, $code), 'a code run out');
        $this->assertRefusedCode($this->buyWith($session, $code), 'a code run out, bought with');
        $this->travelBack();

        $used = $this->code($session, $teacher);
        $this->registerWith($this->member(), $session, $used)->assertStatus(201);
        $this->assertRefusedCode($this->registerWith($this->member(), $session, $used), 'a code used');

        $priced = $this->openClass(seats: 9);
        $this->teach($priced, [$teacher]);
        $paying = $this->code($priced, $teacher);
        $this->buyWith($priced, $paying)->assertStatus(201);
        $this->assertRefusedCode($this->buyWith($priced, $paying), 'a code another person is paying with');
        $this->assertRefusedCode($this->registerWith($this->member(), $priced, $paying), 'a code another person is paying with, registered with');

        $replaced = $this->code($session, $teacher);
        $this->code($session, $teacher);
        $this->assertRefusedCode($this->registerWith($this->member(), $session, $replaced), 'a code its maker replaced');

        $takenOff = $this->code($session, $teacher);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$this->people->withSignIn()]));
        $this->assertRefusedCode($this->registerWith($this->member(), $session, $takenOff), 'a code whose maker no longer teaches the class');

        $started = $this->openClass(seats: 9, nonmember: 0, member: 0);
        $this->teach($started, [$teacher]);
        $this->travelTo(CarbonImmutable::instance($started->starts_at)->addMinutes(5));
        $submitted = $this->code($started, $teacher);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$started->public_id.'/submitAttendance', headers: $this->signedIn(person: $teacher)[1])->assertStatus(200);
        $this->assertRefusedCode($this->registerWith($this->member(), $started, $submitted), 'a class whose attendance is submitted');
        $this->travelBack();
    }

    public function test_a_wrong_code_to_buy_a_seat_is_written_once_and_counted_once_by_address(): void
    {
        $session = $this->openClass(seats: 9);
        $code = $this->code($session);
        $wrong = ['id' => $code['id'], 'secret' => 'NoSuchSecret0123456789'];
        $address = $this->countGuessesOf(RateLimitClass::PublicWriting);

        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->buyWith($session, $wrong),
            [422, 'walkInCodeRefused'],
            fn (): TestResponse => $this->buyWith($session, $code),
            201,
            'NoSuchSecret0123456789',
            fn (): int => $this->stored(Purchase::class)->where('subject_reference', $session->public_id)->count(),
        );
        $this->travelBack();
    }

    public function test_a_wrong_code_to_register_is_written_once_and_counted_once_by_person(): void
    {
        $session = $this->openClass(seats: 9);
        $code = $this->code($session);
        $wrong = ['id' => $code['id'], 'secret' => 'NoSuchSecret0123456789'];
        $member = $this->member();
        $address = $this->countGuessesOf(RateLimitClass::SignedInMember);

        // The amount is sent as typed: a read with the wrong secret would be a guess of its own.
        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->registerWith($member, $session, $wrong, ['expectedTotal' => ['amount' => 2500, 'currency' => self::CURRENCY]]),
            [422, 'walkInCodeRefused'],
            fn (): TestResponse => $this->registerWith($member, $session, $code),
            201,
            'NoSuchSecret0123456789',
            fn (): int => $this->stored(Registration::class)->where('session_id', $session->id)->count(),
            fn (): TestResponse => $this->registerWith($this->member(), $session, null),
        );
        $this->travelBack();
    }

    public function test_the_bounds_on_the_seats_of_one_address_are_not_asked_of_a_code(): void
    {
        $this->settings->set(RegistrationSettings::SEATS_HELD_PER_ADDRESS, 1);
        $this->settings->set(RegistrationSettings::FREE_SEATS_PER_ADDRESS, 1);
        $session = $this->openClass(seats: 9);
        $this->buyWith($session, null)->assertStatus(201);
        $this->assertSame('overLimit', $this->buyWith($session, null)->json('error.code'), 'One address holds one seat here without a code.');
        $this->buyWith($session, $this->code($session))->assertStatus(201);
        $this->buyWith($session, $this->code($session))->assertStatus(201);

        $free = $this->openClass(seats: 9, nonmember: 0, member: 0);
        $this->buyWith($free, null)->assertStatus(201);
        $this->assertSame('overLimit', $this->buyWith($free, null)->json('error.code'), 'One address is given one free seat here without a code.');
        $this->buyWith($free, $this->code($free))->assertStatus(201);
        $this->assertSame(3, $this->stored(Purchase::class)->where('subject_reference', $session->public_id)->count());
        $this->assertSame(2, $this->stored(WalkInCode::class)->where('session_id', $session->id)->count());
    }
}
