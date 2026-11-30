<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Permission;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\IntegrationKeys\MadeKey;
use Database\Fixtures\FrontendFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key cancels a registration (docs/design.md EVT-7, PAY-10, API-22, AUD-1): a key given the
 * permission to cancel registrations cancels any as an admin does, and the registration, the refund it
 * orders and confirms, and the void of what was still owed each name the key and no person, with the key
 * as their audit entries' actor. A repeat of the same press cancels once and refunds once. The key is given
 * only to a reader who may see integration keys. A key without the permission is refused and nothing is
 * canceled. A person's cancel is unchanged and names the person, and so does one by a personal token and one
 * by the frontend's key beside a person's token. Until the migration that keeps the key has
 * run, a key is refused and a person's cancel is taken. Money moves, so each protection has its test.
 */
final class KeyCancelRegistrationTest extends RegistrationsTestCase
{
    public function test_a_key_cancels_a_paid_registration_and_the_registration_and_its_refund_name_the_key_once(): void
    {
        $this->freezeTime();
        $member = $this->member();
        $event = $this->membersClass(seats: 2, price: 2500);
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $this->work();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsEventRegistrationCancel, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $headers = KeysAlone::headers($made);

        $first = $this->cancel($registration, $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('registration.state', 'canceled');
        $second = $this->cancel($registration, $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertSame([null, $made->key->id], [$stored->canceled_by_person_id, $stored->canceled_by_integration_key_id]);
        $this->assertSame(1, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count(), 'One refund.');
        $order = $this->stored(RefundOrder::class)->whereKey($stored->refund_order_id)->sole();
        $this->assertSame(2500, $order->amount);
        $this->assertSame([null, $made->key->id, null, $made->key->id], [$order->ordered_by_person_id, $order->ordered_by_integration_key_id, $order->confirmed_by_person_id, $order->confirmed_by_integration_key_id]);
        $this->assertSame('ordered', $order->state->value, 'The key confirms the refund it orders.');
        $this->assertActorIsTheKey($stored->public_id, $made);
        $this->assertActorIsTheKey($order->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'refund_orders', $order->id, 'ordered', $member->id);
        KeyColumnChecks::assertHeld($this, $this->app, 'refund_orders', $order->id, 'confirmed', $member->id);
        $this->work();
        $refund = $this->stored(Refund::class)->where('reference', $order->public_id)->sole();
        $this->assertSame([null, $made->key->id], [$refund->made_by_person_id, $refund->made_by_integration_key_id], 'The refund on the ledger names the key that canceled.');
    }

    public function test_a_keys_cancel_voids_what_was_owed_in_the_name_of_the_key(): void
    {
        $this->freezeTime();
        $member = $this->member();
        $event = $this->membersClass(price: 2500);
        $registrar = KeysAlone::make($this->app, $this->people, [Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/registrations', ['personId' => $member->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => false], KeysAlone::headers($registrar))->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('person_id', $member->id)->sole();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsEventRegistrationCancel, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->cancel($registration, KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('registration.state', 'canceled');

        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $registration->invoice_id)->pluck('id')->all();
        $void = $this->stored(InvoiceAdjustment::class)->whereIn('invoice_line_id', $lines)->sole();
        $this->assertSame([null, $made->key->id], [$void->made_by_person_id, $void->made_by_integration_key_id]);
        $this->assertActorIsTheKey($void->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'invoice_adjustments', $void->id, 'made', $member->id);
    }

    public function test_the_key_that_ordered_a_refund_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $this->freezeTime();
        $member = $this->member();
        $event = $this->membersClass(price: 2500);
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $this->work();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsEventRegistrationCancel, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->cancel($registration, KeysAlone::headers($made))->assertStatus(200);
        $refundOrderId = $this->stored(RefundOrder::class)->whereKey($this->stored(Registration::class)->whereKey($registration->id)->value('refund_order_id'))->value('public_id');
        $this->assertIsString($refundOrderId);
        [, $seeing] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView, Permission::MoneyAccountView]);
        [, $unseeing] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);

        $this->callOperation('GET', '/api/v1/refundOrders/'.$refundOrderId, headers: $seeing)->assertStatus(200)
            ->assertJsonPath('orderedByPersonId', null)->assertJsonPath('orderedByIntegrationKey.id', $made->key->public_id)->assertJsonPath('confirmedByIntegrationKey.id', $made->key->public_id);
        $this->callOperation('GET', '/api/v1/refundOrders/'.$refundOrderId, headers: $unseeing)->assertStatus(200)
            ->assertJsonPath('orderedByIntegrationKey.id', $made->key->public_id)->assertJsonPath('confirmedByIntegrationKey.id', $made->key->public_id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_cancel_names_the_person(): void
    {
        $this->freezeTime();
        $member = $this->member();
        $event = $this->membersClass(price: 2500);
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $this->work();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$admin, $as] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);

        $this->cancel($registration, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at, 'Nothing is canceled.');
        $this->cancel($registration, $as)->assertStatus(200);

        $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertSame([$admin->id, null], [$stored->canceled_by_person_id, $stored->canceled_by_integration_key_id]);
        $order = $this->stored(RefundOrder::class)->whereKey($stored->refund_order_id)->sole();
        $this->assertSame([$admin->id, null, $admin->id, null], [$order->ordered_by_person_id, $order->ordered_by_integration_key_id, $order->confirmed_by_person_id, $order->confirmed_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        $member = $this->member();
        $other = $this->member();
        $event = $this->membersClass(seats: 3, price: 0);
        $first = $this->registrations->registered($event, $member)->registrations[0];
        $second = $this->registrations->registered($event, $other)->registrations[0];
        [, $token] = $this->signedInWithPersonalToken(person: $member);
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        [$beside, $as] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);

        $this->cancel($first, $token)->assertStatus(200);
        $this->cancel($second, [...$as, 'MH-Integration-Key' => $given->frontendKey])->assertStatus(200);

        $this->assertSame([$member->id, null], $this->cancelers($first), 'A personal token cancels its person\'s own as that person.');
        $this->assertSame([$beside->id, null], $this->cancelers($second));
    }

    public function test_the_check_holds_a_cancel_to_one_canceler(): void
    {
        $this->freezeTime();
        $member = $this->member();
        $event = $this->membersClass(price: 0);
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsEventRegistrationCancel, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($registration, $member, $made): void {
                DB::table('event_registrations')->where('id', $registration->id)->update(['canceled_at' => now(), 'canceled_by_person_id' => $member->id, 'canceled_by_integration_key_id' => $made->key->id]);
            });
            $this->fail('The check refuses a cancel by a person and a key at once.');
        } catch (QueryException $refused) {
            $this->assertStringContainsString('event_registrations_one_canceled_by', $refused->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_cancel_is_taken(): void
    {
        $this->freezeTime();
        $member = $this->member();
        $other = $this->member();
        $event = $this->membersClass(seats: 3, price: 0);
        $first = $this->registrations->registered($event, $member)->registrations[0];
        $second = $this->registrations->registered($event, $other)->registrations[0];
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsEventRegistrationCancel, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$admin, $as] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE event_registrations DROP COLUMN canceled_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->cancel($first, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't cancel registrations with an integration key until the update finishes.");
            $this->cancel($second, $as)->assertStatus(200)->assertJsonPath('registration.state', 'canceled');

            $this->assertNull($this->stored(Registration::class)->whereKey($first->id)->sole()->canceled_at);
            $this->assertSame($admin->id, $this->stored(Registration::class)->whereKey($second->id)->sole()->canceled_by_person_id);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Cancel a registration through the API.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function cancel(Registration $registration, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', ['reason' => 'Moved by the front desk.'], $headers);
    }

    /**
     * Who a registration records as having canceled it: the person and the key.
     *
     * @param  Registration  $registration  The registration.
     * @return array{0: ?int, 1: ?int}
     */
    private function cancelers(Registration $registration): array
    {
        $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();

        return [$stored->canceled_by_person_id, $stored->canceled_by_integration_key_id];
    }

    /**
     * That the newest audit entry of a record names the key as its actor, and no person.
     *
     * @param  string  $recordId  The record's public id.
     * @param  MadeKey  $made  The key.
     */
    private function assertActorIsTheKey(string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }
}
