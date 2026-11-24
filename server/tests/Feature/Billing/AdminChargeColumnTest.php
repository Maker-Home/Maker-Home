<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\Catalogue\Permission;
use App\Models\Payments\Charge;
use App\Support\Billing\BillingRun;
use App\Support\Payments\PaymentsSettings;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Billing an account now asks the payment settings' column of what an admin may charge to (docs/design.md
 * PAY-4, PAY-46): an admin, or an integration key, charges the payer's saved method only at a payment company
 * that column allows, and is refused in words that say so, with nothing charged; the system's own renewal is
 * charged where the method is saved, whatever any column says. Money moves, so each rule has its test.
 */
final class AdminChargeColumnTest extends BillingTestCase
{
    public function test_an_admin_and_a_key_bill_an_account_now_only_where_the_admin_column_allows_it(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        [, $admin] = $this->signedIn([Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]));
        $this->onlyCustomers();
        $words = "You can't charge a saved payment method at {$this->plugin->name()} for someone else. Allow it in Payment settings first.";

        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, $admin)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', $words);
        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, $key)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', $words);
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Nothing is charged.');

        $this->settings->set(PaymentsSettings::PLUGIN_USES, ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => [$this->plugin->id->value]]);
        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, $key)->assertStatus(202)->assertJsonPath('outcome', 'charged');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
    }

    public function test_the_system_s_own_renewal_is_charged_with_every_column_at_no(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->settings->set(PaymentsSettings::PLUGIN_USES, PaymentsSettings::noUses());

        $run = $this->bill($payer, $today);

        $this->assertInstanceOf(BillingRun::class, $run);
        $this->assertSame('charged', $run->outcome->value);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
    }

    /**
     * Give the billing's plugin a yes in the customer columns alone.
     */
    private function onlyCustomers(): void
    {
        $this->settings->set(PaymentsSettings::PLUGIN_USES, ['recurringCharges' => [$this->plugin->id->value], 'singlePayments' => [$this->plugin->id->value], 'adminCharges' => []]);
    }
}
