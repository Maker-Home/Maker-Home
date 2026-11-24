<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Enums\Catalogue\Permission;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Purchases\PurchaseState;
use App\Models\Payments\Charge;
use App\Services\Purchases\Purchases;
use App\Support\Payments\PaymentsSettings;
use App\Support\Purchases\StartedPurchase;

/**
 * A purchase's charge that sticks before its buyer is on record (docs/design.md PAY-16, PAY-2, SEC-10): it
 * names no payer, so only an admin who may read any charge reads it, with its purchase named, and settles
 * it by hand; a member is answered as for a charge that does not exist. Settled as taken, it places the
 * purchase; settled as not taken, it fails, and the purchase runs out at its time and holds nothing.
 */
final class StuckPurchaseChargeTest extends PurchasesTestCase
{
    public function test_an_admin_reads_a_stuck_charge_with_no_payer_and_a_member_is_answered_as_for_none(): void
    {
        [$started, $charge] = $this->stuck();
        [, $admin] = $this->signedIn([Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $member] = $this->signedIn();

        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, null, $admin)->assertStatus(200)
            ->assertJsonPath('id', $charge->public_id)->assertJsonPath('state', 'pending')->assertJsonPath('payer', null)
            ->assertJsonPath('purchaseId', $started->view->purchase->public_id)->assertJsonPath('amount.amount', 1800)
            ->assertHeader('Cache-Control', 'no-store');
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, null, $member)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('POST', $this->path($charge), ['outcome' => 'notTaken'], [...$member, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value])->assertStatus(403);
        $this->assertSame(PaymentsChargeState::Pending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
    }

    public function test_a_stuck_charge_with_no_payer_settled_as_taken_places_the_purchase(): void
    {
        [$started, $charge] = $this->stuck();
        [, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = true;

        $answer = $this->callOperationFromRead('POST', $this->path($charge), ['outcome' => 'taken', 'companyReference' => 'fake-ch-found-by-hand', 'takenOn' => $this->ledgerRows->day(0)], [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value])
            ->assertStatus(200)->assertJsonPath('state', 'succeeded')->assertJsonPath('purchaseId', $started->view->purchase->public_id);

        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($purchase));
        $this->assertSame([1, 1], [$this->type->places, $this->type->placedTold], 'What it bought is made, and its type told.');
        $this->assertNotNull($purchase->buyer_person_id);
        $this->assertSame($purchase->buyer_person_id, $this->stored(Charge::class)->whereKey($charge->id)->sole()->person_id);
        $this->assertNotNull($answer->json('payer.id'), 'Settled, it names its payer.');
    }

    public function test_a_stuck_charge_with_no_payer_settled_as_not_taken_fails_and_the_purchase_runs_out(): void
    {
        [$started, $charge] = $this->stuck();
        [, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = true;

        $this->callOperationFromRead('POST', $this->path($charge), ['outcome' => 'notTaken'], [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value])
            ->assertStatus(200)->assertJsonPath('state', 'failed')->assertJsonPath('payer', null);

        $purchase = $this->stand($started);
        $purchases = $this->app->make(Purchases::class);
        $this->assertSame(PurchaseState::Expired, $purchases->stateOf($purchase), 'Its time is past and no charge is under way.');
        $this->assertFalse($purchases->openNow()->whereKey($purchase->id)->exists(), 'It holds nothing.');
        $this->assertSame(0, $this->type->places);
        $this->assertNull($purchase->buyer_person_id);
    }

    /**
     * A nonmember's purchase whose charge the payment company holds as pending past the setting's age.
     *
     * @return array{0: StartedPurchase, 1: Charge}
     */
    private function stuck(): array
    {
        $started = $this->purchases->made([1800]);
        [$id] = $this->pay($started, 'pending');
        $charge = $this->stored(Charge::class)->where('public_id', $this->checkoutOf($id)->charge_reference)->sole();
        $this->assertSame([PaymentsChargeState::Pending, null], [$charge->state, $charge->person_id]);
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();

        return [$started, $charge];
    }

    /**
     * The path that settles a charge by hand.
     *
     * @param  Charge  $charge  The charge.
     */
    private function path(Charge $charge): string
    {
        return '/api/v1/charges/'.$charge->public_id.'/settle';
    }
}
