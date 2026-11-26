<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentDisputeState;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\Dispute;
use App\Models\Payments\Charge;
use App\Services\Ledger\PaymentsAwaitingDecision;
use App\Services\PaymentReports\Disputes;
use Illuminate\Support\Facades\DB;

/**
 * A payment that could not be applied says what it was for (docs/design.md PAY-2, PAY-41, QUE-2): it is in
 * the treasurer's queue from the transaction that recorded it, and its read names the purchase it paid,
 * by its type, what it buys from, where it stands and why it was not given. A payment of no purchase names
 * none. A page of payments names each one's purchase, charge and newest dispute, read once for the page,
 * exactly as each is named alone.
 */
final class PaymentPurchaseTest extends PurchasesTestCase
{
    public function test_a_payment_whose_purchase_could_not_be_given_is_in_the_queue_and_its_read_names_the_purchase_and_the_reason(): void
    {
        $started = $this->purchases->made([1800]);
        $this->type->throws = true;

        [$id] = $this->pay($started, refunds: 'neverWorks');

        $payment = $this->stored(Payment::class)->where('reference', $this->checkoutOf($id)->charge_reference)->sole();
        $this->assertNotNull($this->app->make(PaymentsAwaitingDecision::class)->find($payment->publicId()), 'The refund made at once was declined, so the treasurer\'s queue holds it.');
        [, $as] = $this->signedIn([Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $purchase = $this->stand($started);

        $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, null, $as)->assertStatus(200)
            ->assertJsonPath('awaitingDecision', true)
            ->assertJsonPath('purchase.id', $purchase->public_id)
            ->assertJsonPath('purchase.type', 'eventRegistration')
            ->assertJsonPath('purchase.subject.id', $purchase->subject_reference)
            ->assertJsonPath('purchase.subject.name', 'A sample class')
            ->assertJsonPath('purchase.state', 'unfulfilled')
            ->assertJsonPath('purchase.unfulfilledReason', 'What was bought could not be created.')
            ->assertHeader('Cache-Control', 'no-store');
    }

    public function test_a_payment_of_no_purchase_names_none(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [900]);
        $this->ledgerRows->pay($invoice, 900);
        $payment = $this->stored(Payment::class)->where('payer_person_id', $payer->id)->sole();
        [, $as] = $this->signedIn([Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, null, $as)->assertStatus(200)->assertJsonPath('purchase', null);
    }

    public function test_a_page_of_payments_names_each_ones_purchase_charge_and_newest_dispute_as_alone(): void
    {
        $buyer = $this->people->person();
        $paid = [];
        foreach ([1800, 2400, 3000] as $amount) {
            $started = $this->purchases->made([$amount], $buyer);
            [$id] = $this->pay($started);
            $payment = $this->stored(Payment::class)->where('reference', $this->checkoutOf($id)->charge_reference)->sole();
            $paid[] = ['payment' => $payment, 'purchase' => $this->stand($started), 'charge' => $this->stored(Charge::class)->where('public_id', $payment->reference)->sole()];
        }
        $disputes = $this->app->make(Disputes::class);
        $record = fn (Charge $charge, PaymentDisputeState $state, string $at, string $reference): Dispute => DB::transaction(fn (): Dispute => $disputes->record($this->plugin, $charge, $reference, $state, new \DateTimeImmutable($at), null));
        // The first payment's charge is disputed twice; the second dispute is the newest, reported lost after it opened.
        $record($paid[0]['charge'], PaymentDisputeState::Won, '-3 hours', 'dp-older');
        $newest = $record($paid[0]['charge'], PaymentDisputeState::Opened, '-2 hours', 'dp-newest');
        $record($paid[0]['charge'], PaymentDisputeState::Lost, '-1 hour', 'dp-newest');
        $second = $record($paid[1]['charge'], PaymentDisputeState::Won, '-1 hour', 'dp-second');
        [, $as] = $this->signedIn([Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyDisputeView, Permission::MembersPersonView]);
        $list = '/api/v1/payments?personId='.$buyer->public_id.'&limit=';

        $page = (array) $this->callOperation('GET', $list.'3', null, $as)->assertStatus(200)->json('items');
        $walked = [];
        $path = $list.'1';
        foreach ($paid as $ignored) {
            $one = $this->callOperation('GET', $path, null, $as)->assertStatus(200);
            $walked = [...$walked, ...(array) $one->json('items')];
            $path = $list.'1&cursor='.urlencode((string) $one->json('nextCursor'));
        }

        $this->assertSame($walked, $page, 'Each row is the same in a page of three as alone.');
        $this->assertSame(array_map(static fn (array $row): string => $row['payment']->public_id, array_reverse($paid)), array_column($page, 'id'));
        $byId = array_column($page, null, 'id');
        foreach ($paid as $row) {
            $this->assertSame($row['purchase']->public_id, $byId[$row['payment']->public_id]['purchase']['id']);
            $this->assertSame($row['charge']->public_id, $byId[$row['payment']->public_id]['chargeId']);
        }
        $this->assertSame([$newest->public_id, 'lost'], [$byId[$paid[0]['payment']->public_id]['dispute']['id'], $byId[$paid[0]['payment']->public_id]['dispute']['state']]);
        $this->assertSame([$second->public_id, 'won'], [$byId[$paid[1]['payment']->public_id]['dispute']['id'], $byId[$paid[1]['payment']->public_id]['dispute']['state']]);
        $this->assertNull($byId[$paid[2]['payment']->public_id]['dispute']);
    }
}
