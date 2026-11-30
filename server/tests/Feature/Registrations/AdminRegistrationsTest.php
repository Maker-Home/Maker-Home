<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\Registrations\Registration;

/**
 * What admins do with registrations (docs/design.md EVT-3, ADM-1): registerPersonForEvent registers a
 * person with a reason, at no charge, which confirms at once, or with an invoice left to pay, and never
 * charges anyone's saved method; listEventRegistrations names each person registered with where their
 * registration stands and whether they have signed the agreement, and leaves out a person the caller may not
 * see; and each answers what it declares.
 */
final class AdminRegistrationsTest extends RegistrationsTestCase
{
    public function test_an_admin_registers_a_person_at_no_charge_and_it_is_confirmed_at_once(): void
    {
        [, $as] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        $member = $this->member();
        $event = $this->membersClass(price: 2500);
        $headers = [...$as, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value];
        $body = ['personId' => $member->public_id, 'reason' => 'Helping the instructor set up.', 'withoutCharge' => true];

        $response = $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/registrations', $body, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store');
        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/registrations', $body, $headers)->assertStatus(201);

        $response->assertJsonPath('registrations.0.state', 'confirmed')->assertJsonPath('registrations.0.withoutCharge', true)
            ->assertJsonPath('registrations.0.reason', 'Helping the instructor set up.')->assertJsonPath('charge', null);
        $this->assertSame(1, $this->stored(Registration::class)->where('person_id', $member->id)->count());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
    }

    public function test_an_admin_leaves_an_invoice_to_pay_and_charges_nobodys_saved_method(): void
    {
        [$admin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        $member = $this->member();

        $registration = $this->registrations->byAdmin($this->membersClass(price: 2500), $member, $admin, false);

        $this->assertNull($registration->confirmed_at);
        $this->assertNotNull($registration->invoice_id);
        $this->assertSame($member->id, $this->stored(Invoice::class)->whereKey($registration->invoice_id)->value('payer_person_id'));
        $this->assertSame(0, $this->stored(Charge::class)->whereIn('person_id', [$member->id, $admin->id])->count());
    }

    public function test_a_person_not_on_file_or_not_seen_is_unknown_and_a_caller_without_the_permission_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        [, $blind] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::EventsEventRegistrationCancel]);
        [, $member] = $this->signedIn(person: $this->member());
        $person = $this->member();
        $event = $this->membersClass();
        $path = '/api/v1/events/'.$event->public_id.'/registrations';
        $body = ['personId' => $person->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => true];

        $nobody = $this->callOperation('POST', $path, [...$body, 'personId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $path, $body, $blind)->assertStatus(422)->assertJsonPath('error', $nobody->json('error'));
        $this->callOperation('POST', $path, $body, $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $path, [...$body, 'price' => 0], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $person->id)->count());
    }

    public function test_the_list_of_who_is_registered_names_each_with_their_state_and_agreement_to_every_reader_of_registrations(): void
    {
        [$admin, $as] = $this->signedIn([Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel, Permission::EventsEventRosterView]);
        [, $blind] = $this->signedIn([Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::EventsEventRosterView]);
        $event = $this->membersClass(seats: 4, price: 0);
        $signed = $this->member();
        $this->registrations->registered($event, $signed);
        $another = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $another);
        $this->signAgreement($another);
        $this->registrations->byAdmin($event, $another, $admin);

        $response = $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $response->assertJsonCount(2, 'items')->assertJsonPath('items.0.person.id', $signed->public_id)->assertJsonPath('items.0.person.name', $signed->display_name)
            ->assertJsonPath('items.0.state', 'confirmed')->assertJsonPath('items.0.toSign', []);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $blind)->assertStatus(200)->assertJsonCount(2, 'items')->assertJsonPath('items.0.person.name', $signed->display_name);
    }
}
