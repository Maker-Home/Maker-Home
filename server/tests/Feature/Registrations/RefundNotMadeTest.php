<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Enums\Registrations\RefundNotMadeCause;
use App\Enums\Tasks\TaskRecordType;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledSession;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Audit\MigrationWindow;
use App\Services\Integrations\PluginAdministration;
use App\Services\Ledger\Ledger;
use App\Services\PaymentReports\RefundOrders;
use App\Services\PaymentReports\RefundWorker;
use App\Services\Payments\PaymentMethods;
use App\Services\Programs\ProgramInstructors;
use App\Services\Registrations\RefundsNotMade;
use App\Services\Registrations\RefundsNotMadeTaskList;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\Registrations;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\Payments\PaymentsSettings;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Sessions\SessionTermsSettings;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * A refund the system cannot make waits for the treasurer (docs/design.md EVT-8, PAY-10, PAY-11, QUE-2,
 * QUE-3, P6): a session's cancel cancels each registration whatever becomes of its refund, and the money
 * stays on the paid line, worked out each time and never stored. A payment of such a line with something
 * left to give back is an item of the treasurer's task list of payments with no member, with what is owed back
 * and why: a refund failed, a payment made outside this site, or a refund the payment company could not be
 * asked for. A dispute open keeps it out until the dispute closes: won brings it in, lost empties it. A
 * refund under way, a refund on the ledger, a refund recorded outside and a void each take it out. An
 * imported payment is never listed, and a payment the task list lists already as credit awaiting a decision is
 * listed once. The member reads what is owed back on the registration, and is told it in words. An admin's
 * own cancel still refuses where the refund is refused. Payments, so each protection has its test; the
 * clock stands still. What is owed back of many registrations, and a page of the task list with the home's
 * count, are read in the same statements however many there are; making thirty paid registrations takes
 * seconds, so those two tests are in the group `slow`.
 */
final class RefundNotMadeTest extends OnItsWayTestCase
{
    /** The member's price of the class, in minor units. */
    private const int PRICE = 2500;

    /** The share a cancel past the deadline gives back, in whole percent. */
    private const int SHARE = 40;

    public function test_a_disputed_registration_is_canceled_with_no_order_told_of_the_dispute_and_kept_out_while_the_dispute_is_open(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        [$registration, $person] = $this->paidMember($session);
        $owing = $this->owingRegistration($session);
        $this->dispute($this->chargeOf($registration), PaymentDisputeState::Opened, '-1 hour');
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->forgetCancels();

        $this->cancelSession($session);

        $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertNotNull($stored->canceled_at);
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $person->id)->count(), 'No refund is ordered.');
        $this->assertNotNull($this->stored(Registration::class)->whereKey($owing->id)->sole()->canceled_at);
        $this->assertSame(1, DB::table('invoice_adjustments')->whereIn('invoice_line_id', DB::table('invoice_lines')->select('id')->where('invoice_id', $owing->invoice_id))->where('type', 'void')->count(), 'What was owed is voided beside the refused refund.');
        $this->assertTrue($log->has('warning', 'A registration of a canceled event was canceled and its refund could not be made; the payment waits for the treasurer'));
        $this->assertSame('What was paid for it, $25.00, is disputed with the bank of the card it was paid with. It comes back through the dispute, or the treasurer refunds it once the dispute is closed.', $this->toldOfRefund($registration));
        $this->assertNull($this->unmade($this->paymentOf($registration)), 'The dispute\'s own item covers it while it is open.');
        $this->assertSame(self::PRICE, $this->owedRead($registration, $person), 'The member reads what is owed back.');
    }

    public function test_a_dispute_won_brings_the_payment_in_as_refused_and_one_lost_takes_it_out(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        [$won] = $this->paidMember($session);
        [$lost] = $this->paidMember($session);
        $this->dispute($this->chargeOf($won), PaymentDisputeState::Opened, '-2 hours');
        $this->dispute($this->chargeOf($lost), PaymentDisputeState::Opened, '-2 hours');
        $this->cancelSession($session);

        $this->dispute($this->chargeOf($won), PaymentDisputeState::Won, '-1 hour');
        $this->dispute($this->chargeOf($lost), PaymentDisputeState::Lost, '-1 hour');

        $item = $this->unmade($this->paymentOf($won));
        $this->assertNotNull($item);
        $this->assertSame(RefundNotMadeCause::RefundRefused, $item->refundNotMade?->cause);
        $this->assertSame(self::PRICE, $item->refundNotMade->owed->amount);
        $this->assertSame([$won->public_id], array_map(static fn (PublicId $id): string => $id->value, $item->refundNotMade->registrationIds));
        $this->assertSame(TaskRecordType::Payment, $item->type);
        $this->assertNull($this->unmade($this->paymentOf($lost)), 'A dispute lost gave it back.');
    }

    public function test_a_plugin_switched_off_is_refused_and_an_admins_confirmed_order_takes_it_out_for_good(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        [$registration, $person] = $this->paidMember($session);
        $this->switchOff();
        $this->forgetCancels();

        $this->cancelSession($session);

        $payment = $this->paymentOf($registration);
        $item = $this->unmade($payment);
        $this->assertNotNull($item);
        $this->assertSame([RefundNotMadeCause::RefundRefused, self::PRICE], [$item->refundNotMade?->cause, $item->refundNotMade?->owed->amount]);
        $this->assertSame($person->id, $item->person?->id);
        $this->assertEquals($this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at, CarbonImmutable::instance($item->since), 'Since the event was canceled.');
        $this->assertSame('What was paid for it, $25.00, could not be refunded to the card it was paid with yet. The treasurer has been told and will refund it.', $this->toldOfRefund($registration));

        $this->enable($this->plugin->name());
        $admin = $this->people->person();
        $order = $this->app->make(RefundOrders::class)->order($payment, new Money(self::PRICE, self::CURRENCY), null, 'Given back by hand.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertNotNull($this->unmade($payment), 'An order awaiting its confirmation holds nothing.');
        $this->assertInstanceOf(RefundOrder::class, $this->app->make(RefundOrders::class)->confirm($order, ActedBy::person($admin)));
        $this->assertNull($this->unmade($payment), 'A refund under way takes it out.');
        $this->assertNull($this->owedRead($registration, $person), 'Nothing is owed while it is under way.');
        $this->work();
        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);
        $this->assertNull($this->unmade($payment), 'Once given back it stays out.');
    }

    public function test_a_declined_refund_failed_since_it_settled_and_a_refund_recorded_outside_takes_it_out(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        [$registration] = $this->paidMember($session);
        $this->provider->refundsEnd[$this->chargeOf($registration)->public_id] = 'neverWorks';
        $this->cancelSession($session);
        $this->travel(5)->minutes();
        $this->work();
        $order = $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($registration)->id)->sole();
        $this->assertSame(PaymentReportsRefundState::Failed, $order->state);

        $item = $this->unmade($this->paymentOf($registration));

        $this->assertNotNull($item);
        $this->assertSame(RefundNotMadeCause::RefundFailed, $item->refundNotMade?->cause);
        $this->assertNotNull($order->settled_at);
        $this->assertEquals($order->settled_at, CarbonImmutable::instance($item->since), 'Since the refund failed.');
        $refund = DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->recordExternalRefund($this->paymentOf($registration), new Money(self::PRICE, self::CURRENCY), $this->ledgerRows->day(0), 'Given back in cash.', null, ActedBy::person($this->people->person())));
        $this->assertNotInstanceOf(Refusal::class, $refund);
        $this->assertNull($this->unmade($this->paymentOf($registration)));
    }

    public function test_a_stuck_refund_is_on_the_stuck_list_not_here_until_it_is_settled_by_hand_as_not_given_back(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        [$registration] = $this->paidMember($session);
        $this->provider->refundsEnd[$this->chargeOf($registration)->public_id] = 'pending';
        $this->cancelSession($session);
        $this->work();
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $order = $this->stored(RefundOrder::class)->where('payment_id', $this->paymentOf($registration)->id)->sole();
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]);

        $stuck = array_map(static fn (mixed $listed): mixed => is_array($listed) ? ($listed['id'] ?? null) : null, (array) $this->callOperation('GET', '/api/v1/refundOrders?stuck=true&limit=200', headers: $as)->assertStatus(200)->json('items'));
        $this->assertContains($order->public_id, $stuck);
        $this->assertNull($this->unmade($this->paymentOf($registration)), 'A stuck refund is still under way.');

        $settled = DB::transaction(fn (): RefundOrder|Refusal => $this->app->make(RefundWorker::class)->settleByHand($order, null, null));
        $this->assertInstanceOf(RefundOrder::class, $settled);
        $this->assertSame(PaymentReportsRefundState::Failed, $settled->state);
        $this->assertSame(RefundNotMadeCause::RefundFailed, $this->unmade($this->paymentOf($registration))?->refundNotMade?->cause);
    }

    public function test_a_registration_paid_in_cash_is_paid_outside(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        $registration = $this->owingRegistration($session);
        $payer = $this->stored(Person::class)->whereKey($registration->person_id)->sole();
        $cash = DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordPayment(new NewPayment($payer, new Money(self::PRICE, self::CURRENCY), LedgerPaymentMethod::Cash, 'cash.'.$this->unknownId()->value, $this->ledgerRows->day(0), $this->app->make(RegistrationReader::class)->linesOf($registration), recordedBy: $this->people->person())));
        $this->assertInstanceOf(Payment::class, $cash);
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->confirmed_at);

        $this->cancelSession($session);

        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at);
        $item = $this->unmade($cash);
        $this->assertNotNull($item);
        $this->assertSame([RefundNotMadeCause::PaidExternally, self::PRICE], [$item->refundNotMade?->cause, $item->refundNotMade?->owed->amount]);
        $this->assertSame('What was paid for it, $25.00, was not paid online, so the treasurer will refund it to you.', $this->toldOfRefund($registration));
    }

    public function test_a_late_cancel_given_its_share_is_queued_for_the_rest_when_the_events_cancel_cannot_make_it_whole_and_told_nothing_more(): void
    {
        $this->settings->set(SessionTermsSettings::CANCEL_HOURS_BEFORE, 24);
        $this->settings->set(SessionTermsSettings::CANCELLATION_FEE_PERCENT, 100 - self::SHARE);
        $session = $this->classOf($this->program(self::PRICE), 10);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->register($member, $session, $as)->assertStatus(201);
        $this->work();
        $this->travelTo(CarbonImmutable::instance($this->at(10))->subHours(12));
        $this->cancel($this->registrationOf($session, $member), $as)->assertStatus(200)->assertJsonPath('givenBack.amount', 1000);
        $this->work();
        $registration = $this->registrationOf($session, $member);
        $told = $this->canceledNotices($registration);
        $this->switchOff();
        $this->forgetCancels();
        $this->travel(1)->minutes();

        $this->cancelSession($session);

        $item = $this->unmade($this->paymentOf($registration));
        $this->assertNotNull($item);
        $this->assertSame([RefundNotMadeCause::RefundRefused, self::PRICE - 1000], [$item->refundNotMade?->cause, $item->refundNotMade?->owed->amount]);
        $this->assertSame($told, $this->canceledNotices($registration), 'Nothing went back, so nobody is told.');
        $this->assertSame(self::PRICE - 1000, $this->owedRead($registration, $member));
    }

    public function test_a_void_takes_it_out_an_imported_payment_is_never_listed_and_one_awaiting_a_decision_is_listed_once(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        [$voided] = $this->paidMember($session);
        [$awaiting] = $this->paidMember($session);
        $importedSession = $this->membersClass(price: self::PRICE);
        $imported = $this->owingRegistration($importedSession);
        $this->switchOff();
        $this->forgetCancels();
        $this->cancelSession($session);
        foreach ([$voided, $awaiting] as $each) {
            $this->assertNotNull($this->unmade($this->paymentOf($each)));
        }

        $line = $this->app->make(RegistrationReader::class)->linesOf($voided)[0];
        $void = DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->adjust($this->stored(Invoice::class)->whereKey($voided->invoice_id)->sole(), $line, LedgerAdjustmentType::Void, self::PRICE, 'Kept as credit.', ActedBy::person($this->people->person())));
        $this->assertNotInstanceOf(Refusal::class, $void);
        $this->assertNull($this->unmade($this->paymentOf($voided)), 'A void of the line takes it out.');

        $awaitingPayment = $this->paymentOf($awaiting);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(function () use ($awaitingPayment): void {
                DB::table('credits')->insert(['public_id' => $this->unknownId()->value, 'payer_person_id' => $awaitingPayment->payer_person_id, 'amount' => 100, 'currency' => self::CURRENCY, 'reason' => 'Kept to decide.', 'from_payment_id' => $awaitingPayment->id, 'awaiting_decision' => true, 'brought_by_import' => false, 'created_at' => CarbonImmutable::now(), 'updated_at' => CarbonImmutable::now()]);
            });

            $this->assertNull($this->unmade($awaitingPayment), 'This reader leaves it to the one of credit awaiting a decision.');
            $listed = array_filter($this->taskList(), static fn (TaskDetails $fact): bool => $fact->recordId->value === $awaitingPayment->public_id);
            $this->assertCount(1, $listed, 'Listed once.');
        } finally {
            DB::rollBack();
        }

        // A payment the import brought pays only what the import brought, so its rows are written here as
        // the import's would be, and undone with the test's transaction.
        $payer = $this->stored(Person::class)->whereKey($imported->person_id)->sole();
        $importedLine = $this->app->make(RegistrationReader::class)->linesOf($imported)[0];
        [, $payerHeaders] = $this->signedIn(person: $payer);
        DB::beginTransaction();
        try {
            $paymentKey = $this->app->make(MigrationWindow::class)->during(function () use ($payer, $importedLine): int {
                $key = (int) DB::table('payments')->insertGetId(['public_id' => $this->unknownId()->value, 'payer_person_id' => $payer->id, 'method' => LedgerPaymentMethod::Plugin->value, 'plugin' => 'imported', 'reference' => 'import.payment.'.$this->unknownId()->value, 'amount' => self::PRICE, 'currency' => self::CURRENCY, 'received_on' => $this->ledgerRows->day(0), 'brought_by_import' => true, 'created_at' => CarbonImmutable::now(), 'updated_at' => CarbonImmutable::now()]);
                DB::table('payment_allocations')->insert(['public_id' => $this->unknownId()->value, 'invoice_line_id' => $importedLine->id, 'payment_id' => $key, 'amount' => self::PRICE, 'created_at' => CarbonImmutable::now(), 'updated_at' => CarbonImmutable::now()]);

                return $key;
            });
            $this->cancelSession($importedSession);

            $this->assertNotNull($this->stored(Registration::class)->whereKey($imported->id)->sole()->canceled_at);
            $this->assertNull($this->unmade($this->stored(Payment::class)->whereKey($paymentKey)->sole()), 'An imported payment is never listed.');
            $this->callOperation('GET', '/api/v1/registrations/'.$imported->public_id, headers: $payerHeaders)->assertStatus(200)->assertJsonPath('refundOwed', null);
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_payment_awaiting_a_decision_whose_refund_under_way_holds_all_of_it_is_listed_here_once(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        [$registration] = $this->paidMember($session);
        $this->switchOff();
        $this->forgetCancels();
        $this->cancelSession($session);
        $payment = $this->paymentOf($registration);
        $charge = $this->chargeOf($registration);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(function () use ($payment, $charge): void {
                $now = CarbonImmutable::now();
                DB::table('credits')->insert(['public_id' => $this->unknownId()->value, 'payer_person_id' => $payment->payer_person_id, 'amount' => 100, 'currency' => self::CURRENCY, 'reason' => 'Kept to decide.', 'from_payment_id' => $payment->id, 'awaiting_decision' => true, 'brought_by_import' => false, 'created_at' => $now, 'updated_at' => $now]);
                DB::table('refund_orders')->insert(['credit_on_failure' => false, 'public_id' => $this->unknownId()->value, 'payment_id' => $payment->id, 'charge_id' => $charge->id, 'plugin_id' => $charge->plugin_id, 'person_id' => $payment->payer_person_id, 'amount' => 100, 'credit_amount' => 100, 'currency' => self::CURRENCY, 'reason' => 'Could not be given.', 'ordered_at' => $now, 'state' => PaymentReportsRefundState::Pending->value, 'moves_paid_through_back' => false, 'confirmed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            });

            $this->assertNotNull($this->unmade($payment), 'Its credit held whole by a refund under way, it is no longer the other reader\'s, so this one lists it.');
            $listed = array_filter($this->taskList(), static fn (TaskDetails $fact): bool => $fact->recordId->value === $payment->public_id);
            $this->assertCount(1, $listed, 'Listed once.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_member_reads_what_is_owed_back_and_nothing_when_refunded_free_or_under_way(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        [$refunded, $refundedPerson] = $this->paidMember($session);
        $free = $this->membersClass(price: 0);
        $freePerson = $this->member();
        $freeRegistration = $this->registrations->registered($free, $freePerson)->registrations[0];
        $this->cancelSession($session);
        $this->cancelSession($free);
        $free = $this->membersClass(price: 0);

        $this->assertNull($this->owedRead($refunded, $refundedPerson), 'Under way.');
        $this->work();
        $this->assertNull($this->owedRead($refunded, $refundedPerson), 'Refunded.');
        $this->assertNull($this->owedRead($freeRegistration, $freePerson), 'Free.');
        foreach ([[Permission::MoneyAccountView], []] as $money) {
            [, $admin] = $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, ...$money]);
            $made = $this->callOperationFromRead('POST', '/api/v1/sessions/'.$free->public_id.'/registrations', ['personId' => $this->member()->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => false], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value]);
            $made->assertStatus(201)->assertJsonPath('registrations.0.state', 'confirmed');
            $this->assertSame($money !== [], array_key_exists('refundOwed', (array) $made->json('registrations.0')), 'Given only to a caller who may see the person\'s money.');
        }
    }

    public function test_the_item_is_given_with_its_facts_to_a_treasurer_and_neither_given_nor_counted_without_money(): void
    {
        $treasurer = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]);
        $noMoney = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        [, $manager] = $this->signedIn([Permission::SystemTaskListEdit, Permission::SystemTaskListView, Permission::SystemRoleView]);
        $this->callOperationFromRead('PATCH', '/api/v1/taskLists/'.TaskListKey::PaymentsWithNoMember->value, ['roleIds' => [$this->roleOf($treasurer[0])->public_id, $this->roleOf($noMoney[0])->public_id]], $manager)->assertStatus(200);
        $counts = [$this->countFor($treasurer[1]), $this->countFor($noMoney[1])];
        $session = $this->membersClass(price: self::PRICE);
        [$registration, $person] = $this->paidMember($session);
        $this->switchOff();
        $this->forgetCancels();
        $this->cancelSession($session);
        $payment = $this->paymentOf($registration);

        $item = $this->itemFor($treasurer[1], $payment);
        $this->assertNotNull($item);
        $this->assertSame([[$registration->public_id], ['amount' => self::PRICE, 'currency' => self::CURRENCY], 'refundRefused'], ApiTestCase::withoutTags([$item['refundNotMade']['registrationIds'] ?? null, $item['refundNotMade']['owed'] ?? null, $item['refundNotMade']['cause'] ?? null]));
        $this->assertSame(array_map(static fn (InvoiceLine $line): array => ['lineId' => $line->public_id, 'owed' => ['amount' => self::PRICE, 'currency' => self::CURRENCY]], $this->app->make(RegistrationReader::class)->linesOf($registration)), $item['refundNotMade']['lines'] ?? null, 'The lines the money is owed on, each with what is owed on it.');
        $this->assertSame($person->public_id, $item['person']['id'] ?? null);
        $this->assertSame(['type' => 'payment', 'id' => $payment->public_id], ApiTestCase::withoutTags($item['record'] ?? null));
        $this->assertNull($this->itemFor($noMoney[1], $payment), 'Not given without money.');
        $this->assertSame([$counts[0] + 1, $counts[1]], [$this->countFor($treasurer[1]), $this->countFor($noMoney[1])], 'Counted for the treasurer alone.');
    }

    public function test_a_confirmation_refused_after_the_order_was_made_undoes_the_order_alone_and_the_payment_is_listed(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        [$registration, $person] = $this->paidMember($session);
        $charge = $this->chargeOf($registration);
        // The charge is disputed the moment the order is written, so its confirmation is refused.
        $this->app->make('events')->listen('eloquent.created: '.RefundOrder::class, function () use ($charge): void {
            $this->dispute($charge, PaymentDisputeState::Opened, '-1 minute');
        });
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->forgetCancels();

        $this->cancelSession($session);

        $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $person->id)->count(), 'The order written is undone.');
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at, 'The cancel stands.');
        $this->assertTrue($log->has('warning', 'A registration of a canceled event was canceled and its refund could not be made; the payment waits for the treasurer'));
        $item = $this->unmade($this->paymentOf($registration));
        $this->assertNotNull($item, 'The dispute written with the order is undone too, so the payment is listed.');
        $this->assertSame([RefundNotMadeCause::RefundRefused, self::PRICE], [$item->refundNotMade?->cause, $item->refundNotMade?->owed->amount]);
    }

    public function test_a_payment_of_two_registrations_one_canceled_is_listed_for_the_canceled_ones_lines_alone(): void
    {
        $canceled = $this->membersClass(price: self::PRICE);
        $live = $this->membersClass(price: 1500);
        $person = $this->member(null);
        $first = $this->owingRegistration($canceled, $person);
        $second = $this->owingRegistration($live, $person);
        $reader = $this->app->make(RegistrationReader::class);
        $cash = $this->cashFor($person, self::PRICE + 1500, [...$reader->linesOf($first), ...$reader->linesOf($second)]);

        $this->cancelSession($canceled);

        $this->assertNull($this->stored(Registration::class)->whereKey($second->id)->sole()->canceled_at);
        $item = $this->unmade($cash);
        $this->assertNotNull($item);
        $this->assertSame(self::PRICE, $item->refundNotMade?->owed->amount, 'What was paid for the live registration is not owed back.');
        $this->assertSame([$first->public_id], array_map(static fn (PublicId $id): string => $id->value, $item->refundNotMade->registrationIds));
        $this->assertSame(array_map(static fn (InvoiceLine $line): string => $line->public_id, $reader->linesOf($first)), array_map(static fn (array $line): string => $line['lineId']->value, $item->refundNotMade->lines), 'The canceled registration\'s lines alone.');
    }

    public function test_a_refund_recorded_outside_from_the_item_comes_off_its_lines_alone_and_a_part_leaves_the_rest_listed(): void
    {
        $live = $this->membersClass(price: 1500);
        $canceled = $this->membersClass(price: self::PRICE);
        $person = $this->member(null);
        $kept = $this->owingRegistration($live, $person);
        $gone = $this->owingRegistration($canceled, $person);
        $reader = $this->app->make(RegistrationReader::class);
        [$keptLine] = $reader->linesOf($kept);
        $cash = $this->cashFor($person, self::PRICE + 1500, [...$reader->linesOf($kept), ...$reader->linesOf($gone)]);
        $this->cancelSession($canceled);
        $lineIds = array_map(static fn (array $line): string => $line['lineId']->value, $this->unmade($cash)?->refundNotMade->lines ?? []);
        $this->assertCount(1, $lineIds);
        [, $as] = $this->signedIn([Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]);
        $record = fn (int $amount): mixed => $this->callOperationFromRead('POST', '/api/v1/payments/'.$cash->public_id.'/refunds', ['amount' => ['amount' => $amount, 'currency' => self::CURRENCY], 'givenBackOn' => $this->ledgerRows->day(0), 'reason' => 'Given back in cash.', 'lines' => [['lineId' => $lineIds[0], 'amount' => $amount]]], [...$as, 'Idempotency-Key' => 'outside-'.$this->unknownId()->value])->assertStatus(201);

        $record(1000);

        $this->assertSame(self::PRICE - 1000, $this->unmade($cash)?->refundNotMade?->owed->amount, 'The rest is still owed back.');
        $record(self::PRICE - 1000);
        $this->assertNull($this->unmade($cash), 'Nothing is owed back.');
        $this->assertSame(1500, $this->app->make(RefundOrders::class)->leftOf($cash)[$keptLine->id] ?? null, 'The live registration\'s line is left whole, to refund in full.');
        $this->assertNull($this->stored(Registration::class)->whereKey($kept->id)->sole()->canceled_at);
    }

    public function test_after_a_part_refund_across_two_lines_the_item_gives_each_lines_own_amount_and_a_refund_of_them_is_taken_whole(): void
    {
        $first = $this->membersClass(price: self::PRICE);
        $second = $this->membersClass(price: self::PRICE);
        $person = $this->member(null);
        $one = $this->owingRegistration($first, $person);
        $two = $this->owingRegistration($second, $person);
        $reader = $this->app->make(RegistrationReader::class);
        [$oneLine] = $reader->linesOf($one);
        [$twoLine] = $reader->linesOf($two);
        $cash = $this->cashFor($person, 2 * self::PRICE, [$oneLine, $twoLine]);
        $this->cancelSession($first);
        $this->cancelSession($second);
        [, $as] = $this->signedIn([Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]);
        $record = fn (array $lines): mixed => $this->callOperationFromRead('POST', '/api/v1/payments/'.$cash->public_id.'/refunds', ['amount' => ['amount' => array_sum(array_column($lines, 'amount')), 'currency' => self::CURRENCY], 'givenBackOn' => $this->ledgerRows->day(0), 'reason' => 'Given back in cash.', 'lines' => $lines], [...$as, 'Idempotency-Key' => 'outside-'.$this->unknownId()->value]);
        $record([['lineId' => $oneLine->public_id, 'amount' => 1000], ['lineId' => $twoLine->public_id, 'amount' => 500]])->assertStatus(201);

        $facts = $this->unmade($cash)?->refundNotMade;

        $this->assertNotNull($facts);
        $this->assertSame(2 * self::PRICE - 1500, $facts->owed->amount);
        $owedLines = array_map(static fn (array $line): array => ['lineId' => $line['lineId']->value, 'amount' => $line['owed']->amount], $facts->lines);
        $this->assertSame([['lineId' => $oneLine->public_id, 'amount' => self::PRICE - 1000], ['lineId' => $twoLine->public_id, 'amount' => self::PRICE - 500]], ApiTestCase::withoutTags($owedLines), 'Each line with what is owed on it, adding up to what is owed.');
        $record($owedLines)->assertStatus(201);
        $this->assertNull($this->unmade($cash), 'The refund of each line\'s own amount is taken whole and nothing is owed back.');
    }

    public function test_a_registration_paid_part_by_card_and_part_in_cash_is_refunded_to_the_card_and_listed_for_the_cash(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        $person = $this->member();
        $registration = $this->owingRegistration($session, $person);
        $lines = $this->app->make(RegistrationReader::class)->linesOf($registration);
        $cash = $this->cashFor($person, 1000, $lines);
        [, $own] = $this->signedIn(person: $person);
        $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->sole();
        $this->payInvoiceFromRead($invoice->public_id, [...$own, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(202);
        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->confirmed_at);

        $this->cancelSession($session);

        $order = $this->stored(RefundOrder::class)->where('person_id', $person->id)->sole();
        $this->assertSame(self::PRICE - 1000, $order->amount, 'The card\'s share goes back to the card.');
        $item = $this->unmade($cash);
        $this->assertNotNull($item);
        $this->assertSame([RefundNotMadeCause::PaidExternally, 1000], [$item->refundNotMade?->cause, $item->refundNotMade?->owed->amount]);
        $this->assertSame(1000, $this->owedRead($registration, $person));
        $this->assertSame('$15.00 of what was paid for it is being refunded to the card it was paid with. The rest, $10.00, could not be refunded yet. The treasurer has been told and will refund it.', $this->toldOfRefund($registration));
    }

    public function test_the_rosters_row_gives_what_is_owed_back_and_its_payment_to_a_reader_of_money_and_nothing_of_it_to_others(): void
    {
        $session = $this->membersClass(seats: 5, price: self::PRICE);
        $owing = $this->owingRegistration($session);
        $payer = $this->stored(Person::class)->whereKey($owing->person_id)->sole();
        $cash = $this->cashFor($payer, self::PRICE, $this->app->make(RegistrationReader::class)->linesOf($owing));
        $unpaid = $this->owingRegistration($session);
        $teacher = $this->people->withSignIn();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $this->stored(Program::class)->whereKey($session->program_id)->sole(), $teacher));
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$teacher]));
        [, $instructor] = $this->signedIn(person: $teacher);
        $taught = (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $instructor)->assertStatus(200)->json('items');
        $this->assertNotSame([], $taught);
        $this->assertSame([], array_filter($taught, static fn (mixed $row): bool => is_array($row) && array_key_exists('money', $row)), 'An instructor is given none of it.');
        $this->cancelSession($session);
        [, $money] = $this->signedIn([Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView, Permission::EventsRosterView]);
        [, $noMoney] = $this->signedIn([Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRosterView]);
        $rows = fn (array $as): array => array_column((array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items'), null, 'id');

        $read = $rows($money);

        $this->assertSame(['refundOwed' => ['amount' => self::PRICE, 'currency' => self::CURRENCY], 'paymentId' => $cash->public_id], ApiTestCase::withoutTags($read[$owing->public_id]['money'] ?? null));
        $this->assertSame(['refundOwed' => null, 'paymentId' => null], ApiTestCase::withoutTags($read[$unpaid->public_id]['money'] ?? null), 'Nothing was paid, so nothing is owed back.');
        $this->assertArrayNotHasKey('money', $rows($noMoney)[$owing->public_id] ?? [], 'Not given without money.');
    }

    #[Group('slow')]
    public function test_a_page_of_the_roster_costs_as_many_statements_for_one_owed_back_and_for_four(): void
    {
        $resources = $this->app->make(RegistrationResources::class);
        $pages = [];
        foreach ([1, 4] as $paid) {
            $session = $this->membersClass(seats: 5, price: self::PRICE);
            $registrations = [];
            for ($one = 0; $one < 5; $one++) {
                $registration = $this->owingRegistration($session);
                if ($one < $paid) {
                    $this->cashFor($this->stored(Person::class)->whereKey($registration->person_id)->sole(), self::PRICE, $this->app->make(RegistrationReader::class)->linesOf($registration));
                }
                $registrations[] = $registration;
            }
            $this->cancelSession($session);
            $pages[] = [$session, array_values($this->stored(Registration::class)->whereKey(array_map(static fn (Registration $registration): int => $registration->id, $registrations))->orderBy('id')->get()->all())];
        }
        $resources->registrants(...$pages[0]);

        $this->assertSame(
            count($this->queriesOf(static fn (): mixed => $resources->registrants(...$pages[0]))),
            count($this->queriesOf(static fn (): mixed => $resources->registrants(...$pages[1]))),
        );
        $this->assertCount(4, array_filter($resources->registrants(...$pages[1]), static fn (mixed $row): bool => $row->money?->refundOwed !== null));
    }

    #[Group('slow')]
    public function test_what_is_owed_back_is_read_in_the_same_statements_for_three_registrations_and_for_thirty(): void
    {
        $session = $this->membersClass(seats: 40, price: self::PRICE);
        $registrations = [];
        foreach (range(1, 30) as $each) {
            $registrations[] = $this->paidMember($session)[0];
        }
        $this->switchOff();
        $this->forgetCancels();
        $this->cancelSession($session);
        $stored = array_values($this->stored(Registration::class)->whereKey(array_map(static fn (Registration $registration): int => $registration->id, $registrations))->orderBy('id')->get()->all());
        $refunds = $this->app->make(RefundsNotMade::class);

        $few = $this->queriesOf(static fn (): mixed => $refunds->owedOfEach(array_slice($stored, 0, 3)));
        $owed = [];
        $many = $this->queriesOf(static function () use ($refunds, $stored, &$owed): void {
            $owed = $refunds->owedOfEach($stored);
        });

        $this->assertCount(30, array_filter($owed, static fn (?Money $money): bool => $money?->amount === self::PRICE));
        $this->assertSame(count($few), count($many), 'Thirty cost what three cost.');
    }

    #[Group('slow')]
    public function test_a_page_of_the_task_list_and_the_homes_count_cost_the_same_however_many_refunds_were_not_made(): void
    {
        $treasurer = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView]);
        [, $manager] = $this->signedIn([Permission::SystemTaskListEdit, Permission::SystemTaskListView, Permission::SystemRoleView]);
        $this->callOperationFromRead('PATCH', '/api/v1/taskLists/'.TaskListKey::PaymentsWithNoMember->value, ['roleIds' => [$this->roleOf($treasurer[0])->public_id]], $manager)->assertStatus(200);
        $first = $this->membersClass(seats: 10, price: self::PRICE);
        $second = $this->membersClass(seats: 10, price: self::PRICE);
        foreach (range(1, 2) as $each) {
            $this->paidMember($first);
        }
        foreach (range(1, 6) as $each) {
            $this->paidMember($second);
        }
        $this->switchOff();
        $this->forgetCancels();
        $read = function () use ($treasurer): void {
            $this->callOperation('GET', '/api/v1/taskLists/'.TaskListKey::PaymentsWithNoMember->value.'/tasks?limit=1', headers: $treasurer[1])->assertStatus(200);
            $this->callOperation('GET', '/api/v1/taskLists', headers: $treasurer[1])->assertStatus(200);
        };
        $this->cancelSession($first);
        // The first read stamps the treasurer's role as used, at most once an hour; it is not what is measured.
        $read();
        $count = $this->countFor($treasurer[1]);
        $few = $this->queriesOf($read);

        $this->cancelSession($second);
        $many = $this->queriesOf($read);

        $this->assertSame($count + 6, $this->countFor($treasurer[1]), 'The task list holds the refunds not made.');
        $this->assertSame(count($few), count($many), 'A page of one item and the home read no more with more refunds not made.');
    }

    public function test_an_admins_cancel_of_a_disputed_registration_still_refuses_and_leaves_it_live(): void
    {
        $session = $this->membersClass(price: self::PRICE);
        [$registration] = $this->paidMember($session);
        $this->dispute($this->chargeOf($registration), PaymentDisputeState::Opened, '-1 hour');
        $admin = $this->people->person();

        $refused = $this->app->make(Registrations::class)->cancel($registration, ActedBy::person($admin), true, 'Asked to.');

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::PaymentDisputed, $refused->code);
        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at);
    }

    /**
     * A member registered for a session by themselves, with their charge worked and the registration confirmed.
     *
     * @param  Session  $session  The session, with a price.
     * @return array{0: Registration, 1: Person}
     */
    private function paidMember(Session $session): array
    {
        $person = $this->member();
        $registration = $this->registrations->registered($session, $person)->registrations[0];
        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->confirmed_at);

        return [$registration, $person];
    }

    /**
     * A member with no saved method registered for a session by an admin, owing its invoice.
     *
     * @param  Session  $session  The session, with a price.
     * @param  ?Person  $person  Who is registered; a new member with no saved method when null.
     */
    private function owingRegistration(Session $session, ?Person $person = null): Registration
    {
        $person ??= $this->member(null);
        [, $admin] = $this->signedIn([Permission::EventsSessionPurchaseDelete, Permission::EventsRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsRegistrationCancel]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $person->public_id, 'reason' => 'A sample reason.', 'withoutCharge' => false], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('registrations.0.state', 'awaitingPayment');

        return $this->registrationOf($session, $person);
    }

    /**
     * The charge that paid a registration.
     *
     * @param  Registration  $registration  The registration, paid by its person's charge.
     */
    private function chargeOf(Registration $registration): Charge
    {
        return $this->stored(Charge::class)->where('person_id', $registration->person_id)->orderBy('id')->firstOrFail();
    }

    /**
     * The payment that paid a registration's first line.
     *
     * @param  Registration  $registration  The registration, paid.
     */
    private function paymentOf(Registration $registration): Payment
    {
        $line = $this->app->make(RegistrationReader::class)->linesOf($registration)[0];
        $this->assertInstanceOf(InvoiceLine::class, $line);

        return $this->stored(Payment::class)->whereIn('id', DB::table('payment_allocations')->select('payment_id')->where('invoice_line_id', $line->id))->sole();
    }

    /**
     * Record a report of a dispute of a charge, as its payment company sends it.
     *
     * @param  Charge  $charge  The charge.
     * @param  PaymentDisputeState  $state  Where the dispute stands.
     * @param  string  $at  When, relative to now.
     */
    private function dispute(Charge $charge, PaymentDisputeState $state, string $at): void
    {
        $reference = (string) $charge->provider_reference;
        DB::transaction(function () use ($reference, $state, $at): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Dispute, str_replace('fake-ch-', 'fake-dp-', $reference), new \DateTimeImmutable($at), chargeProviderReference: $reference, amount: new Money(self::PRICE, self::CURRENCY), disputeStatus: $state));
        });
    }

    /**
     * Cancel a session as an admin does and run the listener on its hook, as a worker does, with no person behind it.
     *
     * @param  Session  $session  The session.
     */
    private function cancelSession(Session $session): void
    {
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($this->stored(Session::class)->whereKey($session->id)->sole(), 'The instructor is ill.'));
        $hook = new HookAnnouncement($this->unknownId(), HookName::SessionCanceled, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), ['sessionId' => $session->public_id], [], [], null, null, null);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:hooks'), function () use ($hook): bool {
            $this->app->make(CancelRegistrationsOfCanceledSession::class)->handle($hook);

            return true;
        });
    }

    /**
     * Switch the fake payment plugin off, as an admin does once its saved methods are ended, so its
     * payment company can no longer be asked.
     */
    private function switchOff(): void
    {
        DB::transaction(function (): void {
            foreach ($this->stored(PaymentMethod::class)->where('plugin_id', $this->plugin->recordId)->whereNull('ended_at')->get() as $method) {
                $this->app->make(PaymentMethods::class)->end($method, PaymentsMethodEnd::Removed);
            }
        });
        $administration = $this->app->make(PluginAdministration::class);
        // Taken out of the payment settings first, as an admin would, so only what it still serves is asked.
        GivenPaymentPluginUses::remove($this->settings, $this->plugin);
        $changed = DB::transaction(fn (): InstalledPlugin|Refusal => $administration->changeState($this->installed($this->plugin->name()), PluginState::Off));
        $this->assertInstanceOf(InstalledPlugin::class, $changed, $changed instanceof Refusal ? $changed->code->value.' '.$changed->devMessage.' '.$changed->message : '');
    }

    /**
     * Forget the services that hold the logger or a plugin's state, so the next cancel makes them afresh.
     */
    private function forgetCancels(): void
    {
        foreach ([CancelRegistrationsOfCanceledSession::class, Registrations::class, RefundOrders::class] as $holder) {
            $this->app->forgetInstance($holder);
        }
    }

    /**
     * The item of a payment whose refund was not made, as the task list's reader finds it; null for none.
     *
     * @param  Payment  $payment  The payment.
     */
    private function unmade(Payment $payment): ?TaskDetails
    {
        return $this->app->make(RefundsNotMadeTaskList::class)->find($payment->publicId());
    }

    /**
     * Every item of the treasurer's task list of payments with no member, from every reader.
     *
     * @return list<TaskDetails>
     */
    private function taskList(): array
    {
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::PaymentsWithNoMember);
        $this->assertNotNull($taskList);

        return $taskList->reader()->list();
    }

    /**
     * What the notice that a registration's session was canceled says of its refund.
     *
     * @param  Registration  $registration  The registration.
     */
    private function toldOfRefund(Registration $registration): string
    {
        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::CANCELED, $registration->public_id));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);

        return (string) $sent['target']->parameters['refund'];
    }

    /**
     * How many notices that a registration's session was canceled are pushed.
     *
     * @param  Registration  $registration  The registration.
     */
    private function canceledNotices(Registration $registration): int
    {
        return count(array_filter($this->noticesFor($registration->public_id), static fn (string $key): bool => $key === RegistrationNotices::CANCELED));
    }

    /**
     * What is owed back of a registration, as its person reads it; null for nothing.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $person  Its person.
     */
    private function owedRead(Registration $registration, Person $person): ?int
    {
        [, $as] = $this->signedIn(person: $person);
        $read = $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->assertStatus(200)->assertJsonStructure(['refundOwed']);
        $owed = $read->json('refundOwed.amount');

        return $owed === null ? null : (int) $owed;
    }

    /**
     * Record a payment in cash of some of a person's lines, as an admin does.
     *
     * @param  Person  $payer  Who paid.
     * @param  int  $amount  How much, in minor units.
     * @param  list<InvoiceLine>  $lines  The lines it pays, in order.
     */
    private function cashFor(Person $payer, int $amount, array $lines): Payment
    {
        $cash = DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordPayment(new NewPayment($payer, new Money($amount, self::CURRENCY), LedgerPaymentMethod::Cash, 'cash.'.$this->unknownId()->value, $this->ledgerRows->day(0), $lines, recordedBy: $this->people->person())));
        $this->assertInstanceOf(Payment::class, $cash);

        return $cash;
    }

    /**
     * The statements a call makes.
     *
     * @param  \Closure(): mixed  $call  The call.
     * @return list<string>
     */
    private function queriesOf(\Closure $call): array
    {
        /** @var \ArrayObject<int, string> $seen */
        $seen = new \ArrayObject;
        DB::listen(static function (QueryExecuted $query) use ($seen): void {
            $seen->append($query->sql);
        });
        $before = $seen->count();
        $call();
        $made = array_slice($seen->getArrayCopy(), $before);
        $seen->exchangeArray([]);

        return $made;
    }

    /**
     * The role of this test's own a person was given.
     *
     * @param  Person  $person  The person.
     */
    private function roleOf(Person $person): Role
    {
        return $this->stored(Role::class)->whereKey($this->stored(RoleGrant::class)->where('person_id', $person->id)->sole()->role_id)->sole();
    }

    /**
     * How many items of the treasurer's task list a caller is given, as the list of task lists counts them.
     *
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function countFor(array $as): int
    {
        foreach ((array) $this->callOperation('GET', '/api/v1/taskLists', headers: $as)->assertStatus(200)->json('items') as $taskList) {
            if (is_array($taskList) && ($taskList['key'] ?? null) === TaskListKey::PaymentsWithNoMember->value) {
                return (int) $taskList['count'];
            }
        }

        return 0;
    }

    /**
     * A payment's item of the treasurer's task list as a caller is given it; null where they are given none.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  Payment  $payment  The payment.
     * @return ?array<string, mixed>
     */
    private function itemFor(array $as, Payment $payment): ?array
    {
        $response = $this->callOperation('GET', '/api/v1/taskLists/'.TaskListKey::PaymentsWithNoMember->value.'/tasks?limit=200', headers: $as)->assertStatus(200);
        $this->assertRespondsAsDeclared($response);
        foreach ((array) $response->json('items') as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $payment->public_id) {
                return $item;
            }
        }

        return null;
    }
}
