<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\PersonAges;
use App\Enums\Catalogue\Permission;
use App\Models\Purchases\Purchase;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * The seats one caller's address holds at one session (docs/design.md EVT-6, SEC-13): for buyers not signed
 * in, at most nine at a time, and none more after five holds there in a day that ended with no checkout
 * begun; a member signed in is held to neither. An admin lists the holds of a session and lets one go, so
 * its seats are free at once.
 */
final class SeatHoldsFromOneAddressTest extends SessionPurchasesTestCase
{
    /** What a refusal past either bound says. */
    private const string WORDS = 'Too many seats at this event were held from here and not taken. Try again later, or ask an admin.';

    public function test_a_purchase_that_would_make_ten_seats_held_from_one_address_is_refused(): void
    {
        $session = $this->openClass(seats: 20);
        $this->buy($session, $this->withChildren(4))->assertStatus(201);
        $this->buy($session, $this->withChildren(3))->assertStatus(201);

        $this->buy($session, $this->withChildren(4))->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->buy($session, $this->nonmember())->assertStatus(429)->assertJsonPath('error.code', 'overLimit')->assertJsonPath('error.message', self::WORDS);
    }

    public function test_a_sixth_hold_after_five_lapsed_is_refused_and_a_member_signed_in_is_not(): void
    {
        $session = $this->openClass(seats: 20);
        for ($hold = 0; $hold < 5; $hold++) {
            $started = $this->buy($session, $this->nonmember())->assertStatus(201);
            $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->json('purchase.id').'/cancel', ['secret' => (string) $started->json('secret')])->assertStatus(200);
        }

        $this->buy($session, $this->nonmember())->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        [, $as] = $this->signedIn(person: $this->member());
        $this->buy($session, [], $as)->assertStatus(201);
        $this->buy($this->openClass(seats: 20), $this->nonmember())->assertStatus(201);
    }

    public function test_a_hold_with_a_checkout_begun_is_not_counted_as_lapsed(): void
    {
        $session = $this->openClass(seats: 20);
        for ($hold = 0; $hold < 5; $hold++) {
            $started = $this->buy($session, $this->nonmember())->assertStatus(201);
            $this->callOperation('POST', '/api/v1/purchases/'.$started->json('purchase.id').'/checkouts', ['secret' => (string) $started->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $started->json('purchase.id'))], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(201);
            $this->callOperationFromRead('POST', '/api/v1/purchases/'.$started->json('purchase.id').'/cancel', ['secret' => (string) $started->json('secret')])->assertStatus(200);
        }

        $this->buy($session, $this->nonmember())->assertStatus(201);
    }

    public function test_an_admin_lists_the_holds_of_an_event_and_lets_one_go_and_its_seats_are_free(): void
    {
        $session = $this->openClass(seats: 1);
        $other = $this->openClass(seats: 1);
        $held = $this->buy($session, $this->nonmember())->assertStatus(201);
        $elsewhere = $this->buy($other, $this->nonmember())->assertStatus(201);
        $id = (string) $held->json('purchase.id');
        [, $asAdmin] = $this->signedIn([Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::EventsRegistrationCancel, Permission::EventsRosterView]);
        [, $asMember] = $this->signedIn(person: $this->member());
        $this->buy($session, $this->nonmember())->assertStatus(409)->assertJsonPath('error.code', 'sessionFull');

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/purchases', headers: $asAdmin)->assertStatus(200)
            ->assertJsonPath('items.0.id', $id)->assertJsonPath('items.0.quantity', 1)->assertJsonPath('items.0.paymentUnderWay', false)
            ->assertJsonCount(1, 'items')->assertHeader('Cache-Control', 'no-store');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/purchases', headers: $asMember)->assertStatus(403);
        $this->callOperation('DELETE', '/api/v1/sessions/'.$session->public_id.'/purchases/'.$elsewhere->json('purchase.id'), headers: $asAdmin)->assertStatus(404);
        $this->callOperation('DELETE', '/api/v1/sessions/'.$session->public_id.'/purchases/'.$this->unknownId()->value, headers: $asAdmin)->assertStatus(404);
        $this->callOperation('DELETE', '/api/v1/sessions/'.$session->public_id.'/purchases/'.$id, headers: $asMember)->assertStatus(403);

        $this->callOperation('DELETE', '/api/v1/sessions/'.$session->public_id.'/purchases/'.$id, headers: $asAdmin)->assertStatus(200)->assertJsonPath('state', 'canceled');

        $this->assertNotNull($this->stored(Purchase::class)->where('public_id', $id)->sole()->canceled_at);
        $this->assertNull($this->stored(Purchase::class)->where('public_id', (string) $elsewhere->json('purchase.id'))->sole()->canceled_at);
        $this->callOperation('DELETE', '/api/v1/sessions/'.$session->public_id.'/purchases/'.$id, headers: $asAdmin)->assertStatus(200)->assertJsonPath('state', 'canceled');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/purchases', headers: $asAdmin)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/purchases?state=canceled', headers: $asAdmin)->assertStatus(200)->assertJsonPath('items.0.id', $id);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/purchases?colour=red', headers: $asAdmin)->assertStatus(400);
        $this->buy($session, $this->nonmember())->assertStatus(201);
    }

    public function test_an_admin_does_not_let_go_a_hold_being_paid(): void
    {
        $session = $this->openClass(seats: 1);
        $started = $this->buy($session, $this->nonmember())->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $begun = $this->callOperation('POST', '/api/v1/purchases/'.$id.'/checkouts', ['secret' => (string) $started->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $id)], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(201);
        $this->completeCheckout((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);
        [, $asAdmin] = $this->signedIn([Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::EventsRegistrationCancel, Permission::EventsRosterView]);

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/purchases', headers: $asAdmin)->assertJsonPath('items.0.paymentUnderWay', true);
        $this->callOperation('DELETE', '/api/v1/sessions/'.$session->public_id.'/purchases/'.$id, headers: $asAdmin)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');
    }

    /**
     * A nonmember's body with a date of birth and some children typed.
     *
     * @param  int  $children  How many children.
     * @return array<string, mixed>
     */
    private function withChildren(int $children): array
    {
        $today = $this->app->make(PersonAges::class)->today();

        return $this->nonmember([
            'dateOfBirth' => $today->modify('-40 years')->format('Y-m-d'),
            'children' => array_map(static fn (int $place): array => ['name' => 'Sample Child '.$place, 'dateOfBirth' => $today->modify('-10 years')->format('Y-m-d')], range(1, $children)),
        ]);
    }
}
