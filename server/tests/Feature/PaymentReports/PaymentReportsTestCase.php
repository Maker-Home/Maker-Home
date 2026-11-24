<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentsChargeState;
use App\Http\Requests\PaymentReports\AddDisputeNoteRequest;
use App\Http\Requests\PaymentReports\ListDisputesRequest;
use App\Http\Requests\Refunds\OrderRefundRequest;
use App\Http\Requests\Refunds\SettleRefundByHandRequest;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\PaymentReports\Disputes;
use App\Services\PaymentReports\PaymentReportTaker;
use App\Services\PaymentReports\RefundOrders;
use App\Services\PaymentReports\RefundSettling;
use App\Services\PaymentReports\RefundWorker;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Payments\PaymentsTestCase;
use Tests\Support\FakeActorContext;

/**
 * The base of the payment reports part's tests, on the payments part's: a payment a fake plugin took
 * through a charge that succeeded, an admin who may refund it, an order made and confirmed through the
 * part's own service, and a report taken as the incoming call's worker hands it over, inside a
 * transaction of its own.
 */
abstract class PaymentReportsTestCase extends PaymentsTestCase
{
    /**
     * Call an operation, forgetting the part's form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([OrderRefundRequest::class, SettleRefundByHandRequest::class, AddDisputeNoteRequest::class, ListDisputesRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * Place the fake payment plugin, and forget the part's services that hold the registry as it was.
     *
     * @param  array<string, mixed>  $changes  What differs from the fake's manifest.
     * @param  PluginState  $state  Its state.
     */
    #[\Override]
    protected function fakePlugin(array $changes = [], PluginState $state = PluginState::InUse): InstalledPlugin
    {
        $plugin = parent::fakePlugin($changes, $state);
        $this->forgetWorkers();

        return $plugin;
    }

    /**
     * A payment a fake plugin took through a charge of an invoice's lines that succeeded.
     *
     * @param  list<int>  $amounts  Each line's price before tax, in minor units.
     * @param  array<int, list<array{0: string, 1: int, 2: int}>>  $taxes  The taxes of a line, by its place.
     * @param  string  $refunds  How a refund of the charge ends at the company: `succeeded`, `pending` or a reason.
     * @param  array<string, mixed>  $manifest  What differs of the fake plugin's manifest.
     * @return array{payment: Payment, charge: Charge, invoice: Invoice, plugin: InstalledPlugin, payer: Person}
     */
    protected function paid(array $amounts = [1800], array $taxes = [], string $refunds = 'succeeded', array $manifest = []): array
    {
        $plugin = $this->fakePlugin($manifest);
        $payer = $this->people->person(name: 'Refund Payer');
        $method = $this->fakeMethod();
        $this->company->methodRefundsEnd[$method->token] = $refunds;
        $this->payments->savedMethod($payer, $plugin, $method);
        $invoice = $this->ledgerRows->invoice($payer, $amounts, taxes: $taxes);
        $charge = $this->payments->charge($invoice);
        $this->work();
        $settled = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame(PaymentsChargeState::Succeeded, $settled->state);

        return ['payment' => $this->stored(Payment::class)->where('reference', $charge->public_id)->sole(), 'charge' => $settled, 'invoice' => $invoice, 'plugin' => $plugin, 'payer' => $payer];
    }

    /**
     * An admin who may refund a payment and be given every payer, and the admins named beside one.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function admin(): array
    {
        return $this->signedIn([Permission::MoneyRefundOrderCreate, Permission::MoneyPaymentEdit, Permission::MoneyRefundCreate, Permission::MoneyRefundOrderConfirm, Permission::MoneyRefundOrderSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * A fresh idempotency key, as a header.
     *
     * @return array<string, string>
     */
    protected function key(): array
    {
        return ['Idempotency-Key' => 'refund-'.$this->unknownId()->value];
    }

    /**
     * An order of a refund made through the part's service, by an admin.
     *
     * @param  Payment  $payment  The payment.
     * @param  int  $amount  What goes back, in minor units.
     * @param  ?Person  $by  The admin; a new one when null.
     */
    protected function ordered(Payment $payment, int $amount, ?Person $by = null): RefundOrder
    {
        $by ??= $this->admin()[0];
        $order = $this->orders()->order($payment, new Money($amount, self::CURRENCY), null, 'A sample refund.', ActedBy::person($by));
        $this->assertInstanceOf(RefundOrder::class, $order);

        return $order;
    }

    /**
     * An order made and confirmed through the part's service, not yet carried out.
     *
     * @param  Payment  $payment  The payment.
     * @param  int  $amount  What goes back, in minor units.
     */
    protected function confirmed(Payment $payment, int $amount): RefundOrder
    {
        [$admin] = $this->admin();
        $order = $this->orders()->confirm($this->ordered($payment, $amount, $admin), ActedBy::person($admin));
        $this->assertNotInstanceOf(Refusal::class, $order);

        return $order;
    }

    /**
     * The order as stored now.
     *
     * @param  RefundOrder  $order  The order.
     */
    protected function fresh(RefundOrder $order): RefundOrder
    {
        return $this->stored(RefundOrder::class)->whereKey($order->id)->sole();
    }

    /**
     * The orders.
     */
    protected function orders(): RefundOrders
    {
        return $this->app->make(RefundOrders::class);
    }

    /**
     * Hand reports over as the incoming call's worker does: inside a transaction, with the plugin.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call carried them.
     * @param  PaymentReport  ...$reports  The reports.
     */
    protected function report(InstalledPlugin $plugin, PaymentReport ...$reports): void
    {
        DB::transaction(function () use ($plugin, $reports): void {
            foreach ($reports as $report) {
                $this->app->make(PaymentReports::class)->record($plugin, $report);
            }
        });
    }

    /**
     * Run the job that hands refunds waiting on a plugin back to the worker, as the scheduler does.
     */
    protected function settleRefunds(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:settlePendingRefunds'), fn (): int => $this->app->make(RefundSettling::class)->pushWaiting());
    }

    /**
     * Forget the part's services, so they take a registry or a logger given since.
     */
    protected function forgetWorkers(): void
    {
        foreach ([RefundWorker::class, RefundSettling::class, RefundOrders::class, PaymentReportTaker::class, PaymentReports::class, Disputes::class] as $worker) {
            $this->app->forgetInstance($worker);
        }
    }
}
