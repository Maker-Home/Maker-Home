<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledEvent;
use App\Models\Events\Event;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Audit\MigrationWindow;
use App\Services\Events\EventBook;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\PaymentReports\RefundOrderedByColumn;
use App\Services\PaymentReports\RefundOrders;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;

/**
 * A refund the system orders names nobody (docs/design.md PAY-10, EVT-8, PRM-14): where no person canceled
 * an event, the refund of each paid registration, whoever registered the person, is ordered and confirmed
 * by nobody, carried out, and its ledger refund names nobody, and the read and the list answer both names
 * empty; its audit entry is the system's. An event an admin canceled names the admin throughout. A refund a
 * person ordered is never confirmed by nobody, and the database's check holds an order's confirmer to its
 * state. A disputed charge refuses the refund, and the registration is canceled whatever, logged at warning. The
 * migration that lets an order name nobody leaves the rows as they are and may run again, and until it has
 * run the person registered stands for the cancel as before; the guard that asks keeps a yes and asks
 * again after a no. Payments, so each protection has its test.
 */
final class SystemRefundTest extends AttendanceTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_19_494101_let_the_system_order_a_refund.php';

    /** The check as it stood before the migration. */
    private const string OLD_CHECK = "ALTER TABLE refund_orders ADD CONSTRAINT refund_orders_confirmed CHECK ((state = 'awaitingConfirmation') = (confirmed_at IS NULL) AND (confirmed_at IS NULL) = (confirmed_by_person_id IS NULL))";

    public function test_an_event_canceled_by_no_person_refunds_a_keys_paid_registration_in_the_name_of_nobody(): void
    {
        [$registration, $person] = $this->keyRegistrationPaid();

        $this->cancelEvent($registration, null);

        $this->assertRefundedByNobody($registration, $person);
    }

    public function test_an_event_canceled_by_no_person_refunds_a_registration_a_person_made_in_the_name_of_nobody(): void
    {
        $person = $this->member();
        $event = $this->membersClass(price: 2500);
        $registration = $this->registrations->registered($event, $person)->registrations[0];
        $this->work();
        [, $admin] = $this->signedIn([Permission::EventsRegistrationManage, Permission::MembersPersonView]);
        $owing = $this->owingRegistration($event, $admin);

        $this->cancelEvent($registration, null);

        $this->assertRefundedByNobody($registration, $person);
        foreach ([$registration, $owing] as $one) {
            $this->assertNull($this->stored(Registration::class)->whereKey($one->id)->sole()->canceled_by_person_id, 'Nobody is named as having canceled it.');
        }
        $this->assertSame([null], $this->voidMakers($owing), 'Nobody is named as having voided what was owed.');
    }

    public function test_an_event_an_admin_canceled_names_the_admin_throughout(): void
    {
        [$registration, $person] = $this->keyRegistrationPaid();
        $admin = $this->people->person();
        [, $as] = $this->signedIn([Permission::EventsRegistrationManage, Permission::MembersPersonView]);
        $owing = $this->owingRegistration($this->stored(Event::class)->whereKey($registration->event_id)->sole(), $as);

        $this->cancelEvent($registration, $admin);

        $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();
        $this->assertSame([$admin->id, $admin->id], [$order->ordered_by_person_id, $order->confirmed_by_person_id]);
        $this->work();
        $this->assertSame($admin->id, $this->stored(Refund::class)->where('reference', $order->public_id)->sole()->made_by_person_id);
        $this->assertSame($admin->id, $this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_by_person_id);
        $this->assertSame([$admin->id], $this->voidMakers($owing), 'The admin is named as having voided what was owed.');
    }

    public function test_a_refund_a_person_ordered_is_never_confirmed_by_nobody(): void
    {
        [$registration] = $this->keyRegistrationPaid();
        $payment = $this->paymentOf($registration);
        $admin = $this->people->person();
        $order = $this->app->make(RefundOrders::class)->order($payment, new Money(1000, self::CURRENCY), null, 'A sample refund.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $order);

        try {
            $this->app->make(RefundOrders::class)->confirm($order, ActedBy::system());
            $this->fail('A refund an admin ordered is confirmed by a person.');
        } catch (\LogicException) {
        }
        $this->assertSame([PaymentReportsRefundState::AwaitingConfirmation, null], [$this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->confirmed_by_person_id]);
    }

    public function test_the_check_holds_an_orders_confirmer_to_its_state(): void
    {
        [$registration] = $this->keyRegistrationPaid();
        $payment = $this->paymentOf($registration);
        $admin = $this->people->person();
        $orders = $this->app->make(RefundOrders::class);
        $awaiting = $orders->order($payment, new Money(500, self::CURRENCY), null, 'A sample refund.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $awaiting);
        $confirmed = $orders->order($payment, new Money(500, self::CURRENCY), null, 'A sample refund.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $confirmed);
        $this->assertInstanceOf(RefundOrder::class, $orders->confirm($confirmed, ActedBy::person($admin)));

        foreach ([
            'an awaiting order with a confirmer' => [$awaiting->id, ['confirmed_by_person_id' => $admin->id]],
            'an admin\'s confirmed order with no confirmer' => [$confirmed->id, ['confirmed_by_person_id' => null]],
            'a confirmed order with no moment of confirming' => [$confirmed->id, ['confirmed_at' => null]],
        ] as $case => [$key, $change]) {
            DB::beginTransaction();
            try {
                $this->app->make(MigrationWindow::class)->during(static function () use ($key, $change): void {
                    DB::table('refund_orders')->where('id', $key)->update($change);
                });
                $this->fail("The check refuses {$case}.");
            } catch (QueryException $refused) {
                $this->assertStringContainsString('refund_orders_confirmed', $refused->getMessage(), $case);
            } finally {
                DB::rollBack();
            }
        }
    }

    public function test_a_disputed_charge_refuses_the_refund_and_the_registration_is_canceled_whatever(): void
    {
        [$registration, $person] = $this->keyRegistrationPaid();
        $charge = $this->stored(Charge::class)->where('person_id', $person->id)->sole();
        $reference = (string) $charge->company_reference;
        DB::transaction(function () use ($reference): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Dispute, str_replace('fake-ch-', 'fake-dp-', $reference), new \DateTimeImmutable('-1 hour'), chargeCompanyReference: $reference, amount: new Money(2500, self::CURRENCY), disputeStatus: PaymentDisputeState::Opened));
        });
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);

        $this->cancelEvent($registration, null);

        $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertNotNull($stored->canceled_at, 'The registration is canceled whatever its refund.');
        $this->assertNull($stored->refund_order_id);
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $person->id)->count(), 'No refund is ordered.');
        $this->assertTrue($log->has('warning', 'A registration of a canceled event was canceled and its refund could not be made; the payment waits for the treasurer'));
        $this->assertFalse($log->has('error', 'A registration of a canceled event was not canceled'));
    }

    public function test_the_migration_lets_an_order_name_nobody_leaves_the_rows_and_runs_again(): void
    {
        [$registration] = $this->keyRegistrationPaid();
        $this->cancelEvent($registration, $this->people->person());

        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $window->during(function (): void {
                $this->oldSchema();
            });
            $before = DB::table('refund_orders')->orderBy('id')->get()->all();
            $window->during(static function (): void {
                $migration = require database_path('migrations/'.self::MIGRATION);
                $migration->up();
                $migration->up();
            });

            $this->assertSame('YES', DB::table('information_schema.columns')->where('table_name', 'refund_orders')->where('column_name', 'ordered_by_person_id')->value('is_nullable'));
            $check = DB::table('pg_constraint')->where('conname', 'refund_orders_confirmed')->selectRaw('pg_get_constraintdef(oid) AS definition')->value('definition');
            $this->assertIsString($check);
            $this->assertStringContainsString('ordered_by_person_id IS NULL', $check);
            $this->assertEquals($before, DB::table('refund_orders')->orderBy('id')->get()->all(), 'The rows on file stay as they are.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_while_the_migration_is_pending_the_person_registered_orders_and_confirms_the_refund(): void
    {
        [$registration, $person] = $this->keyRegistrationPaid();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(function (): void {
                $this->oldSchema();
            });
            $this->app->instance(RefundOrderedByColumn::class, new RefundOrderedByColumn($this->app->make(ConnectionResolverInterface::class)));

            $this->cancelEvent($registration, null);

            $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();
            $this->assertSame([$person->id, $person->id], [$order->ordered_by_person_id, $order->confirmed_by_person_id]);
            $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at);
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_guard_keeps_a_yes_and_asks_again_after_a_no(): void
    {
        $kept = new RefundOrderedByColumn($this->app->make(ConnectionResolverInterface::class));
        $this->assertTrue($kept->allowsNull());
        DB::beginTransaction();
        try {
            $window = $this->app->make(MigrationWindow::class);
            $window->during(function (): void {
                $this->oldSchema();
            });
            $asked = new RefundOrderedByColumn($this->app->make(ConnectionResolverInterface::class));

            $this->assertTrue($kept->allowsNull(), 'A yes is kept, since a migration is never taken back.');
            $this->assertFalse($asked->allowsNull());
            $window->during(static function (): void {
                DB::statement('ALTER TABLE refund_orders ALTER COLUMN ordered_by_person_id DROP NOT NULL');
            });
            $this->assertTrue($asked->allowsNull(), 'A no is asked again.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Assert that a registration's refund was ordered, confirmed and carried out by nobody, and is read so.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $person  Its person, the payer.
     */
    private function assertRefundedByNobody(Registration $registration, Person $person): void
    {
        $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();
        $this->assertSame([null, null], [$order->ordered_by_person_id, $order->confirmed_by_person_id], 'Nobody ordered or confirmed it.');
        $this->assertNotNull($order->confirmed_at);
        $this->assertSame(2500, $order->amount);
        $this->assertSame($order->id, $this->stored(Registration::class)->whereKey($registration->id)->sole()->refund_order_id);
        $entry = DB::table('audit_entries')->where('record_public_id', $order->public_id)->orderBy('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['system', null], [$entry->actor_type, $entry->actor_person_id], 'Its audit entry is the system\'s.');

        $this->work();

        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);
        $this->assertNull($this->stored(Refund::class)->where('reference', $order->public_id)->sole()->made_by_person_id, 'Its ledger refund names nobody.');
        [, $admin] = $this->signedIn([Permission::MoneyPaymentList, Permission::MoneyPaymentView, Permission::MembersPersonView]);
        $this->callOperation('GET', '/api/v1/refundOrders/'.$order->public_id, headers: $admin)->assertStatus(200)
            ->assertJsonPath('state', 'succeeded')->assertJsonPath('orderedByPersonId', null)->assertJsonPath('confirmedByPersonId', null);
        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/refundOrders?state=succeeded&limit=200', headers: $admin)->assertStatus(200)->json('items'), static fn (mixed $item): bool => is_array($item) && ($item['id'] ?? null) === $order->public_id));
        $this->assertCount(1, $listed);
        $this->assertSame([null, null], [$listed[0]['orderedByPersonId'], $listed[0]['confirmedByPersonId']]);
    }

    /**
     * A member registered for a paid event by an admin, who leaves them owing its invoice.
     *
     * @param  Event  $event  The event, with a price.
     * @param  array<string, string>  $admin  The headers of the admin signed in.
     */
    private function owingRegistration(Event $event, array $admin): Registration
    {
        $person = $this->member();
        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/registrations', ['personId' => $person->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => false], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('registrations.0.state', 'awaitingPayment');

        return $this->stored(Registration::class)->where('person_id', $person->id)->where('event_id', $event->id)->sole();
    }

    /**
     * Who made each void of a registration's lines, distinct, with null for nobody.
     *
     * @param  Registration  $registration  The registration.
     * @return list<?int>
     */
    private function voidMakers(Registration $registration): array
    {
        $makers = DB::table('invoice_adjustments')->whereIn('invoice_line_id', DB::table('invoice_lines')->select('id')->where('invoice_id', $registration->invoice_id))->where('type', 'void')->distinct()->pluck('made_by_person_id')->all();

        return array_map(static fn (mixed $maker): ?int => $maker === null ? null : (int) $maker, array_values($makers));
    }

    /**
     * A member registered for a paid class by an integration key, who paid the invoice it left.
     *
     * @return array{0: Registration, 1: Person}
     */
    private function keyRegistrationPaid(): array
    {
        $made = $this->key();
        $person = $this->member();
        $event = $this->membersClass(price: 2500);
        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/registrations', ['personId' => $person->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => false], ['MH-Integration-Key' => $made->text->text(), 'Idempotency-Key' => 'key-'.$this->unknownId()->value])->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('person_id', $person->id)->where('event_id', $event->id)->sole();
        [, $own] = $this->signedIn(person: $person);
        $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole();
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, [...$own, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(202);
        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->confirmed_at);

        return [$registration, $person];
    }

    /**
     * Cancel a registration's event and run the listener on its hook, as a worker does.
     *
     * @param  Registration  $registration  The registration.
     * @param  ?Person  $by  The admin who canceled the event; null for none.
     */
    private function cancelEvent(Registration $registration, ?Person $by): void
    {
        $event = $this->stored(Event::class)->whereKey($registration->event_id)->sole();
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($event, 'The instructor is ill.'));
        $hook = new HookAnnouncement($this->unknownId(), HookName::EventCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['eventId' => $event->public_id], [], [], null, $by?->public_id, null);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:hooks'), function () use ($hook): bool {
            $this->app->make(CancelRegistrationsOfCanceledEvent::class)->handle($hook);

            return true;
        });
    }

    /**
     * The payment a registration's charge made.
     *
     * @param  Registration  $registration  The registration, paid.
     */
    private function paymentOf(Registration $registration): Payment
    {
        $charge = $this->stored(Charge::class)->where('person_id', $registration->person_id)->sole();

        return $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
    }

    /**
     * Put the column and the check back as they stood before the migration, inside the test's own
     * transaction: an order on file that names nobody is first given its payer, as no order could name
     * nobody then.
     */
    private function oldSchema(): void
    {
        // Rows other tests of the run left, ordered or confirmed by a key, could not exist under the old schema.
        DB::table('refund_orders')->update(['ordered_by_integration_key_id' => null, 'confirmed_by_integration_key_id' => null]);
        DB::table('refund_orders')->whereNull('ordered_by_person_id')->update(['ordered_by_person_id' => DB::raw('person_id'), 'confirmed_by_person_id' => DB::raw('CASE WHEN confirmed_at IS NULL THEN NULL ELSE person_id END')]);
        DB::statement('ALTER TABLE refund_orders DROP CONSTRAINT refund_orders_confirmed');
        DB::statement('ALTER TABLE refund_orders ALTER COLUMN ordered_by_person_id SET NOT NULL');
        DB::statement(self::OLD_CHECK);
    }

    /**
     * A key with the permissions to register people and see them, made as the integration keys part makes
     * one, by a maker whose roles give them.
     */
    private function key(): MadeKey
    {
        $permissions = [Permission::EventsRegistrationManage, Permission::MembersPersonView];
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyManage, ...$permissions]);

        return DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Registrations key '.$this->unknownId()->value, $permissions, null, null, $maker->publicId()));
    }
}
