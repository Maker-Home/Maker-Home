<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\PersonAges;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionPurchase;
use App\Models\Sessions\Session;
use App\Services\Programs\Programs;
use App\Services\Registrations\SessionPurchaseNotices;
use App\Services\Sessions\SessionRepository;
use App\Support\Programs\NewProgram;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SeatsTaken;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionTimesInput;
use Database\Fixtures\SessionFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guests (docs/design.md R569, EVT-6): a session takes guests only where it is registered for here, and its
 * program has nothing to pay, asks no agreement and lets every age come alone, and a guest is then never billed. A guest
 * takes a seat and is counted, is not named and has no record: one registration with its guests, and a
 * cancel frees every seat. More than the session takes is refused, and so are more than the seats left,
 * the people and the guests together. A guest counts as a seat toward every bound on seats held from one
 * address.
 */
final class GuestsTest extends SessionPurchasesTestCase
{
    public function test_a_guest_limit_is_refused_on_a_session_whose_program_has_a_price_the_agreement_or_an_age_line_and_a_price_while_it_stands(): void
    {
        $book = $this->app->make(SessionRepository::class);

        foreach ([
            'pricingLevels.0.memberPrice' => $this->guestProgram(memberPrice: 500),
            'agreementsAsked' => $this->guestProgram(agreementsAsked: true),
            'whoCanCome.ageLines' => $this->guestProgram(ageLines: [['fromAge' => 0, 'line' => AgeLine::WithGuardian]]),
        ] as $field => $program) {
            $made = $book->create($program, $this->input(2), null, SessionFixture::inAreas(), $this->times());
            $this->assertInstanceOf(Refusal::class, $made, $field);
            $this->assertSame('guestsNotAllowed', $made->code->value);
            $this->assertArrayHasKey($field, $made->fields);
            $this->assertArrayHasKey('guestLimit', $made->fields);
        }
        $session = $this->guestSession(2);
        [, $programs] = $this->signedIn([Permission::EventsProgramEdit, Permission::EventsProgramView]);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$this->programOf($session)->public_id, ['pricingLevels' => [['memberPrice' => ['amount' => 500, 'currency' => $this->money(0)->currency], 'nonmemberPrice' => ['amount' => 500, 'currency' => $this->money(0)->currency]]]], $programs)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonPath('guestLimit', 0);
        $asked = $book->change($session, new SessionInput(['guestLimit'], guestLimit: 2));
        $this->assertInstanceOf(Refusal::class, $asked);
        $this->assertSame('guestsNotAllowed', $asked->code->value);
        $this->assertArrayHasKey('pricingLevels.0.memberPrice', $asked->fields);
    }

    public function test_the_operations_take_and_refuse_a_guest_limit_and_the_event_reads_it(): void
    {
        [, $as] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        [, $programs] = $this->signedIn([Permission::EventsProgramEdit, Permission::EventsProgramView]);
        $session = $this->guestSession(0);
        $program = '/api/v1/programs/'.$this->programOf($session)->public_id;

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['guestLimit' => 3], $as)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonPath('guestLimit', 3);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['guestLimit' => 9], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', $program, ['agreementsAsked' => true], $programs)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonPath('guestLimit', 0);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['note' => 'Bring a friend another time.'], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['guestLimit' => 3], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'guestsNotAllowed')->assertJsonPath('error.fields.agreementsAsked', 'Guests come only to an event that asks no agreements.');
        $this->callOperationFromRead('PATCH', $program, ['agreementsAsked' => false], $programs)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonPath('guestLimit', 3);
    }

    public function test_a_class_always_asks_agreements_and_takes_no_guests(): void
    {
        $program = $this->freeProgram();
        $made = $this->app->make(SessionRepository::class)->create($this->app->make(Programs::class)->find($program->public_id) ?? throw new \LogicException('The program is not found.'), new SessionInput(['guestLimit'], guestLimit: 2), null, SessionFixture::inAreas(), $this->times());

        $this->assertInstanceOf(Refusal::class, $made);
        $this->assertSame('guestsNotAllowed', $made->code->value);
        $this->assertArrayHasKey('agreementsAsked', $made->fields);
    }

    public function test_a_member_with_two_guests_takes_three_seats_on_one_registration_with_no_invoice_and_a_cancel_frees_three(): void
    {
        $session = $this->guestSession(2, seats: 5);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);

        $made = $this->register($member, $session, ['guestCount' => 2], $as)->assertStatus(201)->assertJsonPath('registrations.0.guestCount', 2);

        $this->assertSame(1, $this->stored(Registration::class)->where('session_id', $session->id)->count());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
        $this->assertSame([$session->id => 3], $this->app->make(SeatsTaken::class)->of([$session->id]));
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $this->signedIn([Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRosterView])[1])->assertJsonPath('items.0.guestCount', 2);
        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$made->json('registrations.0.id').'/cancel', [], $as)->assertStatus(200);
        $this->assertSame([$session->id => 0], $this->app->make(SeatsTaken::class)->of([$session->id]));
    }

    public function test_a_nonmember_with_two_guests_holds_three_seats_and_completing_registers_them_with_their_guests(): void
    {
        $session = $this->guestSession(2, seats: 5);

        $body = $this->nonmember(['guestCount' => 2]);
        $started = $this->buy($session, $body)->assertStatus(201)->assertJsonPath('purchase.quantity', 3);
        $this->assertSame([$session->id => 3], $this->app->make(SeatsTaken::class)->of([$session->id]), 'The hold takes three seats.');
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->json('purchase.id').'/complete', ['secret' => (string) $started->json('secret')], ['Idempotency-Key' => 'done-'.$this->unknownId()->value])->assertStatus(200);

        $purchase = $this->purchase((string) $started->json('purchase.id'));
        $registration = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();
        $this->assertSame(2, $registration->guest_count);
        $this->assertNull($purchase->invoice_id, 'No invoice.');
        $this->assertSame([$session->id => 3], $this->app->make(SeatsTaken::class)->of([$session->id]));
        $this->assertSame(1, $this->runConfirmations((string) $started->json('purchase.id')));
        $sent = $this->notifier->to(SessionPurchaseNotices::CONFIRMED, (string) $body['email']);
        $this->assertStringContainsString('you and 2 people you are bringing', implode(' ', $sent[0]->values()));
    }

    public function test_one_guest_too_many_is_refused_and_so_are_more_people_and_guests_than_the_seats_left(): void
    {
        $session = $this->guestSession(2, seats: 3);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);

        $this->register($member, $session, ['guestCount' => 3], $as)->assertStatus(422)->assertJsonPath('error.code', 'guestsNotAllowed')
            ->assertJsonPath('error.fields.guestCount', 'Each person may bring up to 2 guests to this event.');
        $this->buy($session, $this->nonmember(['guestCount' => 3]))->assertStatus(422)->assertJsonPath('error.code', 'guestsNotAllowed');
        $this->registrations->registered($session, $this->member());
        $this->register($member, $session, ['guestCount' => 2], $as)->assertStatus(409)->assertJsonPath('error.code', 'sessionFull');
        $this->register($member, $session, ['guestCount' => 1], $as)->assertStatus(201);
    }

    public function test_guests_of_a_buyer_who_does_not_attend_and_more_than_nine_seats_are_malformed(): void
    {
        $session = $this->guestSession(8, seats: 20);
        $today = $this->app->make(PersonAges::class)->today();
        $children = array_map(static fn (int $place): array => ['name' => 'Sample Child '.$place, 'dateOfBirth' => $today->modify('-10 years')->format('Y-m-d')], range(1, 2));

        $this->buy($session, $this->nonmember(['guestCount' => 1, 'attends' => false, 'dateOfBirth' => $today->modify('-40 years')->format('Y-m-d'), 'children' => $children]))
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.guestCount', 'Guests come with a buyer who attends.');
        $this->buy($session, $this->nonmember(['guestCount' => 8, 'dateOfBirth' => $today->modify('-40 years')->format('Y-m-d'), 'children' => $children]))
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->buy($session, $this->nonmember(['guestCount' => -1]))->assertStatus(400);
    }

    public function test_guests_count_as_seats_toward_the_seats_one_address_holds(): void
    {
        $session = $this->guestSession(8, seats: 20);
        $this->buy($session, $this->nonmember(['guestCount' => 8]))->assertStatus(201);

        $this->buy($session, $this->nonmember())->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame(9, (int) $this->stored(Purchase::class)->whereNull('canceled_at')->whereIn('id', $this->stored(SessionPurchase::class)->where('session_id', $session->id)->pluck('purchase_id'))->sum('quantity'));
    }

    public function test_one_address_is_given_one_registration_with_all_its_guests_where_that_is_more_than_the_free_seats(): void
    {
        $session = $this->guestSession(6, seats: 20);

        $this->buy($session, $this->nonmember(['guestCount' => 6]))->assertStatus(201);
        $this->buy($session, $this->nonmember())->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    /**
     * A free session for everyone that asks no agreement and takes guests, of a program of type event of its
     * own, published, ten days from now.
     *
     * @param  int  $guestLimit  How many guests one registration may bring.
     * @param  int  $seats  Its program's seats.
     */
    private function guestSession(int $guestLimit, int $seats = 10): Session
    {
        $book = $this->app->make(SessionRepository::class);
        $session = $book->create($this->guestProgram($seats), $this->input($guestLimit), null, SessionFixture::inAreas(), $this->times());
        $this->assertInstanceOf(Session::class, $session);
        $published = $book->publish($session);
        $this->assertInstanceOf(Session::class, $published);

        return $published;
    }

    /**
     * A free program of type event for everyone that asks no agreement, with some of its facts changed.
     *
     * @param  int  $seats  Its seats.
     * @param  int  $memberPrice  A member's price, in minor units.
     * @param  bool  $agreementsAsked  Whether its sessions ask the agreements of their place.
     * @param  list<array{fromAge: int, line: AgeLine}>  $ageLines  Its age lines.
     *
     * @throws \LogicException When the program made is not found.
     */
    private function guestProgram(int $seats = 10, int $memberPrice = 0, bool $agreementsAsked = false, array $ageLines = []): ProgramDetails
    {
        $programs = $this->app->make(Programs::class);
        $made = $programs->create(new NewProgram('Sample open night '.bin2hex(random_bytes(3)), '', [new PricingLevelInput(null, null, null, $this->money($memberPrice), $this->money(0), null, null)], null, $seats, $ageLines, ProgramType::EventProgram, ProgramAudience::Everyone, [$this->category->id], agreementsAsked: $agreementsAsked));
        $this->assertInstanceOf(Program::class, $made);

        return $programs->find($made->public_id) ?? throw new \LogicException('The program made is not found.');
    }

    /**
     * What a session of a guest program is sent: its guest limit alone.
     *
     * @param  int  $guestLimit  How many guests one registration may bring.
     */
    private function input(int $guestLimit): SessionInput
    {
        return new SessionInput(['guestLimit'], guestLimit: $guestLimit);
    }

    /**
     * The times of a session ten days from now, two hours long, in the ground's area.
     */
    private function times(): SessionTimesInput
    {
        $start = $this->at(10);

        return SessionFixture::timesIn($this->ground->area(), $start, $start->modify('+2 hours'));
    }

    /**
     * A free program for everyone.
     */
    private function freeProgram(): Program
    {
        $made = $this->app->make(Programs::class)->create(new NewProgram('Sample open program '.bin2hex(random_bytes(3)), 'Text.', [new PricingLevelInput(null, null, null, $this->money(0), $this->money(0), null, null)], 7200, 10, [], ProgramType::ClassProgram, ProgramAudience::Everyone, [$this->category->id]));
        $this->assertInstanceOf(Program::class, $made);

        return $made;
    }

    /**
     * Register a person for a session through the operation.
     *
     * @param  Person  $person  The person.
     * @param  Session  $session  The session.
     * @param  array<string, mixed>  $more  More of the body.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function register(Person $person, Session $session, array $more, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/registrations', ['sessionId' => $session->public_id, ...$more], [...$headers, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }
}
