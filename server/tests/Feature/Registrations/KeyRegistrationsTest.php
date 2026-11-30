<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\EventGround\AgeLine;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledEvent;
use App\Models\Events\Event;
use App\Models\Ledger\Invoice;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Audit\MigrationWindow;
use App\Services\Events\EventBook;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Registrations\RegistrationNotices;
use App\Support\Events\EventsForMembers;
use App\Support\Hooks\HookAnnouncement;
use App\Support\IntegrationKeys\MadeKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * An integration key registers a person for an event (docs/design.md EVT-3, API-22, PRM-12): a key given
 * the permission to manage registrations, and that may see the person, registers them as an admin does,
 * and the registration records the key as who registered it, with the key as the audit entry's actor. A
 * repeat makes one. A key without the permission is refused, and one that may not see the person is told
 * of no person. A key is held to every check an admin is, the audience, the seats and the age line among
 * them (the block from registering is the no-shows' tests', the waiting list the waiting list's). With a
 * price, the person is left an invoice and nobody is charged. An event canceled by no person cancels a
 * key's registrations naming nobody as their canceler or as the voider of what was owed, and refunds and
 * tells the person. The key that registered is given only to a reader who may see integration keys. A
 * person's token registers as its owner, a key beside a person's token registers as that person, and a
 * personal token's scope shuts it out. Until the migration that keeps the key has run, a key alone is
 * refused and a person's registration is taken. Who registers a person, so each protection has its test.
 */
final class KeyRegistrationsTest extends AttendanceTestCase
{
    public function test_a_key_registers_a_person_and_the_registration_and_its_audit_entry_name_the_key(): void
    {
        $made = $this->key([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView, Permission::EventsEventRegistrationCancel]);
        $member = $this->member();
        $event = $this->membersClass(price: 2500);
        $headers = ['MH-Integration-Key' => $made->text->text(), 'Idempotency-Key' => 'key-'.$this->unknownId()->value];
        $body = ['personId' => $member->public_id, 'reason' => 'Signed up at the open house.', 'withoutCharge' => true];

        $response = $this->register($event, $body, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store');
        $this->register($event, $body, $headers)->assertStatus(201)->assertJsonPath('registrations.0.id', $response->json('registrations.0.id'));

        $response->assertJsonPath('registrations.0.state', 'confirmed')->assertJsonPath('registrations.0.person.id', $member->public_id)
            ->assertJsonPath('registrations.0.registeredBy', null)->assertJsonPath('registrations.0.registeredByIntegrationKey.id', $made->key->public_id);
        $stored = $this->stored(Registration::class)->where('person_id', $member->id)->sole();
        $this->assertSame([null, $made->key->id], [$stored->registered_by_person_id, $stored->registered_by_integration_key_id]);
        $entry = DB::table('audit_entries')->where('record_public_id', $stored->public_id)->orderBy('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id]);
    }

    public function test_the_key_that_registered_is_named_by_a_registration_and_never_by_the_roster(): void
    {
        $seeing = $this->key([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView, Permission::EventsEventRegistrationCancel]);
        $unseeing = $this->key([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        $event = $this->aClass();
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $member = $this->member();
        $other = $this->member();
        $body = ['reason' => 'A sample reason.', 'withoutCharge' => true];
        $this->register($event, [...$body, 'personId' => $member->public_id], $this->as($seeing))->assertStatus(201)->assertJsonPath('registrations.0.registeredByIntegrationKey.id', $seeing->key->public_id);
        $this->register($event, [...$body, 'personId' => $other->public_id], $this->as($unseeing))->assertStatus(201)->assertJsonPath('registrations.0.registeredByIntegrationKey.id', $unseeing->key->public_id);
        $stored = $this->stored(Registration::class)->where('person_id', $member->id)->sole();
        [, $admin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView, Permission::EventsEventRegistrationCancel]);
        [, $own] = $this->signedIn(person: $member);
        [, $instructor] = $this->signedIn(person: $teacher);

        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$stored->public_id, headers: $own)->assertStatus(200)->assertJsonPath('registeredBy', null)->assertJsonPath('registeredByIntegrationKey.id', $seeing->key->public_id);
        $roster = $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $instructor)->assertStatus(200)->assertJsonCount(2, 'items');
        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$stored->public_id.'/cancel', ['reason' => 'Moved to another night.'], $admin)->assertStatus(200)
            ->assertJsonPath('registration.registeredByIntegrationKey.id', $seeing->key->public_id);
        foreach ([0, 1] as $row) {
            $roster->assertJsonMissingPath("items.{$row}.registeredByIntegrationKey");
        }
    }

    public function test_a_key_without_the_permission_is_refused_and_one_that_may_not_see_the_person_is_told_of_nobody(): void
    {
        $unable = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $blind = $this->key([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::EventsEventRegistrationCancel]);
        $member = $this->member();
        $event = $this->membersClass();
        $body = ['personId' => $member->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => true];

        $this->register($event, $body, $this->as($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $nobody = $this->register($event, [...$body, 'personId' => $this->unknownId()->value], $this->as($blind))->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->register($event, $body, $this->as($blind))->assertStatus(422)->assertJsonPath('error', $nobody->json('error'));
        $this->assertSame(0, $this->stored(Registration::class)->where('event_id', $event->id)->count());
    }

    public function test_a_key_is_held_to_the_audience_the_seats_and_the_age_line(): void
    {
        $made = $this->key([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        $full = $this->membersClass(seats: 1, price: 0);
        $this->registrations->registered($full, $this->member());
        $start = $this->at(10);
        $young = $this->bornOn(CarbonImmutable::instance($start)->startOfDay()->subYears(15)->toDateTimeImmutable());
        $lines = $this->eventWithAgeLines([['fromAge' => 0, 'line' => AgeLine::WithGuardian], ['fromAge' => 18, 'line' => AgeLine::Alone]], $start);
        $body = ['reason' => 'A sample reason.', 'withoutCharge' => true];

        $nonmember = $this->people->withSignIn();
        $this->signAgreement($nonmember);
        $words = (new EventsForMembers)->audience()->key->words();

        $this->register($this->membersClass(price: 0), [...$body, 'personId' => $nonmember->public_id], $this->as($made))->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes')
            ->assertJsonPath('error.message', "This event is for {$words}, and {$nonmember->display_name} is not one now. A membership in good standing opens it.");
        $this->register($full, [...$body, 'personId' => $this->member()->public_id], $this->as($made))->assertStatus(409)->assertJsonPath('error.code', 'eventFull');
        $this->register($lines, [...$body, 'personId' => $young->public_id], $this->as($made))->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded');
        $this->assertSame(0, $this->stored(Registration::class)->whereNotNull('registered_by_integration_key_id')->whereIn('event_id', [$full->id, $lines->id])->count());
    }

    public function test_with_a_price_a_key_leaves_the_person_an_invoice_and_charges_nobody(): void
    {
        $made = $this->key([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        $member = $this->member();
        $event = $this->membersClass(price: 2500);

        $response = $this->register($event, ['personId' => $member->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => false], $this->as($made))->assertStatus(201);

        $response->assertJsonPath('registrations.0.state', 'awaitingPayment')->assertJsonPath('charge', null);
        $stored = $this->stored(Registration::class)->where('person_id', $member->id)->sole();
        $this->assertSame($member->id, $this->stored(Invoice::class)->whereKey($stored->invoice_id)->value('payer_person_id'));
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_an_event_canceled_by_no_person_cancels_a_keys_registrations_naming_nobody_and_refunds_and_tells_the_person(): void
    {
        $made = $this->key([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        $paid = $this->member();
        $owing = $this->member();
        $event = $this->membersClass(price: 2500);
        $body = ['reason' => 'A sample reason.', 'withoutCharge' => false];
        $this->register($event, [...$body, 'personId' => $paid->public_id], $this->as($made))->assertStatus(201);
        $this->register($event, [...$body, 'personId' => $owing->public_id], $this->as($made))->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('person_id', $paid->id)->sole();
        $unpaid = $this->stored(Registration::class)->where('person_id', $owing->id)->sole();
        [, $own] = $this->signedIn(person: $paid);
        $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole();
        $this->payInvoiceFromRead($invoice->public_id, [...$own, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(202);
        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->confirmed_at);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($event, 'The instructor is ill.'));

        $this->app->make(CancelRegistrationsOfCanceledEvent::class)->handle(new HookAnnouncement($this->unknownId(), HookName::EventCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $event->public_id], [], [], null, null, null));

        foreach ([$registration, $unpaid] as $one) {
            $stored = $this->stored(Registration::class)->whereKey($one->id)->sole();
            $this->assertNotNull($stored->canceled_at);
            $this->assertNull($stored->canceled_by_person_id, 'Nobody is named as having canceled it.');
            $this->assertContains(RegistrationNotices::CANCELED, $this->noticesFor($stored->public_id), 'The person is told.');
        }
        $this->assertSame(2500, (int) $this->stored(RefundOrder::class)->where('person_id', $paid->id)->sole()->amount);
        $voids = DB::table('invoice_adjustments')->whereIn('invoice_line_id', DB::table('invoice_lines')->select('id')->where('invoice_id', $unpaid->invoice_id))->where('type', 'void')->get();
        $this->assertNotEmpty($voids, 'What was owed is voided.');
        foreach ($voids as $void) {
            $this->assertNull($void->made_by_person_id, 'Nobody is named as having voided it.');
        }
    }

    public function test_a_persons_token_registers_as_its_owner_a_key_beside_it_as_that_person_and_a_personal_token_is_shut_out(): void
    {
        [$admin, $as] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        $made = $this->key([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        $first = $this->member();
        $second = $this->member();
        $event = $this->membersClass();
        $body = ['reason' => 'A sample reason.', 'withoutCharge' => true];

        $this->register($event, [...$body, 'personId' => $first->public_id], [...$as, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])->assertStatus(201)
            ->assertJsonPath('registrations.0.registeredBy.id', $admin->public_id)->assertJsonPath('registrations.0.registeredByIntegrationKey', null);
        $this->register($event, [...$body, 'personId' => $second->public_id], [...$as, ...$this->as($made)])->assertStatus(201)
            ->assertJsonPath('registrations.0.registeredBy.id', $admin->public_id)->assertJsonPath('registrations.0.registeredByIntegrationKey', null);

        foreach ([$first, $second] as $person) {
            $stored = $this->stored(Registration::class)->where('person_id', $person->id)->sole();
            $this->assertSame([$admin->id, null], [$stored->registered_by_person_id, $stored->registered_by_integration_key_id]);
        }
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_registration_is_taken(): void
    {
        $made = $this->key([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        [$admin, $as] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        $first = $this->member();
        $second = $this->member();
        $event = $this->membersClass();
        $body = ['reason' => 'A sample reason.', 'withoutCharge' => true];
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE event_registrations DROP COLUMN registered_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->register($event, [...$body, 'personId' => $first->public_id], $this->as($made))->assertStatus(503)
                ->assertJsonPath('error.code', 'unavailable')->assertJsonPath('error.message', "You can't register people with an integration key until the update finishes.");
            $this->register($event, [...$body, 'personId' => $second->public_id], [...$as, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('registrations.0.registeredBy.id', $admin->public_id)
                ->assertJsonPath('registrations.0.registeredByIntegrationKey', null);
            $this->assertSame([0, 1], [$this->stored(Registration::class)->where('person_id', $first->id)->count(), $this->stored(Registration::class)->where('person_id', $second->id)->count()]);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * A key with some permissions, made as the integration keys part makes one, by a maker whose roles
     * give them.
     *
     * @param  list<Permission>  $permissions  What the key is given.
     */
    private function key(array $permissions): MadeKey
    {
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);

        return DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Registrations key '.$this->unknownId()->value, $permissions, null, null, $maker->publicId()));
    }

    /**
     * The headers of a call by a key alone, with an idempotency key of its own.
     *
     * @param  MadeKey  $made  The key.
     * @return array<string, string>
     */
    private function as(MadeKey $made): array
    {
        return ['MH-Integration-Key' => $made->text->text(), 'Idempotency-Key' => 'key-'.$this->unknownId()->value];
    }

    /**
     * Register a person for an event through the API.
     *
     * @param  Event  $event  The event.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function register(Event $event, array $body, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/registrations', $body, $headers);
    }
}
