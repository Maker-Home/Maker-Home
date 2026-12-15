<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Access\AccessRegistrations;
use App\Enums\Sessions\RegistrationState;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionPass;
use App\Models\Sessions\Session;
use App\Services\Registrations\Registrations;
use App\Services\Registrations\SessionPasses;
use App\Services\Sessions\SessionRepository;
use App\Support\Access\RegistrationAccess;
use App\Support\Refusal;
use App\Support\Sessions\SessionAccess;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\RegistrationFixture;
use Illuminate\Support\Facades\DB;

/**
 * What the access part reads of registrations (docs/design.md EVT-4, EVT-33 to EVT-37, P6): a pass's
 * registration with its session's access and times; an address proven by the press, or by a purchase a
 * person signed in started, and never by an admin's act; a person's confirmed registrations whose widest window could hold a moment, with the
 * edges of that bound, and none canceled or of a canceled session; a replaced pass that is nobody's; and the
 * passes of an event with the registration of each.
 */
final class RegistrationAccessReaderTest extends SessionPurchasesTestCase
{
    public function test_a_bought_seats_pass_reads_its_registration_with_its_address_unproven_until_the_press(): void
    {
        [$session, $registration] = $this->bought();
        $access = new SessionAccess([], [], 600, 1200, false);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->setAccess($session, $access));
        $pass = $this->stored(SessionPass::class)->where('registration_id', $registration->id)->sole();
        $this->assertInstanceOf(SessionPass::class, $pass);
        $reader = $this->app->make(AccessRegistrations::class);

        $read = $reader->findBySessionPass($pass->id);

        $this->assertNotNull($read);
        $this->assertSame([$registration->id, RegistrationState::Confirmed, false, false], [$read->registrationKey, $read->state, $read->sessionCanceled, $read->addressProven]);
        $this->assertTrue($read->access->sameAs($access));
        $this->assertEquals($this->at(10), $read->span->start);
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(Registrations::class)->markAddressConfirmed($registration)));
        $this->assertTrue($reader->findBySessionPass($pass->id)?->addressProven, 'The press proves it.');
        $this->assertNull($reader->findBySessionPass(0));

        $this->assertSame([$pass->id], $reader->listSessionPassKeys($session->id));
        $this->assertEquals([$pass->id => $registration->publicId()], $reader->getRegistrationIdsBySessionPass([$pass->id, 0]));
        $this->assertSame($registration->id, $this->app->make(SessionPasses::class)->registrationOf($pass->id)?->id);
    }

    public function test_a_seat_a_signed_in_person_bought_has_its_address_proven_and_one_bought_signed_out_has_not(): void
    {
        $session = $this->openClass(seats: 5, nonmember: 0, member: 0);
        $person = $this->app->make(PersonFixture::class)->person();
        [, $as] = $this->signedIn(person: $person);
        $started = $this->buy($session, [], $as)->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$id.'/complete', ['secret' => (string) $started->json('secret')], [...$as, 'Idempotency-Key' => 'complete-'.$this->unknownId()->value])->assertStatus(200);
        $signedIn = $this->stored(Registration::class)->where('purchase_id', $this->purchase($id)->id)->sole();
        $this->assertInstanceOf(Registration::class, $signedIn);
        [, $signedOut] = $this->bought();
        $reader = $this->app->make(AccessRegistrations::class);

        $this->assertNull($signedIn->address_confirmed_at, 'No button was pressed.');
        $this->assertTrue($reader->listConfirmed($person, $this->at(10))[0]->addressProven ?? false, 'Signed in when they bought it.');
        $signedOutPerson = $this->stored(Person::class)->whereKey($signedOut->person_id)->sole();
        $this->assertInstanceOf(Person::class, $signedOutPerson);
        $this->assertFalse($reader->listConfirmed($signedOutPerson, $this->at(10))[0]->addressProven ?? true, 'Bought signed out, before the press.');
    }

    public function test_a_seat_a_person_or_their_guardian_registered_signed_in_has_its_address_proven_and_an_admins_has_not(): void
    {
        $session = $this->openClass(seats: 5, nonmember: 0, member: 0);
        $people = $this->app->make(PersonFixture::class);
        $person = $people->person();
        [, $as] = $this->signedIn(person: $person);
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/registrations', ['sessionId' => $session->public_id], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])->assertStatus(201);
        $own = $this->stored(Registration::class)->where('person_id', $person->id)->sole();
        $this->assertInstanceOf(Registration::class, $own);
        $guardian = $people->person();
        $child = $people->person();
        $this->app->make(RegistrationFixture::class)->registered($this->openClass(seats: 5, nonmember: 0, member: 0), $child, registrar: $guardian);
        $other = $people->person();
        $this->app->make(RegistrationFixture::class)->byAdmin($session, $other, $people->person());
        $reader = $this->app->make(AccessRegistrations::class);

        $this->assertSame([null, null, null], [$own->purchase_id, $own->reason, $own->address_confirmed_at], 'Registered by the operation the Register button calls, with no button pressed.');
        $this->assertTrue($reader->listConfirmed($person, $this->at(10))[0]->addressProven ?? false, 'Their own, signed in.');
        $this->assertTrue($reader->listConfirmed($child, $this->at(10))[0]->addressProven ?? false, 'A child their guardian registered.');
        $this->assertFalse($reader->listConfirmed($other, $this->at(10))[0]->addressProven ?? true, 'One an admin made, before the press.');
    }

    public function test_a_replaced_pass_is_nobodys_and_a_working_one_is_its_registrations_person(): void
    {
        [, $registration] = $this->bought();
        $passes = $this->app->make(SessionPasses::class);
        $text = $passes->reissue($registration, $passes->lastWorking($registration) ?? 0);
        $person = $this->stored(Person::class)->whereKey($registration->person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);

        $holder = $passes->holderOf($text->text());

        $this->assertNotNull($holder);
        $this->assertSame($person->public_id, $holder['personId']->value);
        $this->assertNull($passes->holderOf('mhp_'.str_repeat('0', 43)));
        $replaced = $this->stored(SessionPass::class)->where('registration_id', $registration->id)->whereNotNull('replaced_at')->sole();
        $this->assertInstanceOf(SessionPass::class, $replaced);
        $this->assertSame($registration->id, $passes->registrationOf($replaced->id)?->id, 'A replaced pass still names its registration, for the roster.');
    }

    public function test_a_persons_registrations_near_a_moment_are_bounded_by_the_widest_window_and_leave_out_the_canceled(): void
    {
        $people = $this->app->make(PersonFixture::class);
        $fixture = $this->app->make(RegistrationFixture::class);
        $person = $people->person();
        $held = $fixture->byAdmin($this->openClass(seats: 5, nonmember: 0, member: 0), $person, $people->person());
        $canceled = $fixture->byAdmin($this->openClass(seats: 5, nonmember: 0, member: 0), $person, $people->person());
        $fixture->canceled($canceled, $person);
        $offSession = $this->openClass(seats: 5, nonmember: 0, member: 0);
        $fixture->byAdmin($offSession, $person, $people->person());
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->cancel($offSession, 'Called off'));
        $reader = $this->app->make(AccessRegistrations::class);
        $start = $this->at(10);
        $end = $start->modify('+2 hours');
        $most = SessionAccess::MOST_WINDOW_SECONDS;

        $keys = static fn (array $found): array => array_map(static fn (RegistrationAccess $registration): int => $registration->registrationKey, $found);
        $this->assertSame([$held->id], $keys($reader->listConfirmed($person, $start)));
        $this->assertFalse($reader->listConfirmed($person, $start)[0]->addressProven, 'A registration an admin made proves nothing of the address.');
        $this->assertSame([$held->id], $keys($reader->listConfirmed($person, $start->modify("-{$most} seconds"))));
        $this->assertSame([], $keys($reader->listConfirmed($person, $start->modify('-'.($most + 1).' seconds'))));
        $this->assertSame([$held->id], $keys($reader->listConfirmed($person, $end->modify("+{$most} seconds"))));
        $this->assertSame([], $keys($reader->listConfirmed($person, $end->modify('+'.($most + 1).' seconds'))));
        $this->assertSame([], $keys($reader->listConfirmed($people->person(), $start)), 'Nobody else\'s.');
    }

    /**
     * One seat bought by a nonmember nobody signed in, for a free class for anyone, completed and its
     * confirmation sent, which issues its pass.
     *
     * @return array{0: Session, 1: Registration}
     */
    private function bought(): array
    {
        $session = $this->openClass(seats: 5, nonmember: 0, member: 0);
        $started = $this->buy($session, $this->nonmember())->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$id.'/complete', ['secret' => (string) $started->json('secret')], ['Idempotency-Key' => 'complete-'.$this->unknownId()->value])->assertStatus(200);
        $this->assertSame(1, $this->runConfirmations($id));
        $registration = $this->stored(Registration::class)->where('purchase_id', $this->purchase($id)->id)->sole();
        $this->assertInstanceOf(Registration::class, $registration);

        return [$session, $registration];
    }
}
