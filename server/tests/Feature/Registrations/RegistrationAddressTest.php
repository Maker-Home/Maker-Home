<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\PossibleDuplicates;
use App\Contracts\People\SignInAddresses;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Services\Registrations\EventPurchaseNotices;
use App\Services\Registrations\RegistrationLinks;
use App\Support\People\PossibleDuplicate;

/**
 * The two links of a nonmember's confirmation (docs/design.md EVT-4, D214, SEC-16, SEC-32): the press of
 * the button that proves the address gives a first sign-in address where nobody signs in with it, merges
 * the new record into the one that does, and leaves both where the merge is refused; opening either link
 * changes nothing and a second press changes nothing; the link that manages one registration reads and
 * cancels that one and no other; and an address on file changes nothing of the answer until the press.
 */
final class RegistrationAddressTest extends EventPurchasesTestCase
{
    public function test_the_press_gives_a_first_sign_in_address_and_opening_the_link_or_pressing_again_changes_nothing(): void
    {
        $event = $this->openClass();
        [$purchase, $text, $body] = $this->paidBy($event, $this->nonmember());
        $buyer = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $token = $this->exchanged($this->secretIn($text, RegistrationLinks::CONFIRM_ADDRESS_PATH));
        $registration = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();
        $path = '/api/v1/eventRegistrations/'.$registration->public_id.'/addressConfirmation';

        $this->assertNull($this->app->make(SignInAddresses::class)->of($buyer), 'Opening the link changes nothing.');
        $this->assertNull($registration->address_confirmed_at);
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $token)->assertStatus(403);

        $this->callOperation('PUT', $path, null, $token)->assertStatus(204)->assertHeader('Cache-Control', 'no-store');

        $proven = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertNotNull($proven->address_confirmed_at);
        $this->assertSame($body['email'], $this->app->make(SignInAddresses::class)->of($buyer)?->value, 'The address is the buyer\'s sign-in address now.');
        $this->assertNotNull($this->app->make(PersonRecords::class)->email($buyer)?->confirmed_at, 'The email is confirmed.');

        $this->callOperation('PUT', $path, null, $token)->assertStatus(204);
        $this->assertEquals($proven->address_confirmed_at, $this->stored(Registration::class)->whereKey($registration->id)->sole()->address_confirmed_at, 'A second press changes nothing.');
    }

    public function test_an_address_on_file_changes_nothing_of_the_answer_and_the_press_merges_the_new_record_into_it(): void
    {
        $event = $this->openClass(seats: 4);
        $holder = $this->people->withSignIn();
        $address = (string) $this->app->make(SignInAddresses::class)->of($holder)?->value;
        $stranger = $this->buy($event, $this->nonmember())->assertStatus(201);
        $peopleBefore = $this->stored(Person::class)->count();

        $known = $this->buy($event, $this->nonmember(['email' => $address]))->assertStatus(201);

        $this->assertSame(array_keys((array) $stranger->json()), array_keys((array) $known->json()), 'The same answer whatever is on file.');
        $this->assertSame(array_keys((array) $stranger->json('purchase')), array_keys((array) $known->json('purchase')));
        $this->assertStringNotContainsString($holder->name, (string) $known->getContent(), 'Nothing of the record on file is shown.');
        $id = (string) $known->json('purchase.id');
        $this->pay($id, (string) $known->json('secret'));
        $this->assertSame($peopleBefore + 1, $this->stored(Person::class)->count(), 'A new person is made.');
        $purchase = $this->purchase($id);
        $this->assertNotSame($holder->id, $purchase->buyer_person_id);
        $this->runConfirmations($id);
        $text = implode(' ', $this->notifier->to(EventPurchaseNotices::CONFIRMED, $address)[0]->values());
        $registration = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();

        $this->callOperation('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/addressConfirmation', null, $this->exchanged($this->secretIn($text, RegistrationLinks::CONFIRM_ADDRESS_PATH)))->assertStatus(204);

        $this->assertTrue($this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole()->isMerged(), 'The new record is merged into the one on file.');
        $this->assertSame($holder->id, $this->stored(Registration::class)->whereKey($registration->id)->sole()->person_id, 'The registration is the record on file\'s now.');
        $this->assertSame($address, $this->app->make(SignInAddresses::class)->of($holder)?->value, 'The record on file keeps its sign-in.');
    }

    public function test_where_the_merge_is_refused_both_records_stand_and_look_alike_to_an_admin(): void
    {
        $event = $this->openClass(seats: 4);
        $holder = $this->people->withSignIn(age: 40);
        $address = (string) $this->app->make(SignInAddresses::class)->of($holder)?->value;
        $born = $this->app->make(PersonAges::class)->today()->modify('-25 years')->format('Y-m-d');
        [$purchase, $text] = $this->paidBy($event, $this->nonmember(['email' => $address, 'name' => $holder->name, 'dateOfBirth' => $born]));
        $registration = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();

        $this->callOperation('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/addressConfirmation', null, $this->exchanged($this->secretIn($text, RegistrationLinks::CONFIRM_ADDRESS_PATH)))->assertStatus(204);

        $buyer = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $this->assertFalse($buyer->isMerged(), 'Two dates of birth that differ refuse the merge, so both stand.');
        $this->assertNull($this->app->make(SignInAddresses::class)->of($buyer), 'The new record takes no sign-in address another holds.');
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->address_confirmed_at);
        $alike = array_map(static fn (PossibleDuplicate $duplicate): int => $duplicate->person->id, $this->app->make(PossibleDuplicates::class)->of($holder));
        $this->assertContains($buyer->id, $alike, 'The pair is among the people who look alike.');
    }

    public function test_the_link_that_manages_a_registration_reads_and_cancels_that_one_and_no_other(): void
    {
        $event = $this->openClass(seats: 4);
        [$purchase, $text] = $this->paidBy($event, $this->nonmember());
        [$otherPurchase] = $this->paidBy($event, $this->nonmember());
        $mine = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();
        $other = $this->stored(Registration::class)->where('purchase_id', $otherPurchase->id)->sole();
        $token = $this->exchanged($this->secretIn($text, RegistrationLinks::MANAGE_PATH));

        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$mine->public_id, headers: $token)->assertStatus(200)
            ->assertJsonPath('id', $mine->public_id)->assertJsonPath('state', 'confirmed')->assertJsonPath('registeredBy', null)->assertJsonPath('mayCancel', true)
            ->assertHeader('Cache-Control', 'no-store');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$other->public_id, headers: $token)->assertStatus(404);
        $this->callOperation('POST', '/api/v1/eventRegistrations/'.$other->public_id.'/cancellation', [], [...$token, 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value])->assertStatus(404);
        $this->callOperation('PUT', '/api/v1/eventRegistrations/'.$mine->public_id.'/addressConfirmation', null, $token)->assertStatus(403);

        $this->callOperation('POST', '/api/v1/eventRegistrations/'.$mine->public_id.'/cancellation', [], [...$token, 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value])
            ->assertStatus(200)->assertJsonPath('registration.state', 'canceled')->assertJsonPath('registration.mayCancel', false);

        $this->assertNull($this->stored(Registration::class)->whereKey($other->id)->sole()->canceled_at);
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$mine->public_id, headers: $token)->assertStatus(200)->assertJsonPath('state', 'canceled');
    }

    /**
     * A nonmember who bought a seat and paid, and the confirmation they were sent.
     *
     * @param  Event  $event  The event.
     * @param  array<string, mixed>  $body  What they typed.
     * @return array{0: Purchase, 1: string, 2: array<string, mixed>} The purchase, the confirmation's values as one text, and the body.
     */
    private function paidBy(Event $event, array $body): array
    {
        $started = $this->buy($event, $body)->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $this->pay($id, (string) $started->json('secret'));
        $this->assertSame(1, $this->runConfirmations($id));
        $sent = $this->notifier->to(EventPurchaseNotices::CONFIRMED, (string) $body['email']);
        $this->assertNotSame([], $sent);
        $last = $sent[count($sent) - 1];

        return [$this->purchase($id), implode(' ', $last->values()), $body];
    }
}
