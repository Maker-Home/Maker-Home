<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\PersonAges;
use App\Enums\EventGround\AgeLine;
use App\Models\Events\Event;
use App\Models\Ledger\Invoice;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\EventPurchase;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Registrations\RegistrationNotices;
use Tests\Support\Purchases\ShownPurchaseTotal;

/**
 * startEventPurchase against what it declares (docs/design.md EVT-4, R419, R524, SEC-16): what each caller
 * may send and what the event asks, a repeat with the same key that opens one purchase, a draft that is not
 * found, a child the caller may not register, a member's other card at the member's price that leaves
 * their saved card as it was, what the event's read now says it asks, and an event that stops taking
 * registrations before its purchase is paid.
 */
final class EventPurchaseOperationsTest extends EventPurchasesTestCase
{
    public function test_what_a_caller_may_send_is_held_to_who_they_are_and_what_the_event_asks(): void
    {
        $event = $this->openClass(agreementsAsked: true, lines: [['fromAge' => 0, 'line' => AgeLine::WithGuardian]]);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);

        $this->buy($event, $this->nonmember(['extra' => true]))->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->buy($event, ['email' => 'buyer@example.org'])->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.name', 'Your name is needed.');
        $this->buy($event, $this->nonmember())->assertStatus(400)->assertJsonPath('error.code', 'malformed')
            ->assertJsonPath('error.fields.dateOfBirth', 'This event depends on age, so your date of birth is needed.')
            ->assertJsonMissingPath('error.fields.emergencyContact');
        $this->buy($event, $this->nonmember(['attendeeIds' => [$member->public_id]]))->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->buy($event, ['name' => 'Sample Name'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')
            ->assertJsonPath('error.fields.name', 'This is on record already, so it is not sent when signed in.');
        $this->buy($event, ['attends' => false], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertSame(0, $this->stored(EventPurchase::class)->where('event_id', $event->id)->count(), 'Nothing refused opened a purchase.');
    }

    public function test_a_repeat_with_the_same_key_answers_the_first_and_opens_one_purchase(): void
    {
        $event = $this->openClass();
        $body = $this->nonmember();
        $headers = ['Idempotency-Key' => 'buy-'.$this->unknownId()->value];
        $path = '/api/v1/events/'.$event->public_id.'/purchases';

        $first = $this->callOperation('POST', $path, $body, $headers)->assertStatus(201);
        $this->callOperation('POST', $path, $body, $headers)->assertStatus(201)->assertJsonPath('purchase.id', $first->json('purchase.id'));

        $this->assertSame(1, $this->stored(EventPurchase::class)->where('event_id', $event->id)->count());
    }

    public function test_a_draft_is_not_found_and_a_child_the_caller_may_not_register_is_refused(): void
    {
        $book = $this->app->make(EventBook::class);
        $event = $this->openClass();
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $someoneElse = $this->people->person(age: 9);

        $this->callOperation('POST', '/api/v1/events/'.$this->unknownId()->value.'/purchases', $this->nonmember(), ['Idempotency-Key' => 'buy-'.$this->unknownId()->value])->assertStatus(404);
        $this->buy($event, ['attendeeIds' => [$someoneElse->public_id]], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertNotNull($book->find($event->public_id));
    }

    public function test_a_member_pays_with_another_card_at_the_member_s_price_and_their_saved_card_stays_as_it_was(): void
    {
        $event = $this->openClass(nonmember: 4000, member: 2500);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $saved = $this->stored(PaymentMethod::class)->where('person_id', $member->id)->sole();

        $started = $this->buy($event, [], $as)->assertStatus(201)->assertJsonPath('purchase.price.total.amount', 2500);
        $id = (string) $started->json('purchase.id');
        $this->pay($id, (string) $started->json('secret'), headers: $as);

        $purchase = $this->stored(Purchase::class)->where('public_id', $id)->sole();
        $this->assertSame($member->id, $purchase->buyer_person_id, 'The member is the buyer: nobody new is made.');
        $registration = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();
        $this->assertSame($member->id, $registration->person_id);
        $this->assertSame('member', $registration->price_for->value);
        $this->assertNotNull($registration->confirmed_at);
        $this->assertSame($member->id, $this->stored(Invoice::class)->whereKey($purchase->invoice_id)->sole()->payer_person_id);
        $this->assertSame([$saved->id], $this->stored(PaymentMethod::class)->where('person_id', $member->id)->pluck('id')->all(), 'The saved card is the same one.');
        $this->assertSame([RegistrationNotices::REGISTERED], $this->noticesFor($registration->public_id), 'A member is told by the registration\'s own notice.');
        $this->assertSame(0, $this->runConfirmations($id), 'The confirmation of a buyer typed is not sent.');
    }

    public function test_the_event_s_read_says_whether_it_asks_a_date_of_birth_and_asks_no_emergency_contact(): void
    {
        $plain = $this->openClass();
        $asking = $this->openClass(agreementsAsked: true, lines: [['fromAge' => 0, 'line' => AgeLine::NotAtAll]]);

        $this->callOperation('GET', '/api/v1/events/'.$plain->public_id)->assertStatus(200)
            ->assertJsonPath('dateOfBirthAsked', false)->assertJsonMissingPath('emergencyContactAsked');
        $this->callOperation('GET', '/api/v1/events/'.$asking->public_id)->assertStatus(200)
            ->assertJsonPath('dateOfBirthAsked', true)->assertJsonPath('agreementsAsked', true)->assertJsonMissingPath('emergencyContactAsked');
    }

    public function test_an_emergency_contact_is_refused_and_a_class_that_asks_the_agreement_opens_with_a_name_and_an_email_alone(): void
    {
        $event = $this->openClass(agreementsAsked: true);

        $this->buy($event, $this->nonmember(['emergencyContact' => ['name' => 'Sample Contact', 'phone' => '555-0100']]))
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertSame(0, $this->stored(EventPurchase::class)->where('event_id', $event->id)->count(), 'Nothing refused opened a purchase.');

        $body = $this->nonmember();
        $this->assertSame(['name', 'email'], array_keys($body), 'A name and an email, and nothing else.');
        $started = $this->buy($event, $body)->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $this->pay($id, (string) $started->json('secret'));

        $buyer = $this->stored(Person::class)->whereKey($this->purchase($id)->buyer_person_id)->sole();
        $this->assertSame([$body['name'], $body['name']], [$buyer->legal_name, $buyer->display_name], 'A sign-up\'s one name is the legal name, and the display name a copy of it.');
        $this->assertNull($buyer->emergencyContact(), 'The person it makes holds no emergency contact.');
    }

    public function test_a_purchase_whose_event_was_canceled_before_it_is_paid_is_refused_before_any_money_moves(): void
    {
        $event = $this->openClass();
        $started = $this->buy($event, $this->nonmember())->assertStatus(201);
        $canceled = $this->app->make(EventBook::class)->cancel($event, 'The room is closed');
        $this->assertInstanceOf(Event::class, $canceled);

        $this->callOperation('POST', '/api/v1/purchases/'.$started->json('purchase.id').'/checkouts', ['secret' => (string) $started->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $started->json('purchase.id'))], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');
    }

    public function test_a_buyer_under_18_is_named_the_agreement_a_guardian_signs_is_refused_signing_it_and_registers_all_the_same(): void
    {
        $event = $this->openClass(agreementsAsked: true, lines: [['fromAge' => 0, 'line' => AgeLine::NotAtAll], ['fromAge' => 16, 'line' => AgeLine::Alone]]);
        $born = $this->app->make(PersonAges::class)->today()->modify('-16 years')->format('Y-m-d');
        $body = $this->nonmember(['dateOfBirth' => $born]);

        $started = $this->buy($event, $body)->assertStatus(201)
            ->assertJsonPath('purchase.agreements.0.documentId', $this->placeAgreement->public_id)->assertJsonPath('purchase.agreements.0.attendee', 0)
            ->assertJsonPath('purchase.agreements.0.required', false)->assertJsonPath('purchase.agreements.0.guardianSigns', true);
        $id = (string) $started->json('purchase.id');
        $secret = (string) $started->json('secret');

        $this->callOperation('POST', '/api/v1/purchases/'.$id.'/agreementSignatures', ['secret' => $secret, 'documentId' => $this->placeAgreement->public_id, 'versionNumber' => (int) $started->json('purchase.agreements.0.versionNumber'), 'nameAsSigned' => $body['name'], 'attendee' => 0], ['Idempotency-Key' => 'sign-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded')
            ->assertJsonPath('error.message', 'A parent or guardian signs this for a person under 18. You are registered all the same.');
        $this->pay($id, $secret);

        $this->assertNotNull($this->stored(Registration::class)->where('purchase_id', $this->purchase($id)->id)->sole()->confirmed_at, 'Paying registers them.');
    }

    public function test_an_adult_buyer_s_agreement_is_theirs_to_sign(): void
    {
        $event = $this->openClass(agreementsAsked: true);
        $body = $this->nonmember();

        $this->buy($event, $body)->assertStatus(201)->assertJsonPath('purchase.agreements.0.attendee', 0)->assertJsonPath('purchase.agreements.0.guardianSigns', false);
    }
}
