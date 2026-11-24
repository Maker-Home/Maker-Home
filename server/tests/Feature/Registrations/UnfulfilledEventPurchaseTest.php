<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\PaymentReportType;
use App\Models\Checkouts\Checkout;
use App\Models\Payments\Charge;
use App\Models\Registrations\Registration;
use App\Services\Purchases\PurchasePlacing;
use Illuminate\Support\Facades\DB;

/**
 * A visitor's seat whose declined charge the company later took, settled by hand after the purchase ran out
 * (docs/design.md PAY-24, EVT-6): no seat is given, and an admin listing the event's unfulfilled purchases
 * reads where its money is.
 */
final class UnfulfilledEventPurchaseTest extends EventPurchasesTestCase
{
    public function test_an_admin_reads_where_the_money_of_an_unfulfilled_seat_is(): void
    {
        $event = $this->openClass(seats: 1);
        $bought = $this->buy($event, $this->nonmember())->assertStatus(201);
        $id = (string) $bought->json('purchase.id');
        [$checkoutId] = $this->pay($id, (string) $bought->json('secret'), 'neverWorks');
        $charge = $this->stored(Charge::class)->where('public_id', $this->stored(Checkout::class)->where('public_id', $checkoutId)->sole()->charge_reference)->sole();
        $this->travelTo($this->purchase($id)->expires_at->addSecond());
        $held = $this->company->charges[$charge->public_id];
        $this->company->charges[$charge->public_id] = new PaymentCharge($charge->public_id, 'fake-ch-'.$charge->public_id, PaymentOutcome::Succeeded, null, $held->amount, now()->toDateTimeImmutable());
        DB::transaction(function () use ($charge): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Charge, 'fake-ch-'.$charge->public_id, now()->subMinute()->toDateTimeImmutable(), $charge->public_id, null, PaymentOutcome::Succeeded, null));
        });
        [, $settler] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        $this->reauthentications->given = true;
        $this->callOperationFromRead('POST', '/api/v1/charges/'.$charge->public_id.'/settle', ['outcome' => 'taken', 'companyReference' => 'fake-ch-'.$charge->public_id, 'takenOn' => $this->ledgerRows->day(0)], [...$settler, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value])
            ->assertStatus(200)->assertJsonPath('state', 'succeeded');
        [, $admin] = $this->signedIn([Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::EventsEventRosterView]);
        $list = '/api/v1/events/'.$event->public_id.'/purchases?state=unfulfilled';

        $this->callOperation('GET', $list, headers: $admin)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('items.0.id', $id)->assertJsonPath('items.0.unfulfilledReason', PurchasePlacing::TIME_RAN_OUT)
            ->assertJsonPath('items.0.refund.state', 'underWay')->assertJsonPath('items.0.refund.amount.amount', 4000);
        $this->work();
        $this->callOperation('GET', $list, headers: $admin)->assertStatus(200)->assertJsonPath('items.0.refund.state', 'refunded')->assertJsonPath('items.0.refund.amount.amount', 4000);
        $this->assertSame(0, $this->stored(Registration::class)->where('event_id', $event->id)->count(), 'No seat is given.');
    }
}
