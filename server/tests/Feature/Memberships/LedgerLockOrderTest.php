<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\NamedLock;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\PlanChangePaidLines;
use App\Services\PaymentReports\RefundOrders;
use App\Services\People\PersonRecordService;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Support\Ledger\LedgerLockOrderWatch;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * The ledger's one order of locks (docs/design.md PAY-16, R645; {@see Ledger}): every writer that takes a
 * payer's ledger lock and a row of a person, a membership or a household takes every ledger lock first.
 * Each writer is run once under a watch of the statements it sends, which fails where a transaction asks a
 * ledger lock it does not hold yet after it has locked such a row ({@see LedgerLockOrderWatch}): a billing
 * run, a move down made now, a refund order and its confirmation, a void, a payment recorded by hand, the
 * worker recording a charge's payment, the worker recording a failed charge of a move up and of a renewal,
 * whose follow-ups void an invoice and open a case, an accept that ends the person's own membership, a
 * change of a household's payer, an assignment of a membership to be paid, and a merge of two payers. The
 * test base holds every other test to the same order too, so each test of a writer checks it as well.
 */
final class LedgerLockOrderTest extends BillingTestCase
{
    use OwnMembershipToEnd;
    use TermsPaidThroughAPlugin;

    /** The watch of the statements. */
    private LedgerLockOrderWatch $watch;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The run's first test migrates, and what that makes holds the announcer that was bound then.
        foreach ([PersonRepository::class, PersonRecordService::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::PlanChangeCharge, fn (): PlanChangePaidLines => $this->app->make(PlanChangePaidLines::class));
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::MembershipChange, function (Charge $charge): void {
            $this->app->make(MembershipPlanChanges::class)->chargeEnded($charge);
        });
        $this->assertNotNull($this->lockOrder);
        $this->watch = $this->lockOrder;
    }

    public function test_the_watch_finds_a_row_locked_before_a_ledger_lock(): void
    {
        $payer = $this->people->person();
        $locks = $this->app->make(NamedLock::class);

        $faults = $this->watch->faultsOf(static function () use ($payer, $locks): void {
            DB::transaction(static function () use ($payer, $locks): void {
                DB::table('people')->where('id', $payer->id)->sharedLock()->first();
                $locks->acquireForTransaction(Ledger::payerLock($payer->id), 1.0);
            });
        });

        $this->assertCount(1, $faults, 'The wrong order is found, so a walk that finds none means something.');
    }

    public function test_a_billing_run_takes_the_ledger_lock_first(): void
    {
        $term = $this->paidThroughPlugin();

        $this->assertInOrder(function () use ($term): void {
            $run = $this->app->make(BillingSchedule::class)->run($term['payer'], $term['today']);
            $this->assertInstanceOf(Refusal::class, $run);
            $this->assertSame(RefusalCode::NothingOwed, $run->code);
        });
    }

    public function test_a_move_down_made_now_takes_the_ledger_locks_first(): void
    {
        $term = $this->paidThroughPlugin();
        $changes = $this->app->make(MembershipPlanChanges::class);
        $preview = $changes->preview($term['membership'], $term['to'], true, true);
        $this->assertNotInstanceOf(Refusal::class, $preview);
        $shown = ShownPlanChange::of($changes, $term['membership'], $term['to'], PlanChangeTimeframe::Now);

        $this->assertInOrder(function () use ($changes, $term, $preview, $shown): void {
            $this->assertInstanceOf(MembershipPlanChange::class, $changes->change($term['membership'], $term['to'], PlanChangeTimeframe::Now, $term['today'], new Money($preview->refundAmount, self::CURRENCY), $shown, ActedBy::person($this->people->person()), true, true));
        });
    }

    public function test_a_refund_order_and_its_confirmation_take_the_ledger_locks_first(): void
    {
        $term = $this->paidThroughPlugin();
        $orders = $this->app->make(RefundOrders::class);
        $admin = ActedBy::person($this->people->person());

        $this->assertInOrder(function () use ($orders, $term, $admin): void {
            $order = $orders->order($term['payment'], new Money(1000, self::CURRENCY), null, 'A refund.', $admin);
            $this->assertInstanceOf(RefundOrder::class, $order);
            $this->assertInstanceOf(RefundOrder::class, $orders->confirm($order, $admin));
        });
    }

    public function test_a_void_takes_the_ledger_locks_first(): void
    {
        $term = $this->paidThroughPlugin();
        $invoice = $this->stored(Invoice::class)->whereKey($term['line']->invoice_id)->sole();

        $this->assertInOrder(function () use ($invoice, $term): void {
            $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $term['line'], LedgerAdjustmentType::Void, 2500, 'A void.', ActedBy::system()));
        });
    }

    public function test_a_payment_recorded_by_hand_takes_the_ledger_lock_first(): void
    {
        $payer = $this->payer(null);
        $invoice = $this->ledgerRows->invoice($payer, [1000]);
        $this->assertInstanceOf(Invoice::class, $invoice);

        $this->assertInOrder(function () use ($invoice): void {
            $this->assertInstanceOf(Payment::class, $this->ledger()->recordExternalPayment($invoice, new Money(1000, self::CURRENCY), LedgerExternalMethod::Cash, $this->billingToday(), null, ActedBy::system()));
        });
    }

    public function test_the_worker_recording_a_charge_s_payment_takes_the_ledger_locks_first(): void
    {
        $term = $this->paidThroughPlugin();
        $invoice = $this->ledgerRows->invoice($term['payer'], [1000]);
        $this->assertInstanceOf(Invoice::class, $invoice);
        $charge = $this->payments->charge($invoice);

        $this->assertInOrder(fn (): int => $this->work());

        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
    }

    public function test_the_worker_recording_a_failed_charge_of_a_move_up_takes_the_locks_in_order(): void
    {
        $term = $this->paidThroughPlugin();
        $changes = $this->app->make(MembershipPlanChanges::class);
        $up = $this->planOf(PlanTerm::Monthly, 4000);
        $change = $changes->change($term['membership'], $up, null, $term['today'], null, ShownPlanChange::of($changes, $term['membership'], $up, null), ActedBy::person($this->people->person()), true, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);
        // The company no longer holds the method, so it fails the charge.
        $this->provider->methods = [];

        $this->assertInOrder(fn (): int => $this->work());

        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->whereKey($change->charge_id)->sole()->state);
    }

    public function test_the_worker_recording_a_failed_renewal_charge_takes_the_locks_in_order(): void
    {
        $payer = $this->payer('neverWorks');
        $invoice = $this->ledgerRows->invoice($payer, [1000]);
        $this->assertInstanceOf(Invoice::class, $invoice);
        $charge = $this->payments->charge($invoice);

        $this->assertInOrder(fn (): int => $this->work());

        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
    }

    public function test_an_accept_that_ends_the_person_s_own_membership_takes_the_ledger_locks_first(): void
    {
        $own = $this->ownTerm();
        $invited = $this->invited($own['person']);
        $refund = (int) $this->read($invited)->json('ownMembership.refundAmount.amount');

        $this->assertInOrder(fn (): mixed => $this->accept($invited, $refund)->assertOk());
        DB::table('jobs')->where('payload', 'like', '%'.$invited['id'].'%')->delete();
    }

    public function test_a_change_of_a_household_s_payer_takes_the_ledger_locks_first(): void
    {
        ['household' => $household, 'adult' => $adult] = $this->people->household();
        $households = $this->app->make(HouseholdRepository::class);

        $this->assertInOrder(function () use ($households, $household, $adult): void {
            $this->assertTrue(DB::transaction(static fn (): true|Refusal => $households->changePayer($household, $adult)));
        });
    }

    public function test_an_assignment_to_be_paid_takes_the_ledger_lock_first(): void
    {
        $holder = $this->payer(null);
        $plan = $this->planOf();

        $this->assertInOrder(function () use ($holder, $plan): void {
            $this->assertInstanceOf(Membership::class, $this->app->make(MembershipRepository::class)->assignToPay($holder, $plan, ActedBy::person($this->people->person())));
        });
    }

    public function test_a_merge_of_two_payers_takes_the_ledger_locks_first(): void
    {
        $kept = $this->payer(null);
        $merged = $this->payer(null);
        $this->assertInstanceOf(Invoice::class, $this->ledgerRows->invoice($merged, [1000]));

        $this->assertInOrder(function () use ($kept, $merged): void {
            $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        });
    }

    /**
     * Run a writer under the watch and hold that it asked a ledger lock and asked none after a row lock.
     *
     * @param  \Closure(): mixed  $work  The writer.
     */
    private function assertInOrder(\Closure $work): void
    {
        $faults = $this->watch->faultsOf($work);

        $this->assertGreaterThan(0, $this->watch->asked(), 'The writer took a ledger lock.');
        $this->assertSame([], $faults, 'Every ledger lock comes before every row.');
    }
}
