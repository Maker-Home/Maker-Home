<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\Dispute;
use App\Models\Payments\Charge;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\PaymentReports\PaymentReportsSettings;
use Tests\ApiTestCase;

/**
 * What readPayment and the payments' lists answer of a payment a plugin took (docs/design.md PAY-10,
 * PAY-11, PAY-16): the charge that took it, the newest dispute of that charge to a caller who may read
 * disputes and to no other, such as the payer, each order to refund it that is not settled yet by the read
 * alone, the oldest first, and the type of each line it paid. A row of a list holds no field given by the read alone, and a
 * write to the payment answers it as its read does.
 */
final class PaymentReadTest extends PaymentReportsTestCase
{
    public function test_a_payment_names_its_charge_its_dispute_its_open_refund_orders_and_each_line_type(): void
    {
        $paid = $this->paid([1800, 600]);
        $payment = $paid['payment'];
        $lapsed = $this->ordered($payment, 300);
        $this->travel(PaymentReportsSettings::DEFAULT_REFUND_ORDER_DAYS + 1)->days();
        $waiting = $this->ordered($payment, 500);
        $confirmed = $this->confirmed($payment, 400);
        $dispute = $this->disputed($paid);
        [, $as] = $this->signedIn([Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyDisputeView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $read = $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $read->assertJsonPath('chargeId', $paid['charge']->public_id)
            ->assertJsonPath('dispute', ['id' => $dispute->public_id, 'state' => 'opened'])
            ->assertJsonPath('paidLines.0.type', 'fee')->assertJsonPath('paidLines.1.type', 'fee');
        $open = (array) $read->json('openRefundOrders');
        $this->assertSame([$waiting->public_id, $confirmed->public_id], array_column($open, 'id'), 'The orders not settled, the oldest first; the lapsed one is settled.');
        $this->assertSame(['awaitingConfirmation', 'ordered'], array_column($open, 'state'));
        $this->assertSame(['amount' => 500, 'currency' => self::CURRENCY], ApiTestCase::withoutTags($open[0]['amount']));
        $this->assertArrayHasKey('orderedAt', $open[0]);
        $this->assertNotContains($lapsed->public_id, array_column($open, 'id'));

        $rows = (array) $this->callOperation('GET', '/api/v1/payments?personId='.$paid['payer']->public_id, headers: $as)->assertStatus(200)->json('items');
        $this->assertCount(1, $rows);
        $this->assertSame($paid['charge']->public_id, $rows[0]['chargeId']);
        $this->assertSame(['id' => $dispute->public_id, 'state' => 'opened'], ApiTestCase::withoutTags($rows[0]['dispute']));
        $this->assertArrayNotHasKey('openRefundOrders', $rows[0], 'A row holds no field given by the read alone.');
        $this->assertArrayNotHasKey('companyReference', $rows[0]);
    }

    public function test_the_dispute_is_left_out_for_a_caller_who_may_not_read_disputes_and_null_where_there_is_none(): void
    {
        $paid = $this->paid([1800]);
        $path = '/api/v1/payments/'.$paid['payment']->public_id;
        [, $disputes] = $this->signedIn([Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyDisputeView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $payer] = $this->signedIn(person: $paid['payer']);

        $none = $this->callOperation('GET', $path, headers: $disputes)->assertStatus(200);
        $this->assertArrayHasKey('dispute', (array) $none->json());
        $this->assertNull($none->json('dispute'), 'No dispute is null, never left out.');
        $this->assertSame([], $none->json('openRefundOrders'));

        $dispute = $this->disputed($paid, PaymentDisputeState::Lost);
        $this->callOperation('GET', $path, headers: $disputes)->assertStatus(200)->assertJsonPath('dispute', ['id' => $dispute->public_id, 'state' => 'lost']);
        // The catalogue's levels give an admin who reads payments the disputes too; the payer reads none.
        $own = $this->callOperation('GET', $path, headers: $payer)->assertStatus(200)->assertJsonPath('chargeId', $paid['charge']->public_id);
        $this->assertArrayNotHasKey('dispute', (array) $own->json(), 'The payer may not read disputes.');
    }

    public function test_a_payment_recorded_by_hand_names_no_charge_and_a_write_to_a_payment_answers_it_as_its_read_does(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyPaymentCreate, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyDisputeView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1200]);
        $body = ['method' => 'cash', 'amount' => ['amount' => 1200, 'currency' => self::CURRENCY], 'receivedOn' => $this->ledgerRows->day(0)];

        $written = $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/payments', $body, [...$as, ...$this->key()])->assertStatus(201);
        $written->assertJsonPath('chargeId', null)->assertJsonPath('dispute', null)->assertJsonPath('openRefundOrders', [])->assertJsonPath('paidLines.0.type', 'fee');
        $read = $this->callOperation('GET', '/api/v1/payments/'.$written->json('id'), headers: $as)->assertStatus(200);
        $this->assertSame($read->json(), $written->json(), 'A write answers the payment as its read does.');
    }

    /**
     * A dispute of a payment's charge, as its payment company reported it.
     *
     * @param  array{payment: Payment, charge: Charge, plugin: InstalledPlugin}  $paid  The payment.
     * @param  PaymentDisputeState  $state  Where it stands.
     */
    private function disputed(array $paid, PaymentDisputeState $state = PaymentDisputeState::Opened): Dispute
    {
        $reference = 'fake-dp-'.bin2hex(random_bytes(6));
        $this->report($paid['plugin'], new PaymentReport(PaymentReportType::Dispute, $reference, new \DateTimeImmutable('-1 hour'), chargeCompanyReference: $paid['charge']->company_reference, amount: new Money(1800, self::CURRENCY), disputeStatus: $state));

        return $this->stored(Dispute::class)->where('company_reference', $reference)->sole();
    }
}
