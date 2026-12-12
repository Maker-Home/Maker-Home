<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\People\AddressOnFile;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\EventGround\AgeLine;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Models\Agreements\AgreementSignature;
use App\Models\Events\Event;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\EventPurchase;
use App\Models\Registrations\Registration;
use App\Models\SignIn\SignInSession;
use App\Services\Registrations\EventPurchaseNotices;
use App\Services\Registrations\RegistrationLinks;
use App\Support\People\NewPerson;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The two links of a nonmember's confirmation (docs/design.md EVT-4, D214, SEC-16, SEC-32): the press of
 * the button that proves the address answers what came of it. Where nobody is on file it gives a first
 * sign-in address (`created`); where one record is (`linked`), the registrations are that record's and
 * nothing typed is written into it; where the buyer's address is no longer the purchase's, nothing is
 * marked (`notLinked`). The press takes no tag, and a second press answers the first and does nothing. The
 * link that manages a registration names nobody before the press, and reads and cancels its registration
 * after a link and after an admin's merge.
 */
final class RegistrationAddressTest extends EventPurchasesTestCase
{
    public function test_where_nobody_is_on_file_the_press_with_no_tag_gives_a_first_sign_in_address_and_a_second_press_answers_the_same(): void
    {
        $event = $this->openClass();
        [$purchase, $text, $body] = $this->paidBy($event, $this->nonmember());
        $buyer = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $token = $this->exchanged($this->secretIn($text, RegistrationLinks::CONFIRM_ADDRESS_PATH));
        $registration = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();
        $path = '/api/v1/eventRegistrations/'.$registration->public_id.'/confirmAddress';

        $this->assertNull($this->app->make(SignInAddressRepository::class)->findForPerson($buyer), 'Opening the link changes nothing.');
        $this->assertNull($registration->address_confirmed_at);
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $token)->assertStatus(403);

        // The link's token draws no version of the registration, so the press is asked no tag.
        $first = $this->callOperation('POST', $path, null, $token)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('account', 'created');
        $this->assertSame(['confirmedAt', 'account'], array_keys((array) $first->json()), 'It names nobody.');

        $proven = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertNotNull($proven->address_confirmed_at);
        $this->assertSame($proven->address_confirmed_at->format('Y-m-d\TH:i:s'), substr((string) $first->json('confirmedAt'), 0, 19), 'When it was first proven.');
        $this->assertSame($body['email'], $this->app->make(SignInAddressRepository::class)->findForPerson($buyer)?->value, 'The address is the buyer\'s sign-in address now.');
        $this->assertNotNull($this->app->make(PersonRepository::class)->getEmail($buyer)?->confirmed_at, 'The email is confirmed.');

        $this->callOperation('POST', $path, null, $token)->assertStatus(200)->assertJsonPath('account', 'created')->assertJsonPath('confirmedAt', $first->json('confirmedAt'));
        $this->assertEquals($proven->address_confirmed_at, $this->stored(Registration::class)->whereKey($registration->id)->sole()->address_confirmed_at, 'A second press changes nothing.');
        $this->assertSame('created', $this->stored(EventPurchase::class)->where('purchase_id', $purchase->id)->sole()->address_outcome?->value, 'What it gave is kept.');
    }

    public function test_where_one_record_is_on_file_the_registration_is_its_and_nothing_typed_is_written_into_it(): void
    {
        $event = $this->openClass(seats: 4, agreementsAsked: true, lines: [['fromAge' => 0, 'line' => AgeLine::WithGuardian]]);
        $holder = $this->people->withSignIn();
        $address = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($holder)?->value;
        $born = $this->app->make(PersonAges::class)->today();
        $typed = [
            'dateOfBirth' => $born->modify('-40 years')->format('Y-m-d'),
            'children' => [['name' => 'Sample Child', 'dateOfBirth' => $born->modify('-10 years')->format('Y-m-d')]],
        ];
        $stranger = $this->buy($event, $this->nonmember($typed))->assertStatus(201);
        $body = $this->nonmember(['email' => $address, ...$typed]);
        $known = $this->buy($event, $body)->assertStatus(201);
        $this->assertSame(array_keys((array) $stranger->json('purchase')), array_keys((array) $known->json('purchase')), 'The same answer whatever is on file.');
        $this->assertStringNotContainsString($holder->display_name, (string) $known->getContent(), 'Nothing of the record on file is shown.');
        $id = (string) $known->json('purchase.id');
        $secret = (string) $known->json('secret');
        $version = (int) $known->json('purchase.agreements.0.versionNumber');
        foreach ([0, 1] as $attendee) {
            $this->callOperationFromRead('POST', '/api/v1/purchases/'.$id.'/agreementSignatures', ['secret' => $secret, 'documentId' => $this->placeAgreement->public_id, 'versionNumber' => $version, 'nameAsSigned' => $body['name'], 'attendee' => $attendee], ['Idempotency-Key' => 'sign-'.$this->unknownId()->value])->assertStatus(200);
        }
        $this->pay($id, $secret);
        $purchase = $this->purchase($id);
        $this->runConfirmations($id);
        $text = implode(' ', $this->notifier->to(EventPurchaseNotices::CONFIRMED, $address)[0]->values());
        [$own, $child] = array_values($this->stored(Registration::class)->where('purchase_id', $purchase->id)->orderBy('id')->get()->all());
        $manage = $this->exchanged($this->secretIn($text, RegistrationLinks::MANAGE_PATH));
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$own->public_id, headers: $manage)->assertStatus(200)->assertJsonPath('person', null);

        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$own->public_id.'/confirmAddress', null, $this->exchanged($this->secretIn($text, RegistrationLinks::CONFIRM_ADDRESS_PATH)))
            ->assertStatus(200)->assertJsonPath('account', 'linked');

        $buyer = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $this->assertFalse($buyer->isMerged(), 'No merge is made.');
        $this->assertNull($this->app->make(PersonRepository::class)->getEmail($buyer)?->confirmed_at, 'The buyer\'s email is not confirmed.');
        $this->assertNull($this->app->make(SignInAddressRepository::class)->findForPerson($buyer), 'Nor is it given as a sign-in address.');
        $own = $this->stored(Registration::class)->whereKey($own->id)->sole();
        $child = $this->stored(Registration::class)->whereKey($child->id)->sole();
        $this->assertSame([$holder->id, $holder->id], [$own->person_id, $own->registered_by_person_id], 'The buyer\'s seat is the record on file\'s.');
        $this->assertNotSame($holder->id, $child->person_id, 'The child stays the child typed.');
        $this->assertSame($holder->id, $child->registered_by_person_id);
        $kept = $this->stored(Person::class)->whereKey($holder->id)->sole();
        $this->assertEquals($holder->date_of_birth, $kept->date_of_birth, 'No date of birth is written into the record on file.');
        $this->assertNotSame($body['dateOfBirth'], (string) $kept->date_of_birth);
        $this->assertSame($holder->emergency_contact_name, $kept->emergency_contact_name, 'Nor an emergency contact.');
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $holder->id)->count(), 'Nor a signature.');
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('guardian_person_id', $holder->id)->count(), 'Nor a signature as a guardian.');
        $this->assertFalse($this->app->make(AgreementRepository::class)->isCurrent($kept, $this->placeAgreement, $this->at(10)), 'The record on file is not current in the agreement.');
        $this->assertSame($body['dateOfBirth'], (string) $buyer->date_of_birth, 'What was typed stays on the record the purchase made.');

        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$own->public_id, headers: $manage)->assertStatus(200)->assertJsonPath('person.id', $holder->public_id);
        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$own->public_id.'/cancel', [], [...$manage, 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value])
            ->assertStatus(200)->assertJsonPath('registration.state', 'canceled')->assertJsonPath('givenBack.amount', 4000);
    }

    public function test_a_record_the_move_brought_holding_the_address_is_on_file_and_keeps_it(): void
    {
        $event = $this->openClass(seats: 4);
        $address = 'brought-'.bin2hex(random_bytes(4)).'@example.org';
        $records = $this->app->make(PersonRepository::class);
        $brought = DB::transaction(static fn (): Person => $records->create(new NewPerson('Sample Brought', email: $address, emailConfirmed: true)));
        DB::transaction(static function () use ($brought): void {
            $source = new PluginRecord(['name' => 'Source'.bin2hex(random_bytes(4)), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.bin2hex(random_bytes(5)), 'person_id' => $brought->id]))->save();
        });
        [$purchase, $text] = $this->paidBy($event, $this->nonmember(['email' => $address]));
        $registration = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();

        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/confirmAddress', null, $this->exchanged($this->secretIn($text, RegistrationLinks::CONFIRM_ADDRESS_PATH)))
            ->assertStatus(200)->assertJsonPath('account', 'linked');

        $this->assertSame($brought->id, $this->stored(Registration::class)->whereKey($registration->id)->sole()->person_id, 'The seat is the brought record\'s.');
        $buyer = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $this->assertNull($this->app->make(SignInAddressRepository::class)->findForPerson($buyer), 'The buyer is not given the address.');
        $this->assertSame([$brought->id], array_map(static fn (Person $person): int => $person->id, $this->app->make(AddressOnFile::class)->listByEmail($address)), 'The address is still the brought record\'s.');
    }

    public function test_a_buyer_whose_address_an_admin_changed_is_not_linked_and_nothing_is_marked(): void
    {
        $event = $this->openClass(seats: 4);
        [$purchase, $text] = $this->paidBy($event, $this->nonmember());
        $buyer = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $records = $this->app->make(PersonRepository::class);
        DB::transaction(static fn (): Person|Refusal => $records->updateDetails($buyer, new UpdateDetailsRequest(changesEmail: true, email: 'another-'.bin2hex(random_bytes(4)).'@example.org')));
        $registration = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();
        $token = $this->exchanged($this->secretIn($text, RegistrationLinks::CONFIRM_ADDRESS_PATH));
        $path = '/api/v1/eventRegistrations/'.$registration->public_id.'/confirmAddress';

        $this->callOperationFromRead('POST', $path, null, $token)->assertStatus(200)->assertJsonPath('account', 'notLinked')->assertJsonPath('confirmedAt', null);
        $this->callOperationFromRead('POST', $path, null, $token)->assertStatus(200)->assertJsonPath('account', 'notLinked')->assertJsonPath('confirmedAt', null);

        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->address_confirmed_at, 'Nothing is marked.');
        $this->assertNull($this->app->make(SignInAddressRepository::class)->findForPerson($buyer), 'No sign-in address is given.');
    }

    public function test_the_manage_token_works_on_after_an_admins_merge_and_a_browser_of_the_record_merged_away_is_ended(): void
    {
        $event = $this->openClass(seats: 4);
        $holder = $this->people->withSignIn();
        $address = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($holder)?->value;
        [$purchase, $text] = $this->paidBy($event, $this->nonmember(['email' => $address]));
        $registration = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();
        $manage = $this->exchanged($this->secretIn($text, RegistrationLinks::MANAGE_PATH));
        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/confirmAddress', null, $this->exchanged($this->secretIn($text, RegistrationLinks::CONFIRM_ADDRESS_PATH)))
            ->assertStatus(200)->assertJsonPath('account', 'linked');
        $browser = $this->callers->signedIn($holder)['session'];
        $other = $this->people->withSignIn();

        $merged = $this->app->make(PersonMerger::class)->merge($other, $holder, $other);

        $this->assertInstanceOf(Person::class, $merged);
        $this->assertFalse($this->app->make(SignInSessionRepository::class)->isLive($this->stored(SignInSession::class)->whereKey($browser->id)->sole()), 'The browser of the record merged away is ended.');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $manage)->assertStatus(200)->assertJsonPath('person.id', $other->public_id);
        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', [], [...$manage, 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value])
            ->assertStatus(200)->assertJsonPath('registration.state', 'canceled');
    }

    public function test_the_link_that_manages_a_registration_names_nobody_before_the_press_and_reaches_no_other(): void
    {
        $event = $this->openClass(seats: 4);
        [$purchase, $text] = $this->paidBy($event, $this->nonmember());
        [$otherPurchase] = $this->paidBy($event, $this->nonmember());
        $mine = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();
        $other = $this->stored(Registration::class)->where('purchase_id', $otherPurchase->id)->sole();
        $token = $this->exchanged($this->secretIn($text, RegistrationLinks::MANAGE_PATH));
        $buyer = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();

        $read = $this->callOperation('GET', '/api/v1/eventRegistrations/'.$mine->public_id, headers: $token)->assertStatus(200)
            ->assertJsonPath('id', $mine->public_id)->assertJsonPath('state', 'confirmed')->assertJsonPath('registeredBy', null)->assertJsonPath('person', null)->assertJsonPath('mayCancel', true)
            ->assertHeader('Cache-Control', 'no-store');
        $this->assertStringNotContainsString($buyer->display_name, (string) $read->getContent(), 'The name typed is not shown before the press.');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$other->public_id, headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$other->public_id.'/cancel', [], [...$token, 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$mine->public_id.'/confirmAddress', null, $token)->assertStatus(403);

        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$mine->public_id.'/confirmAddress', null, $this->exchanged($this->secretIn($text, RegistrationLinks::CONFIRM_ADDRESS_PATH)))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$mine->public_id, headers: $token)->assertStatus(200)->assertJsonPath('person.name', $buyer->display_name);

        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$mine->public_id.'/cancel', [], [...$token, 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value])
            ->assertStatus(200)->assertJsonPath('registration.state', 'canceled')->assertJsonPath('registration.mayCancel', false);
        $this->assertNull($this->stored(Registration::class)->whereKey($other->id)->sole()->canceled_at);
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
