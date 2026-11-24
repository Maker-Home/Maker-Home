<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PluginState;
use App\Models\Checkouts\Checkout;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Services\Ledger\Ledger;
use App\Services\PaymentReports\RefundOrders;
use App\Services\Payments\ChargeWorker;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Payments\PaymentsSettings;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * Where the money of a purchase that could not be given is (docs/design.md PAY-24, P6): a purchase answers
 * `refund`, null unless it is unfulfilled, else where all its charges took is, whoever refunded or released
 * it, and how much, worked out when it is read in a fixed number of statements. The clock is stopped, and the company
 * is the fake, scripted through the plugin's contract.
 */
final class PurchaseRefundReadTest extends PurchasesTestCase
{
    /** Why the test's type cannot give what was bought. */
    private const string NOT_GIVEN = 'The class was removed.';

    /** @var array<string, int> How many more statements the read of an unfulfilled purchase runs than that of one completed, by where its money is. */
    private const array MORE_STATEMENTS = ['underWay' => 2, 'heldAsCredit' => 5, 'refunded' => 9];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_completed_purchase_answers_no_refund(): void
    {
        $started = $this->purchases->made([1800]);
        $this->pay($started);

        $this->read($started)->assertStatus(200)->assertJsonPath('state', 'completed')->assertJsonPath('refund', null);
    }

    public function test_an_unfulfilled_purchase_whose_refund_is_pending_reads_under_way(): void
    {
        $started = $this->notGiven('pending');

        $this->read($started)->assertStatus(200)->assertJsonPath('state', 'unfulfilled')
            ->assertJsonPath('refund.state', 'underWay')->assertJsonPath('refund.amount.amount', 1800)->assertJsonPath('refund.amount.currency', self::CURRENCY);
    }

    public function test_an_unfulfilled_purchase_whose_refund_succeeded_reads_refunded(): void
    {
        $started = $this->notGiven('succeeded');

        $this->read($started)->assertStatus(200)->assertJsonPath('refund.state', 'refunded')->assertJsonPath('refund.amount.amount', 1800);
    }

    public function test_an_unfulfilled_purchase_whose_refund_was_declined_reads_held_as_credit(): void
    {
        $started = $this->notGiven('neverWorks');

        $this->read($started)->assertStatus(200)->assertJsonPath('refund.state', 'heldAsCredit')->assertJsonPath('refund.amount.amount', 1800);
    }

    public function test_an_unfulfilled_purchase_for_which_no_refund_could_be_ordered_reads_held_as_credit(): void
    {
        $started = $this->purchases->made([1800]);
        [$id] = $this->pay($started, 'pending');
        $charge = $this->stored(Charge::class)->where('public_id', $this->checkoutOf($id)->charge_reference)->sole();
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $this->company->settle($charge->public_id, now()->toDateTimeImmutable());
        // Switched off while the charge was under way, as no admin can: written straight to its row, and the
        // plugins read again, so no refund can be asked of it.
        DB::transaction(function (): void {
            $record = $this->stored(PluginRecord::class)->where('name', $this->plugin->name())->sole();
            $record->state = PluginState::Off;
            $record->save();
        });
        $this->fakePlugin();
        $this->type->notGiven = self::NOT_GIVEN;

        DB::transaction(fn (): Charge|Refusal => $this->actors->actingAs(FakeActorContext::person(), fn (): Charge|Refusal => $this->app->make(ChargeWorker::class)->settleByHand($charge, (string) $this->company->charges[$charge->public_id]->companyReference, $this->ledgerRows->day(0))));

        $this->read($started)->assertStatus(200)->assertJsonPath('state', 'unfulfilled')
            ->assertJsonPath('refund.state', 'heldAsCredit')->assertJsonPath('refund.amount.amount', 1800);
    }

    public function test_credit_held_and_then_refunded_by_the_treasurer_reads_refunded(): void
    {
        $started = $this->notGiven('neverWorks');
        $payment = $this->paymentOf($started);
        $this->company->refundsEnd[$payment->reference] = 'succeeded';
        [$admin] = $this->signedIn([Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $orders = $this->app->make(RefundOrders::class);

        $order = $orders->order($payment, new Money(1800, self::CURRENCY), null, 'Given back.', ActedBy::person($admin));
        $this->assertNotInstanceOf(Refusal::class, $order);
        $this->assertNotInstanceOf(Refusal::class, $orders->confirm($order, ActedBy::person($admin)));
        $this->read($started)->assertStatus(200)->assertJsonPath('refund.state', 'underWay')->assertJsonPath('refund.amount.amount', 1800);
        $this->work();

        $this->read($started)->assertStatus(200)->assertJsonPath('refund.state', 'refunded')->assertJsonPath('refund.amount.amount', 1800);
    }

    public function test_credit_held_and_then_released_by_the_treasurer_reads_released_as_credit(): void
    {
        $started = $this->notGiven('neverWorks');
        [$admin] = $this->signedIn([Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $released = DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->releaseCredit($this->paymentOf($started), 'Keep it.', ActedBy::person($admin)));
        $this->assertNotNull($released);
        $this->assertNotInstanceOf(Refusal::class, $released);

        $this->read($started)->assertStatus(200)->assertJsonPath('refund.state', 'releasedAsCredit')->assertJsonPath('refund.amount.amount', 1800);
    }

    public function test_an_unfulfilled_purchase_with_two_taken_charges_answers_the_refund_of_both(): void
    {
        $started = $this->purchases->made([1800]);
        [$firstId] = $this->pay($started, 'neverWorks');
        $first = $this->stored(Charge::class)->where('public_id', $this->checkoutOf($firstId)->charge_reference)->sole();
        $this->type->notGiven = self::NOT_GIVEN;
        $this->pay($started);
        // The company took the first charge after all, and says so; an admin settles it as taken.
        $this->company->charges[$first->public_id] = new PaymentCharge($first->public_id, 'fake-ch-'.$first->public_id, PaymentOutcome::Succeeded, null, new Money(1800, self::CURRENCY), now()->toDateTimeImmutable());
        DB::transaction(function () use ($first): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Charge, 'fake-ch-'.$first->public_id, now()->subMinute()->toDateTimeImmutable(), $first->public_id, null, PaymentOutcome::Succeeded, null));
        });
        DB::transaction(fn (): Charge|Refusal => $this->actors->actingAs(FakeActorContext::person(), fn (): Charge|Refusal => $this->app->make(ChargeWorker::class)->settleByHand($first, 'fake-ch-'.$first->public_id, $this->ledgerRows->day(0))));
        $this->work();

        $this->assertSame(2, $this->stored(Payment::class)->whereIn('reference', $this->stored(Checkout::class)->where('purchase_id', $started->view->purchase->id)->pluck('charge_reference'))->count());
        $this->read($started)->assertStatus(200)->assertJsonPath('state', 'unfulfilled')
            ->assertJsonPath('refund.state', 'refunded')->assertJsonPath('refund.amount.amount', 3600);
    }

    public function test_the_refund_is_read_in_a_fixed_number_of_statements(): void
    {
        $completed = $this->purchases->made([1800]);
        $this->pay($completed);
        $base = $this->statementsOf(fn (): mixed => $this->read($completed)->assertStatus(200));
        $more = [];
        foreach (['pending' => 'underWay', 'neverWorks' => 'heldAsCredit', 'succeeded' => 'refunded'] as $refunds => $state) {
            $read = $this->notGiven($refunds);
            $more[$state] = $this->statementsOf(fn (): mixed => $this->read($read)->assertStatus(200)->assertJsonPath('refund.state', $state)) - $base;
        }

        $this->assertSame(self::MORE_STATEMENTS, $more);
    }

    /**
     * A purchase paid for whose type cannot give it, so it is unfulfilled and its payment is refunded at once,
     * the refund ending at the company as the word says.
     *
     * @param  string  $refunds  How the refund ends: `succeeded`, `pending` or a failure's reason.
     */
    private function notGiven(string $refunds): StartedPurchase
    {
        $started = $this->purchases->made([1800]);
        $this->type->notGiven = self::NOT_GIVEN;
        $this->pay($started, refunds: $refunds);
        $this->type->notGiven = null;

        return $started;
    }

    /**
     * The payment of a purchase's one charge.
     *
     * @param  StartedPurchase  $started  The purchase.
     */
    private function paymentOf(StartedPurchase $started): Payment
    {
        return $this->stored(Payment::class)->whereIn('reference', $this->stored(Checkout::class)->where('purchase_id', $started->view->purchase->id)->pluck('charge_reference'))->sole();
    }

    /**
     * How many statements some work runs.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $work();

        return $count;
    }
}
