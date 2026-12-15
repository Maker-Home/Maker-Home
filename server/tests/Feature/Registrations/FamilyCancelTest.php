<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\HouseholdRepository;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Ledger\LedgerReader;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * The cancel of a seat that one adult of a household registered and paid for another (docs/design.md
 * EVT-3, EVT-7, PRM-15, CERT-5): whoever registered it reaches that registration alone, so a cancel with
 * `cancelLinked` leaves exactly as it stands a later registration its person made themselves; the person's
 * own cancel of a chain whose seats two people paid takes the ledger's locks in the one order; and
 * whoever registered and paid a seat keeps its cancel after the person's place in the household ends.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class FamilyCancelTest extends OnItsWayTestCase
{
    public function test_whoever_registered_a_seat_cancels_it_alone_and_a_later_registration_its_person_made_stands(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->family();
        [$first, $later] = $this->chain($payer, $adult);

        $direct = $this->cancelAs($later, $payer);
        $this->assertSame(403, $direct->getStatusCode(), 'The payer did not register the later one.');
        $canceled = $this->cancelAs($first, $payer, ['cancelLinked' => true]);

        $this->assertSame(200, $canceled->getStatusCode(), (string) $canceled->getContent());
        $this->assertNotNull($first->refresh()->canceled_at);
        $this->assertNull($later->refresh()->canceled_at, 'The registration the person made stands.');
        $this->assertSame([$first->public_id], array_column((array) $canceled->json('canceled'), 'registrationId'), 'The answer names the one canceled.');
        $this->assertSame('Canceled by the person who registered them.', $first->cancel_reason);
    }

    public function test_the_persons_own_cancel_of_a_chain_two_people_paid_cancels_both_and_takes_the_locks_in_order(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->family();
        [$first, $later] = $this->chain($payer, $adult);

        $canceled = $this->cancelAs($first, $adult, ['cancelLinked' => true]);

        $this->assertSame(200, $canceled->getStatusCode(), (string) $canceled->getContent());
        $this->assertNotNull($first->refresh()->canceled_at);
        $this->assertNotNull($later->refresh()->canceled_at, 'The person\'s own cancel takes the chain.');
        $paidBack = [];
        foreach ([$first, $later] as $one) {
            $refund = $this->stored(RefundOrder::class)->whereKey($one->refund_order_id)->sole();
            $this->assertInstanceOf(RefundOrder::class, $refund);
            $paidBack[] = $refund->person_id;
        }
        $this->assertSame([$payer->id, $adult->id], $paidBack, 'Each seat\'s money goes back to whoever paid it.');
    }

    public function test_whoever_registered_a_seat_keeps_its_read_and_cancel_once_the_persons_place_ends(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->family();
        $session = $this->classOf($this->program(2500), 3);
        $this->assertSame(201, $this->registerFor($payer, $adult, $session)->getStatusCode());
        $this->work();
        $registration = $this->registrationOf($session, $adult);
        $this->assertTrue($this->app->make(HouseholdRepository::class)->remove($household, $adult));

        $read = $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $this->signedIn(person: $payer)[1]);
        $this->assertSame(200, $read->getStatusCode(), 'Whoever registered and paid it reads it. '.$read->getContent());
        $canceled = $this->cancelAs($registration, $payer);

        $this->assertSame(200, $canceled->getStatusCode(), (string) $canceled->getContent());
        $this->assertNotNull($registration->refresh()->canceled_at);
    }

    public function test_whoever_reads_a_seat_only_as_its_registrar_is_not_given_the_persons_own_later_registrations(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->family();
        [$first, $later] = $this->chain($payer, $adult);
        $linked = fn (Person $by): array => array_column((array) $this->callOperation('GET', '/api/v1/registrations/'.$first->public_id, headers: $this->signedIn(person: $by)[1])->assertStatus(200)->json('linked'), 'id');

        $this->assertSame([$later->public_id], $linked($payer), 'An adult of the household reads the chain.');
        $this->assertTrue($this->app->make(HouseholdRepository::class)->remove($household, $adult));

        $this->assertSame([], $linked($payer), 'Whoever only registered it reads that registration alone.');
        $this->assertSame([$later->public_id], $linked($adult), 'The person reads their own chain.');
    }

    /**
     * A chain of two seats: the payer registers and pays the adult's seat at a class that gives a
     * certification, and the adult registers and pays their own at a later session that requires it.
     *
     * @param  Person  $payer  Who registers the first.
     * @param  Person  $adult  Whose both are.
     * @return array{0: Registration, 1: Registration} The first and the later.
     */
    private function chain(Person $payer, Person $adult): array
    {
        $program = $this->program(2500);
        $safety = $this->grants($program);
        $firstSession = $this->classOf($program, 3);
        $laterSession = $this->classOf($this->program(2000, $safety), 10);
        $this->assertSame(201, $this->registerFor($payer, $adult, $firstSession)->getStatusCode());
        $this->work();
        $this->assertSame(201, $this->registerFor($adult, $adult, $laterSession)->getStatusCode());
        $this->work();
        $later = $this->registrationOf($laterSession, $adult);
        $this->assertSame($adult->id, $later->registered_by_person_id);

        return [$this->registrationOf($firstSession, $adult), $later];
    }

    /**
     * A household with saved methods: its payer, a member; another adult, not a member; and a young person.
     *
     * @return array{household: Household, payer: Person, adult: Person, minor: Person}
     */
    private function family(): array
    {
        $family = $this->people->household();
        $this->fixture->inGoodStanding(holder: $family['payer']);
        $this->signAgreement($family['payer']);
        foreach (['payer', 'adult'] as $one) {
            $this->savedFake($family[$one], $this->plugin, 'succeeded');
        }

        return $family;
    }

    /**
     * Register the person a path names, as a caller signed in, with the amount the price quote gives the caller.
     *
     * @param  Person  $caller  Who registers and pays.
     * @param  Person  $person  The person the path names.
     * @param  Session  $session  The session.
     * @return TestResponse<Response>
     */
    private function registerFor(Person $caller, Person $person, Session $session): TestResponse
    {
        $as = $this->signedIn(person: $caller)[1];
        $quote = $this->callOperationFromRead('POST', '/api/v1/quotePrice', ['items' => [['type' => 'classSeat', 'thingId' => $session->public_id, 'personId' => $person->public_id]]], $as)->assertStatus(200);
        $total = (int) $quote->json('total.amount');
        $expected = ['amount' => max(0, $total - $this->app->make(LedgerReader::class)->creditApplied($caller, $total)), 'currency' => self::CURRENCY];

        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/registrations', ['sessionId' => $session->public_id, 'expectedTotal' => $expected], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }

    /**
     * Cancel a registration as a person signed in, with the tag their read gave.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $by  Who cancels.
     * @param  array<string, mixed>  $body  The body.
     * @return TestResponse<Response>
     */
    private function cancelAs(Registration $registration, Person $by, array $body = []): TestResponse
    {
        $as = $this->signedIn(person: $by)[1];
        $read = $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as);
        $tag = $read->getStatusCode() === 200 ? (string) $read->json('etag') : 'none';

        return $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', $body, [...$as, 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value, 'If-Match' => $tag]);
    }
}
