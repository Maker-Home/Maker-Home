<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Ledger\Credit;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Support\Memberships\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The price quote prices each seat of a party as registering charges it (docs/design.md EVT-3, PAY-17,
 * PAY-32), the clock stopped: a nonmember's own seat at the nonmember's price, a member's child priced as a
 * nonmember named by `personId`, and a party of both with the materials fee and the payer's credit, each
 * registered with the saved method for exactly the quoted `amountDue`. A person the caller may not register
 * is refused, so the price tells nothing of their standing. Payments, so each case has its test.
 */
final class PartyQuoteTest extends WalkInsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_nonmembers_own_seat_is_quoted_and_charged_at_the_nonmembers_price(): void
    {
        $session = $this->openClass(seats: 5, nonmember: 4000, member: 2500, materials: 500);
        $person = $this->nonmemberWithCard();
        $as = $this->signedIn(person: $person)[1];

        $due = $this->quote($as, [['type' => 'classSeat', 'thingId' => $session->public_id], ['type' => 'materialsFee', 'thingId' => $session->public_id]])->assertJsonPath('amountDue.amount', 4500)->json('amountDue');

        $this->register($person, $as, ['sessionId' => $session->public_id, 'expectedTotal' => $due])->assertStatus(201)->assertJsonPath('charge.amount.amount', 4500);
    }

    public function test_a_members_child_priced_as_a_nonmember_is_quoted_and_charged_so(): void
    {
        $session = $this->openClass(seats: 5, nonmember: 4000, member: 2500);
        ['guardian' => $guardian, 'minor' => $child] = $this->household();
        $as = $this->signedIn(person: $guardian)[1];

        $this->quote($as, [['type' => 'classSeat', 'thingId' => $session->public_id, 'personId' => $this->member()->public_id]])->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['items.0.personId']]]);
        $due = $this->quote($as, [['type' => 'classSeat', 'thingId' => $session->public_id], ['type' => 'classSeat', 'thingId' => $session->public_id, 'personId' => $child->public_id]])
            ->assertJsonPath('amountDue.amount', 6500)->json('amountDue');

        $this->register($guardian, $as, ['sessionId' => $session->public_id, 'attendeeIds' => [$child->public_id], 'expectedTotal' => $due])->assertStatus(201)->assertJsonPath('charge.amount.amount', 6500);
    }

    public function test_a_party_of_a_member_and_a_nonmember_child_with_the_fee_and_credit_is_charged_the_quoted_amount(): void
    {
        $session = $this->openClass(seats: 5, nonmember: 4000, member: 2500, materials: 500);
        ['guardian' => $guardian, 'minor' => $child] = $this->household();
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($guardian, new Money(1000, self::CURRENCY), 'A sample credit.')));
        $as = $this->signedIn(person: $guardian)[1];
        $items = [];
        foreach ([null, $child->public_id] as $for) {
            foreach (['classSeat', 'materialsFee'] as $type) {
                $items[] = ['type' => $type, 'thingId' => $session->public_id, ...($for === null ? [] : ['personId' => $for])];
            }
        }

        $due = $this->quote($as, $items)->assertJsonPath('total.amount', 7500)->assertJsonPath('creditApplied.amount', 1000)->assertJsonPath('amountDue.amount', 6500)->json('amountDue');

        $this->register($guardian, $as, ['sessionId' => $session->public_id, 'attendeeIds' => [$child->public_id], 'expectedTotal' => $due])->assertStatus(201)->assertJsonPath('charge.amount.amount', 6500);
    }

    /**
     * Ask the price quote of some items as a caller.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  list<array<string, mixed>>  $items  The items.
     * @return TestResponse<Response>
     */
    private function quote(array $as, array $items): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/quotePrice', ['items' => $items], $as);
    }

    /**
     * Register through the operation with the saved method.
     *
     * @param  Person  $person  Who the path names.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, mixed>  $body  The body.
     * @return TestResponse<Response>
     */
    private function register(Person $person, array $as, array $body): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/registrations', $body, [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }

    /**
     * A guardian who is a member in good standing with a saved method, and their child of fifteen, a
     * nonmember, both having signed the agreement.
     *
     * @return array{guardian: Person, minor: Person}
     */
    private function household(): array
    {
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->fixture->inGoodStanding(holder: $guardian);
        $this->savedFake($guardian, $this->plugin, 'succeeded');
        $this->signAgreement($guardian);
        $this->signAgreement($child, $guardian);

        return ['guardian' => $guardian, 'minor' => $child];
    }
}
