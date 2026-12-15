<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Purchases\PurchaseState;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\Purchases;
use Illuminate\Testing\TestResponse;
use Tests\Support\Purchases\ShownPurchaseTotal;
use Tests\Support\RateLimits\GuessesCountedOnce;
use Tests\Support\TableText;

/**
 * A purchase of seats is replaced only by who holds its secret, or by its buyer signed in (docs/design.md
 * EVT-6, PAY-2, SEC-13): a stranger who types an owner's email neither cancels the owner's hold nor
 * refuses the owner, and a buyer who goes back replaces their own hold, so it is not counted against them
 * and they hold the last seat again. A replacing undone by a refusal of the new purchase leaves the old
 * one open, and one being paid is not replaced. An earlier purchase named that does not exist is written
 * as a refused credential and counted once, as a failure of the class.
 */
final class SessionPurchaseReplacingTest extends SessionPurchasesTestCase
{
    use GuessesCountedOnce;

    public function test_an_earlier_purchase_named_that_does_not_exist_is_written_once_and_counted_once_as_a_failure(): void
    {
        $session = $this->openClass(seats: 3);
        $body = $this->nonmember();
        $first = $this->buy($session, $body)->assertStatus(201);
        $guessed = 'AGuessedSecretOfAnEarlierPurchase';
        $address = $this->countGuessesOf(RateLimitClass::PublicWriting);

        $this->assertEachGuessCountedOnce(
            $address,
            fn (): TestResponse => $this->buy($session, [...$body, 'replacementFor' => ['purchaseId' => $this->unknownId()->value, 'secret' => $guessed]]),
            [404, 'notFound'],
            fn (): TestResponse => $this->buy($session, [...$body, 'replacementFor' => ['purchaseId' => (string) $first->json('purchase.id'), 'secret' => (string) $first->json('secret')]]),
            201,
            $guessed,
            fn (): int => $this->stored(Purchase::class)->count(),
        );
    }

    public function test_a_buyer_not_signed_in_who_goes_back_replaces_their_hold_by_its_secret_and_holds_the_last_seat_again(): void
    {
        $session = $this->openClass(seats: 1);
        $other = $this->openClass(seats: 1);
        $body = $this->nonmember();
        $first = $this->buy($session, $body)->assertStatus(201);
        $firstId = (string) $first->json('purchase.id');
        $firstSecret = (string) $first->json('secret');
        $elsewhere = $this->buy($other, $this->nonmember())->assertStatus(201);

        $this->buy($session, $body)->assertStatus(409)->assertJsonPath('error.code', 'sessionFull');
        $this->buy($session, [...$body, 'replacementFor' => ['purchaseId' => $this->unknownId()->value, 'secret' => $firstSecret]])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->buy($session, [...$body, 'replacementFor' => ['purchaseId' => $firstId, 'secret' => 'not-'.$firstSecret]])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->buy($session, [...$body, 'replacementFor' => ['purchaseId' => (string) $elsewhere->json('purchase.id'), 'secret' => (string) $elsewhere->json('secret')]])->assertStatus(400)
            ->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields', ['replacementFor.purchaseId' => 'That purchase is not of seats at this event, so it is not replaced.']);
        $this->assertSame(PurchaseState::Open, $this->stateOf($firstId), 'Nothing but its secret replaces it.');

        $second = $this->buy($session, [...$body, 'replacementFor' => ['purchaseId' => $firstId, 'secret' => $firstSecret]])->assertStatus(201);

        $this->assertSame(PurchaseState::Canceled, $this->stateOf($firstId), 'The secret\'s holder replaced it.');
        $this->assertSame(PurchaseState::Open, $this->stateOf((string) $second->json('purchase.id')), 'And holds the last seat again.');
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'jobs', 'hook_outbox'], $firstSecret), 'The secret sent is kept nowhere.');
    }

    public function test_a_stranger_who_types_the_owners_email_neither_cancels_nor_refuses_the_owner(): void
    {
        $session = $this->openClass(seats: 8);
        $body = $this->nonmember();
        $owner = $this->buy($session, $body)->assertStatus(201);
        $ownerId = (string) $owner->json('purchase.id');

        foreach ([1, 2, 3] as $stranger) {
            $this->buy($session, $this->nonmember(['email' => $body['email']]))->assertStatus(201);
        }

        $this->assertSame(PurchaseState::Open, $this->stateOf($ownerId), 'The owner\'s hold is still open.');
        $this->buy($session, [...$body, 'replacementFor' => ['purchaseId' => $ownerId, 'secret' => (string) $owner->json('secret')]])->assertStatus(201);
    }

    public function test_a_refused_new_purchase_leaves_the_one_it_would_replace_open(): void
    {
        $session = $this->openClass(seats: 4);
        $body = $this->nonmember();
        $first = $this->buy($session, $body)->assertStatus(201);
        $firstId = (string) $first->json('purchase.id');

        $this->buy($session, [...$body, 'guestCount' => 1, 'replacementFor' => ['purchaseId' => $firstId, 'secret' => (string) $first->json('secret')]])->assertStatus(422)
            ->assertJsonPath('error.code', 'guestsNotAllowed');

        $this->assertSame(PurchaseState::Open, $this->stateOf($firstId), 'Letting it go is undone with the rest.');
    }

    public function test_a_hold_whose_payment_is_going_through_is_not_replaced(): void
    {
        $session = $this->openClass(seats: 4);
        $body = $this->nonmember();
        $first = $this->buy($session, $body)->assertStatus(201);
        $firstId = (string) $first->json('purchase.id');
        $firstSecret = (string) $first->json('secret');
        $begun = $this->callOperation('POST', '/api/v1/purchases/'.$firstId.'/checkouts', ['secret' => $firstSecret, 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $firstId)], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(201);
        $this->completeCheckout((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);

        $this->buy($session, $this->nonmember(['replacementFor' => ['purchaseId' => $firstId, 'secret' => $firstSecret]]))->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');

        $this->assertSame(PurchaseState::Open, $this->stateOf($firstId));
    }

    public function test_a_buyer_signed_in_sends_no_earlier_purchase_and_their_own_is_let_go(): void
    {
        $session = $this->openClass(seats: 1);
        [, $as] = $this->signedIn(person: $this->member());
        $first = $this->buy($session, [], $as)->assertStatus(201);
        $firstId = (string) $first->json('purchase.id');

        $this->buy($session, ['replacementFor' => ['purchaseId' => $firstId, 'secret' => (string) $first->json('secret')]], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $second = $this->buy($session, [], $as)->assertStatus(201);

        $this->assertSame(PurchaseState::Canceled, $this->stateOf($firstId), 'Their own earlier hold is let go, so the last seat is theirs again.');
        $this->assertSame(PurchaseState::Open, $this->stateOf((string) $second->json('purchase.id')));
    }

    /**
     * Where a purchase stands now, by its id.
     *
     * @param  string  $purchaseId  The purchase's id.
     */
    private function stateOf(string $purchaseId): PurchaseState
    {
        return $this->app->make(Purchases::class)->stateOf($this->purchase($purchaseId));
    }
}
