<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\SignIn\SignInFactor;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Support\Payments\PaymentsSettings;
use Illuminate\Support\Facades\DB;
use Tests\Support\Roles\GivesPermissions;

/**
 * settleChargeByHand for a caller who holds its permission and not the sight of the payer's money
 * (docs/design.md PAY-16, API-26, SEC-28), on a charge with no payer on record yet, as a purchase's is: the
 * charge's fields are all of the money class, so the caller is given no version of it to send, is asked no tag,
 * and is answered as for a charge that does not exist, as its read answers them; nothing is settled.
 */
final class SettleUnseenChargeTest extends PaymentsTestCase
{
    use GivesPermissions;

    public function test_a_caller_who_may_settle_but_not_see_the_payers_money_is_answered_not_found_and_nothing_is_settled(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin, 'pending');
        $invoice = $this->ledgerRows->invoice($payer, [1800]);
        $charge = $this->payments->charge($invoice);
        $this->work();
        // As a purchase's charge stands until its buyer is on record: no payer, so no person's sight decides it.
        $unpaid = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $unpaid->person_id = null;
        DB::transaction(static fn (): bool => $unpaid->save());
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);
        $this->givePermissions($made['person'], [Permission::MoneyChargeSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $as = $made['headers'];
        $this->reauthentications->given = true;

        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, [], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', '/api/v1/charges/'.$charge->public_id.'/settle', ['outcome' => 'notTaken'], [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value, 'If-Match' => '"r1-unseen"'])
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame(PaymentsChargeState::Pending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame(0, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
    }
}
