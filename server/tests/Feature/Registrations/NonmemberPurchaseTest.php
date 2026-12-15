<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRepository;
use App\Enums\Purchases\PurchaseState;
use App\Enums\Sessions\AgeLine;
use App\Models\Agreements\AgreementSignature;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Purchases\Purchases;
use App\Services\Registrations\RegistrationLinks;
use App\Services\Registrations\SessionPurchaseNotices;
use App\Services\Sessions\SessionRepository;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Sessions\SeatsTaken;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Purchases\ShownPurchaseTotal;
use Tests\Support\TableText;

/**
 * A nonmember registers and pays for a class (docs/design.md EVT-4, EVT-6, AGE-6, R419): the purchase
 * holds the seat until its time and then lets it go with nothing run; a payment that fails makes nobody;
 * the payment makes the person, the registration and one invoice; a parent registers a child and signs the
 * agreement for both; a free event is completed with no checkout; and the confirmation carries nothing typed.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class NonmemberPurchaseTest extends SessionPurchasesTestCase
{
    public function test_a_nonmember_pays_and_one_person_one_registration_and_one_invoice_are_made(): void
    {
        $session = $this->openClass(seats: 3, nonmember: 4000, member: 2500, materials: 500);
        $body = $this->nonmember();
        $peopleBefore = $this->stored(Person::class)->count();

        $started = $this->buy($session, $body)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('purchase.type', 'registration')->assertJsonPath('purchase.state', 'open')
            ->assertJsonPath('purchase.quantity', 1)->assertJsonPath('purchase.price.total.amount', 4500)
            ->assertJsonPath('purchase.subject.id', $session->public_id);
        $id = (string) $started->json('purchase.id');
        $secret = (string) $started->json('secret');
        $this->assertSame($peopleBefore, $this->stored(Person::class)->count(), 'Nobody is made before the payment.');
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count(), 'No registration is made before the payment.');
        $this->assertSame([$session->id => 1], $this->app->make(SeatsTaken::class)->of([$session->id]), 'The open purchase holds its seat.');

        $this->pay($id, $secret);

        $purchase = $this->purchase($id);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($purchase));
        $this->assertSame($peopleBefore + 1, $this->stored(Person::class)->count(), 'One person is made.');
        $buyer = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $this->assertSame($body['name'], $buyer->display_name);
        $this->assertSame($body['email'], $this->app->make(PersonRepository::class)->getEmail($buyer)?->value);
        $this->assertNull($this->app->make(PersonRepository::class)->getEmail($buyer)?->confirmed_at, 'The address typed is not confirmed.');
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->sole();
        $this->assertSame($buyer->id, $registration->person_id);
        $this->assertSame($buyer->id, $registration->registered_by_person_id);
        $this->assertSame($purchase->id, $registration->purchase_id);
        $this->assertSame('nonmember', $registration->price_for->value);
        $this->assertSame(4000, $registration->price_amount);
        $this->assertNotNull($registration->confirmed_at, 'The payment confirms it.');
        $this->assertSame($purchase->invoice_id, $registration->invoice_id);
        $invoice = $this->stored(Invoice::class)->whereKey($purchase->invoice_id)->sole();
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $buyer->id)->count(), 'One invoice.');
        $this->assertSame($buyer->id, $invoice->payer_person_id);
        $this->assertSame(1, $this->stored(Payment::class)->where('payer_person_id', $buyer->id)->count());
        $this->assertSame([$session->id => 1], $this->app->make(SeatsTaken::class)->of([$session->id]), 'The seat is the registration\'s now, counted once.');
        $this->assertSame([], $this->noticesFor($registration->public_id), 'No notice of its own: the purchase\'s confirmation tells the buyer.');

        $this->assertSame(1, $this->runConfirmations($id));
        $sent = $this->notifier->to(SessionPurchaseNotices::CONFIRMED, $body['email']);
        $this->assertCount(1, $sent);
        $text = implode(' ', $sent[0]->values());
        $this->assertStringNotContainsString($body['name'], $text, 'The first message carries nothing typed.');
        $this->assertStringContainsString('Sample class for anyone', $text, 'It carries the event\'s own facts.');
        $this->assertNotSame('', $this->secretIn($text, RegistrationLinks::MANAGE_PATH));
        $this->assertNotSame('', $this->secretIn($text, RegistrationLinks::CONFIRM_ADDRESS_PATH));
        $this->assertTrue(TableText::anyHolds(['people'], $body['name']), 'The search looks where the name is kept.');
        $this->assertFalse(TableText::anyHolds(['jobs', 'audit_entries', 'hook_outbox', 'purchases', 'purchase_lines'], $body['name']), 'No job, audit entry, hook or purchase carries the name typed.');
    }

    public function test_a_held_seat_counts_until_its_end_and_then_lets_go_with_nothing_run(): void
    {
        $session = $this->openClass(seats: 1);
        $this->buy($session, $this->nonmember())->assertStatus(201);

        $this->assertSame([$session->id => 1], $this->app->make(SeatsTaken::class)->of([$session->id]));
        $this->buy($session, $this->nonmember())->assertStatus(409)->assertJsonPath('error.code', 'sessionFull');

        $this->travelTo(CarbonImmutable::now()->addSeconds(RegistrationSettings::DEFAULT_SEAT_HOLD_SECONDS + 1));

        $this->assertSame([$session->id => 0], $this->app->make(SeatsTaken::class)->of([$session->id]), 'Its time over, the seat is free with no job run.');
        $this->buy($session, $this->nonmember())->assertStatus(201);
    }

    public function test_a_payment_that_fails_makes_nobody_and_the_same_purchase_takes_a_second_try(): void
    {
        $session = $this->openClass(seats: 2);
        $started = $this->buy($session, $this->nonmember())->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $secret = (string) $started->json('secret');
        $peopleBefore = $this->stored(Person::class)->count();

        [$checkoutId, $checkoutSecret] = $this->pay($id, $secret, 'declined');

        $this->assertSame($peopleBefore, $this->stored(Person::class)->count(), 'A decline makes no person.');
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count(), 'A decline makes no registration.');
        $this->assertNull($this->purchase($id)->invoice_id, 'A decline makes no invoice.');

        $this->callOperation('POST', '/api/v1/checkouts/'.$checkoutId.'/retry', ['secret' => $checkoutSecret])->assertStatus(200);
        $this->completeCheckout($checkoutId, $checkoutSecret)->assertStatus(202);
        $this->work();

        $this->assertSame(1, $this->stored(Registration::class)->where('session_id', $session->id)->whereNotNull('confirmed_at')->count());
        $this->assertSame($peopleBefore + 1, $this->stored(Person::class)->count());
    }

    #[Group('slow')]
    public function test_a_charge_not_settled_keeps_the_seat_past_the_hold_and_the_registration_is_made_when_it_settles(): void
    {
        $session = $this->openClass(seats: 1);
        $started = $this->buy($session, $this->nonmember())->assertStatus(201);
        $id = (string) $started->json('purchase.id');

        $this->pay($id, (string) $started->json('secret'), 'pending');
        $this->travelTo(CarbonImmutable::now()->addSeconds(RegistrationSettings::DEFAULT_SEAT_HOLD_SECONDS + 60));

        $this->assertSame(PurchaseState::Open, $this->app->make(Purchases::class)->stateOf($this->purchase($id)), 'A charge not settled keeps it open.');
        $this->assertSame([$session->id => 1], $this->app->make(SeatsTaken::class)->of([$session->id]), 'Its seat stays held.');
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count());

        $checkout = $this->stored(Checkout::class)->where('purchase_id', $this->purchase($id)->id)->sole();
        $this->provider->settle((string) $checkout->charge_reference, new \DateTimeImmutable);
        $this->settle();
        $this->work();

        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($this->purchase($id)));
        $this->assertSame(1, $this->stored(Registration::class)->where('session_id', $session->id)->whereNotNull('confirmed_at')->count());
        $this->assertSame([$session->id => 1], $this->app->make(SeatsTaken::class)->of([$session->id]));
    }

    public function test_a_parent_registers_a_child_and_signs_the_agreement_for_both_on_one_invoice(): void
    {
        $session = $this->openClass(seats: 4, nonmember: 3000, agreementsAsked: true, lines: [['fromAge' => 0, 'line' => AgeLine::WithGuardian]]);
        $born = $this->app->make(PersonAges::class)->today();
        $body = $this->nonmember([
            'dateOfBirth' => $born->modify('-40 years')->format('Y-m-d'),
            'children' => [['name' => 'Sample Child', 'dateOfBirth' => $born->modify('-10 years')->format('Y-m-d')]],
        ]);
        $this->buy($session, $this->nonmember(['dateOfBirth' => $born->modify('-40 years')->format('Y-m-d'), 'children' => [['name' => 'Sample Child', 'dateOfBirth' => $born->modify('-10 years')->format('Y-m-d')]], 'attends' => false]))
            ->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded');

        $started = $this->buy($session, $body)->assertStatus(201)->assertJsonPath('purchase.quantity', 2)
            ->assertJsonPath('purchase.agreements.0.attendee', 0)->assertJsonPath('purchase.agreements.0.required', false)
            ->assertJsonPath('purchase.agreements.1.attendee', 1);
        $id = (string) $started->json('purchase.id');
        $secret = (string) $started->json('secret');
        $version = (int) $started->json('purchase.agreements.0.versionNumber');
        foreach ([0, 1] as $attendee) {
            $this->callOperation('POST', '/api/v1/purchases/'.$id.'/agreementSignatures', ['secret' => $secret, 'documentId' => $this->placeAgreement->public_id, 'versionNumber' => $version, 'nameAsSigned' => $body['name'], 'attendee' => $attendee], ['Idempotency-Key' => 'sign-'.$this->unknownId()->value])
                ->assertStatus(200)->assertJsonPath('agreements.'.$attendee.'.signed', true);
        }

        $this->pay($id, $secret);

        $purchase = $this->purchase($id);
        $registrations = array_values($this->stored(Registration::class)->where('purchase_id', $purchase->id)->orderBy('id')->get()->all());
        $this->assertCount(2, $registrations, 'Two registrations.');
        $parent = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $child = $this->stored(Person::class)->whereKey($registrations[1]->person_id)->sole();
        $this->assertSame('Sample Child', $child->display_name);
        $this->assertSame([$parent->id], array_map(static fn (Person $guardian): int => $guardian->id, $this->app->make(GuardianshipRepository::class)->getGuardians($child)), 'The parent is the child\'s guardian on record.');
        $this->assertSame($parent->id, $registrations[1]->registered_by_person_id);
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $parent->id)->count(), 'One invoice.');
        $this->assertSame(2, $this->stored(Registration::class)->where('purchase_id', $purchase->id)->whereNotNull('confirmed_at')->count());
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('person_id', $parent->id)->count(), 'The parent signed for themselves.');
        $signed = $this->stored(AgreementSignature::class)->where('person_id', $child->id)->sole();
        $this->assertSame($parent->id, $signed->guardian_person_id, 'The parent signed for the child as their guardian.');
        $this->assertNull($child->emergencyContact(), 'A class sign-up asks no emergency contact, so the child holds none.');
        $this->assertNull($parent->emergencyContact(), 'Nor does the parent.');
    }

    public function test_a_free_event_is_completed_with_no_checkout_and_no_invoice_and_a_fifth_free_seat_from_one_address_is_refused(): void
    {
        $session = $this->openClass(seats: 10, nonmember: 0, member: 0);
        $started = $this->buy($session, $this->nonmember())->assertStatus(201)->assertJsonPath('purchase.price.total.amount', 0);
        $id = (string) $started->json('purchase.id');

        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$id.'/complete', ['secret' => (string) $started->json('secret')], ['Idempotency-Key' => 'complete-'.$this->unknownId()->value])
            ->assertStatus(200)->assertJsonPath('state', 'completed');

        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->sole();
        $this->assertNotNull($registration->confirmed_at, 'Nothing to pay confirms it at once.');
        $this->assertNull($registration->invoice_id);
        $this->assertNull($this->purchase($id)->invoice_id, 'No invoice.');
        $this->assertSame(1, $this->runConfirmations($id), 'The buyer is told.');
        $this->buy($session, $this->nonmember())->assertStatus(201);
        $this->buy($session, $this->nonmember())->assertStatus(201);
        $this->buy($session, $this->nonmember())->assertStatus(201);
        $this->buy($session, $this->nonmember())->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_an_event_canceled_while_the_charge_is_out_makes_the_registration_and_cancels_it_with_everything_given_back(): void
    {
        $session = $this->openClass(seats: 2, nonmember: 3500);
        $started = $this->buy($session, $this->nonmember())->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $begun = $this->callOperation('POST', '/api/v1/purchases/'.$id.'/checkouts', ['secret' => (string) $started->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $id)], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(201);
        $this->completeCheckout((string) $begun->json('checkout.id'), (string) $begun->json('secret'))->assertStatus(202);

        $canceled = DB::transaction(fn (): object => $this->app->make(SessionRepository::class)->cancel($session, 'The instructor is ill'));
        $this->assertInstanceOf(Session::class, $canceled);
        $this->work();

        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->sole();
        $this->assertNotNull($registration->canceled_at, 'It is made and canceled.');
        $this->assertNotNull($registration->refund_order_id, 'Everything is given back.');
        $this->assertSame(1, $this->stored(RefundOrder::class)->whereKey($registration->refund_order_id)->count());
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($this->purchase($id)));
    }
}
