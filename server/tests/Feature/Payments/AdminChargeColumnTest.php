<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\Catalogue\Permission;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\Charger;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\ChargeOrder;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The column of the payment settings that says whether an admin may charge to a payment plugin
 * (docs/design.md PAY-4): a charge of a person's saved method that an admin or an integration key orders for
 * them is refused at a plugin without that yes, in words that say so, and nothing is ordered; the same
 * charge is taken with the yes; and the payer's own payment, and an order the system makes, are taken with
 * every column at No, as the customer's checkout is not affected and the renewal is charged where the method
 * is saved. Money moves, so each rule has its test.
 */
final class AdminChargeColumnTest extends PaymentsTestCase
{
    /** What an admin or a key holds to charge an invoice for its payer. */
    private const array PAYS = [Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_an_admin_and_a_key_charge_an_invoice_for_its_payer_only_where_the_admin_column_allows_it(): void
    {
        $plugin = $this->fakePlugin();
        [, $admin] = $this->signedIn(self::PAYS);
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::PAYS));
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $this->uses($plugin, false);
        $words = "You can't charge a saved payment method at {$plugin->name()} for someone else. Allow it in Payment settings first.";

        foreach ([$admin, $key] as $headers) {
            $this->pay($this->ledgerRows->invoice($payer, [800])->public_id, $headers)->assertStatus(422)
                ->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', $words);
        }
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'Nothing is charged.');

        $this->uses($plugin, true);
        foreach ([$admin, $key] as $headers) {
            $this->pay($this->ledgerRows->invoice($payer, [800])->public_id, $headers)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
        }
        $this->assertSame(2, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
    }

    public function test_the_payer_s_own_payment_is_taken_with_every_column_at_no(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $this->savedFake($payer, $plugin);
        $this->settings->set(PaymentsSettings::PLUGIN_USES, PaymentsSettings::noUses());

        $this->payInvoiceFromRead($this->ledgerRows->invoice($payer, [900])->public_id, $as)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
    }

    public function test_each_order_made_for_someone_else_asks_the_admin_column_and_one_the_payer_or_the_system_makes_does_not(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $admin = ActedBy::person($this->people->person());
        $key = ActedBy::key(KeysAlone::make($this->app, $this->people, self::PAYS)->key);
        $this->uses($plugin, false);
        $origins = [PaymentsChargeOrigin::InvoicePayment, PaymentsChargeOrigin::Renewal, PaymentsChargeOrigin::RecoveryRetry, PaymentsChargeOrigin::MembershipChange, PaymentsChargeOrigin::ItemTaken];

        foreach ($origins as $origin) {
            foreach (['an admin' => $admin, 'a key' => $key] as $who => $by) {
                $refused = $this->order($payer, $origin, $by);
                $this->assertInstanceOf(Refusal::class, $refused, "An order of {$origin->value} by {$who} is refused without the yes.");
                $this->assertSame('pluginNotOffered', $refused->code->value);
            }
            $this->assertInstanceOf(Charge::class, $this->order($payer, $origin, null), "The system's own order of {$origin->value} is taken.");
            $this->assertInstanceOf(Charge::class, $this->order($payer, $origin, ActedBy::person($payer)), "The payer's own order of {$origin->value} is taken.");
        }

        $this->uses($plugin, true);
        foreach ($origins as $origin) {
            $this->assertInstanceOf(Charge::class, $this->order($payer, $origin, $admin), "An order of {$origin->value} by an admin is taken with the yes.");
            $this->assertInstanceOf(Charge::class, $this->order($payer, $origin, $key), "An order of {$origin->value} by a key is taken with the yes.");
        }
    }

    /**
     * Charge an invoice of 800 to its payer's saved method, sending what is due, as a key that reads no
     * invoice sends it.
     *
     * @param  string  $invoiceId  The invoice's id.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function pay(string $invoiceId, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoiceId.'/pay', ['expectedTotal' => ['amount' => 800, 'currency' => self::CURRENCY]], $headers);
    }

    /**
     * Order a charge of a new invoice to the payer's saved method, as each part orders one.
     *
     * @param  Person  $payer  Whose method.
     * @param  PaymentsChargeOrigin  $origin  What orders it.
     * @param  ?ActedBy  $by  Who orders it for the payer; null for the system.
     */
    private function order(Person $payer, PaymentsChargeOrigin $origin, ?ActedBy $by): Charge|Refusal
    {
        $invoice = $this->ledgerRows->invoice($payer, [500]);

        return DB::transaction(fn (): Charge|Refusal => $this->app->make(Charger::class)->chargeSavedMethod(new ChargeOrder($payer, $this->app->make(LedgerReader::class)->linesOf($invoice), $origin, 'A charge', false, null, $by)));
    }

    /**
     * Give a plugin a yes in both customer columns, and in the admin's where asked.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  bool  $admin  Whether an admin may charge to it.
     */
    private function uses(InstalledPlugin $plugin, bool $admin): void
    {
        $this->settings->set(PaymentsSettings::PLUGIN_USES, ['recurringCharges' => [$plugin->id->value], 'singlePayments' => [$plugin->id->value], 'adminCharges' => $admin ? [$plugin->id->value] : []]);
    }
}
