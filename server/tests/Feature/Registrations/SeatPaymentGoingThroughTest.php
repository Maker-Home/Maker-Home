<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\GuardianshipRepository;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Sessions\Session;
use App\Support\Refusal;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * One payment at a time for a person's seat (docs/design.md EVT-6, PAY-16): while a charge for an open
 * purchase of a seat is not settled, nothing else registers or charges the same person at that session. A
 * second purchase, the saved card, a buyer typed with the same email and the other guardian of a child it
 * names are each refused that a payment is going through, and the session's read and the purchase's say
 * so. A member who registers with the saved card and presses again with another key while that charge
 * is not settled is refused, and the card is charged once. Once nothing is being paid, a member's earlier
 * hold is let go before the seats are counted, so they are not told the class is full by their own hold.
 */
final class SeatPaymentGoingThroughTest extends SessionPurchasesTestCase
{
    /** What every refusal of this says. */
    private const string WORDS = 'A payment for a seat at this event is still going through. Wait for it to finish.';

    public function test_while_a_members_charge_is_pending_a_second_purchase_and_the_saved_card_are_refused(): void
    {
        $session = $this->openClass(seats: 3);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        [$id, $secret] = $this->paying($session, [], $as);

        $this->buy($session, [], $as)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay')->assertJsonPath('error.message', self::WORDS);
        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/registrations', ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count(), 'One charge.');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('yours.paymentUnderWay', true)->assertJsonPath('yours.mayRegister', false)
            ->assertJsonPath('yours.missing.code', 'paymentUnderWay')->assertJsonPath('yours.missing.words', self::WORDS);
        $this->callOperation('GET', '/api/v1/purchases/'.$id.'?secret='.rawurlencode($secret), headers: $as)->assertStatus(200)->assertJsonPath('paymentUnderWay', true);
    }

    public function test_a_second_registration_with_another_key_while_the_saved_card_s_charge_is_not_settled_is_refused_and_charges_nothing(): void
    {
        $session = $this->openClass(seats: 3);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $path = '/api/v1/people/'.$member->public_id.'/registrations';
        $first = $this->callOperation('POST', $path, ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], [...$as, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])->assertStatus(201);
        $charge = $this->stored(Charge::class)->where('person_id', $member->id)->sole();
        $this->assertFalse($charge->state->isSettled(), 'The first charge is not settled yet.');

        $this->callOperation('POST', $path, ['sessionId' => $session->public_id], [...$as, 'Idempotency-Key' => 'again-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'alreadyRegistered')->assertJsonPath('error.message', 'You are registered for this event already.');

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count(), 'The card is charged once.');
        $this->assertNotNull($first->json('charge'));
    }

    public function test_a_buyer_typed_with_the_same_email_in_another_browser_is_refused(): void
    {
        $session = $this->openClass(seats: 3);
        $body = $this->nonmember();
        $this->paying($session, $body);

        $this->buy($session, $body)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');
        $this->buy($session, [...$body, 'email' => strtoupper((string) $body['email'])])->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');
        $this->buy($session, $this->nonmember())->assertStatus(201);
    }

    public function test_the_other_guardian_of_a_child_being_paid_for_is_refused_and_their_checkout_orders_no_charge(): void
    {
        $session = $this->openClass(seats: 4);
        ['guardian' => $first, 'minor' => $child] = $this->people->guardianAndMinor();
        $second = $this->secondGuardian($child);
        [, $asFirst] = $this->signedIn(person: $first);
        [, $asSecond] = $this->signedIn(person: $second);
        $theirs = $this->buy($session, ['attends' => false, 'attendeeIds' => [$child->public_id]], $asSecond)->assertStatus(201);
        $this->paying($session, ['attends' => false, 'attendeeIds' => [$child->public_id]], $asFirst);

        $this->callOperation('POST', '/api/v1/purchases/'.$theirs->json('purchase.id').'/checkouts', ['secret' => (string) $theirs->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $theirs->json('purchase.id'))], [...$asSecond, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $second->id)->count());
    }

    public function test_a_member_who_holds_the_last_seat_holds_it_again_and_the_earlier_hold_is_let_go(): void
    {
        $session = $this->openClass(seats: 1);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $first = $this->buy($session, [], $as)->assertStatus(201);

        $again = $this->buy($session, [], $as)->assertStatus(201);

        $this->assertNotNull($this->stored(Purchase::class)->where('public_id', (string) $first->json('purchase.id'))->sole()->canceled_at, 'The earlier hold is let go.');
        $this->assertNotSame($first->json('purchase.id'), $again->json('purchase.id'));
    }

    public function test_a_refusal_after_the_earlier_hold_was_let_go_keeps_the_earlier_hold(): void
    {
        $session = $this->openClass(seats: 2);
        $member = $this->member();
        $child = $this->people->person(10);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(GuardianshipRepository::class)->add($member, $child));
        [, $as] = $this->signedIn(person: $member);
        $first = $this->buy($session, [], $as)->assertStatus(201);
        $this->registrations->registered($session, $this->member());

        $this->buy($session, ['attendeeIds' => [$child->public_id]], $as)->assertStatus(409)->assertJsonPath('error.code', 'sessionFull');

        $this->assertNull($this->stored(Purchase::class)->where('public_id', (string) $first->json('purchase.id'))->sole()->canceled_at, 'Nothing of the refused call is kept.');
    }

    /**
     * Open a purchase and complete its checkout, leaving its charge ordered and not yet settled.
     *
     * @param  Session  $session  The session.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $headers  Who calls.
     * @return array{0: string, 1: string} The purchase's id and secret.
     */
    private function paying(Session $session, array $body, array $headers = []): array
    {
        $started = $this->buy($session, $body, $headers)->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $secret = (string) $started->json('secret');
        $begun = $this->begin($id, $secret, $headers)->assertStatus(201);
        $this->completeCheckout((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);

        return [$id, $secret];
    }

    /**
     * Begin a checkout for a purchase through the operation.
     *
     * @param  string  $id  The purchase.
     * @param  string  $secret  Its secret.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function begin(string $id, string $secret, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/purchases/'.$id.'/checkouts', ['secret' => $secret, 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $id)], [...$headers, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value]);
    }

    /**
     * A second adult on record who is a child's guardian, who signs in.
     *
     * @param  Person  $child  The child.
     */
    private function secondGuardian(Person $child): Person
    {
        $guardian = $this->people->withSignIn(40);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(GuardianshipRepository::class)->add($guardian, $child));

        return $guardian;
    }
}
