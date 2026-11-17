<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\PaymentMethods;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;

/**
 * The payments tag's operations through the whole API layer (docs/design.md PAY-3, PAY-9, PAY-16, PAY-19,
 * PAY-48, D197, SEC-10, SEC-59, SEC-62, PRM-14, API-4): the payer charges their own invoice with no reauthentication,
 * and a repeat charges nothing more; a call with no idempotency key is refused and charges nothing; an
 * admin who charges it for the payer gives a recent reauthentication and is named on the charge; a key is refused;
 * another person's invoice, charge and methods are not found; an undeclared field is refused; and no
 * answer may be stored.
 */
final class PaymentOperationsTest extends PaymentsTestCase
{
    public function test_a_payer_charges_their_own_invoice_with_no_reauthentication_and_a_repeat_charges_nothing_more(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [1500]);
        $this->reauthentications->given = false;
        $headers = [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value];

        $response = $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $headers)->assertStatus(202)
            ->assertJsonPath('state', 'ordered')->assertJsonPath('amount.amount', 1500)->assertJsonPath('payer.id', $payer->public_id)
            ->assertJsonPath('lines.0.invoiceId', $invoice->public_id)->assertHeader('Cache-Control', 'no-store');
        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $headers)->assertStatus(202)->assertJsonPath('id', $response->json('id'));
        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $as)->assertStatus(202)->assertJsonPath('id', $response->json('id'));

        $this->assertSame([], array_filter($this->reauthentications->asked, static fn (array $asked): bool => $asked[1] === 'payInvoiceWithSavedMethod'), 'The payer is asked for no reauthentication.');
        $charge = $this->stored(Charge::class)->where('public_id', $response->json('id'))->sole();
        $this->assertTrue($charge->payer_present);
        $this->assertNull($charge->ordered_by_person_id);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->work();
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'succeeded')
            ->assertJsonPath('failureReason', null)->assertHeader('Cache-Control', 'no-store');
        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $as)->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');
    }

    public function test_an_admin_charges_an_invoice_for_its_payer_with_a_recent_reauthentication_and_is_named_on_the_charge(): void
    {
        $plugin = $this->fakePlugin();
        [$admin, $as] = $this->signedIn([Permission::MoneyInvoicePay, Permission::MoneyPaymentView, Permission::MembersPersonView, Permission::MembersMembershipAssign]);
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [800]);
        $this->reauthentications->given = false;

        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertContains(['recent', 'payInvoiceWithSavedMethod', [$invoice->public_id]], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1], $asked[2]], $this->reauthentications->asked));

        $this->reauthentications->given = true;
        $response = $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $as)->assertStatus(202)->assertJsonPath('payer.id', $payer->public_id);

        $charge = $this->stored(Charge::class)->where('public_id', $response->json('id'))->sole();
        $this->assertSame($admin->id, $charge->ordered_by_person_id);
        $this->assertFalse($charge->payer_present, 'An order made for the payer is not dropped as one the payer walked away from.');
    }

    public function test_charging_a_saved_method_is_for_a_person_and_never_a_key(): void
    {
        $this->assertTrue(Permission::MoneyInvoicePay->personOnly());
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::MoneyInvoicePay, Permission::MoneyTaxTableView]);
        $body = ['name' => 'Key '.$this->ids->next()->value, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z')];
        $this->assertNotSame(201, $this->callOperation('POST', '/api/v1/integrationKeys', [...$body, 'permissions' => [Permission::MoneyInvoicePay->value]], $admin)->getStatusCode(), 'No key is given the permission.');
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [...$body, 'permissions' => [Permission::MoneyTaxTableView->value]], $admin)->assertStatus(201)->json('key');
        $invoice = $this->ledgerRows->invoice(amounts: [500]);

        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, ['MH-Integration-Key' => (string) $key])->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.invoice.pay');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $invoice->payer_person_id)->count());
    }

    public function test_another_person_s_invoice_charge_and_methods_are_not_found_and_an_undeclared_field_is_refused(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [600]);
        $charge = $this->payments->charge($invoice);
        [, $other] = $this->signedIn();
        $method = $this->app->make(PaymentMethods::class)->savedFor($payer);
        $this->assertInstanceOf(PaymentMethod::class, $method);
        $jobs = $this->waiting();

        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, [...$other, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(404);
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, headers: $other)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/paymentMethods', headers: $other)->assertStatus(404);
        $this->callOperation('DELETE', '/api/v1/people/'.$payer->public_id.'/paymentMethods/'.$method->public_id, headers: $other)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/charges/'.$this->unknownId()->value, headers: $other)->assertStatus(404);
        [, $own] = $this->signedIn(person: $payer);
        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', ['amount' => 1], $own)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id.'?full=1', headers: $own)->assertStatus(400);

        $this->assertSame($jobs, $this->waiting(), 'Nothing was ordered.');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertTrue($this->stored(PaymentMethod::class)->whereKey($method->id)->sole()->isLive());
    }

    public function test_a_charge_sent_without_a_key_is_refused_and_charges_nothing(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [1500]);
        $this->freshKeyForEachWrite = false;

        for ($sent = 0; $sent < 2; $sent++) {
            $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $as)->assertStatus(400)
                ->assertJsonPath('error.code', 'idempotencyKeyNeeded')->assertJsonPath('error.fields.Idempotency-Key', 'The operation takes an idempotency key.');
        }

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(0, $this->waiting(), 'Nothing was ordered.');
        $this->assertSame(1500, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'Nothing of the invoice is paid.');
    }

    public function test_an_invoice_raised_in_another_currency_than_the_organization_s_now_is_refused_and_nothing_is_ordered(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [1500]);
        $this->assertSame(self::CURRENCY, $invoice->currency);
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, 'EUR');

        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $as)->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused');

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(0, $this->waiting(), 'Nothing was ordered.');
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, self::CURRENCY);
        $charged = $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $as)->assertStatus(202)->assertJsonPath('amount.currency', self::CURRENCY);
        $this->assertSame(self::CURRENCY, $this->stored(Charge::class)->where('public_id', $charged->json('id'))->sole()->currency, 'The charge is written in the invoice\'s currency.');
    }

    public function test_an_invoice_with_no_saved_method_to_charge_is_refused_and_nothing_is_ordered(): void
    {
        $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $invoice = $this->ledgerRows->invoice($payer, [300]);

        $this->callOperation('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, $as)->assertStatus(422)->assertJsonPath('error.code', 'noSavedMethod');

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(0, $this->waiting());
    }

    public function test_a_person_reads_their_saved_method_s_hints_alone_and_whether_it_runs_out_before_it_renews(): void
    {
        $plugin = $this->fakePlugin();
        $membership = $this->fixture->inGoodStanding();
        $payer = $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();
        $saved = $this->fakeMethod(expiryYear: (int) now()->subYear()->format('Y'), expiryMonth: 1);
        $method = $this->payments->savedMethod($payer, $plugin, $saved);
        [, $own] = $this->signedIn(scope: TokenScope::PersonalToken, person: $payer);

        $response = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/paymentMethods', headers: $own)->assertStatus(200)
            ->assertJsonPath('items.0.id', $method->public_id)->assertJsonPath('items.0.lastFour', '4242')->assertJsonPath('items.0.brand', 'Fake')
            ->assertJsonPath('items.0.pluginId', $plugin->id->value)->assertJsonPath('items.0.runsOutBeforeNextRenewal', true)
            ->assertHeader('Cache-Control', 'no-store');

        $this->assertStringNotContainsString($saved->token, (string) $response->getContent());
        $later = $this->payments->savedMethod($payer, $plugin, $this->fakeMethod());
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/paymentMethods', headers: $own)->assertStatus(200)
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $later->public_id)->assertJsonPath('items.0.runsOutBeforeNextRenewal', false);
    }

    public function test_a_person_removes_their_own_saved_method_behind_a_standing_reauthentication_and_its_removal_is_carried_out(): void
    {
        $plugin = $this->fakePlugin();
        [$person, $as] = $this->signedIn();
        $saved = $this->fakeMethod();
        $method = $this->payments->savedMethod($person, $plugin, $saved);
        [, $admin] = $this->signedIn([Permission::MoneyPaymentMethodView, Permission::MoneyInvoicePay, Permission::MembersPersonView]);

        $this->callOperation('DELETE', '/api/v1/people/'.$person->public_id.'/paymentMethods/'.$method->public_id, headers: $admin)->assertStatus(404);
        $this->callOperation('DELETE', '/api/v1/people/'.$person->public_id.'/paymentMethods/'.$method->public_id, headers: $as)->assertStatus(204);
        $this->assertContains(['recent', 'removePaymentMethod', [$person->public_id, $method->public_id]], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1], $asked[2]], $this->reauthentications->asked));
        $this->callOperation('DELETE', '/api/v1/people/'.$person->public_id.'/paymentMethods/'.$method->public_id, headers: $as)->assertStatus(404);
        $this->work();

        $this->assertArrayNotHasKey($saved->token, $this->company->methods);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/paymentMethods', headers: $as)->assertStatus(200)->assertJsonCount(0, 'items');
    }

    public function test_an_admin_records_methods_handed_over_to_a_plugin_that_takes_them(): void
    {
        $old = $this->fakePlugin();
        $receiving = $this->fakePlugin();
        $plain = $this->fakePlugin(['abilities' => [PaymentAbility::ChargesSavedMethod->value]]);
        $person = $this->people->person();
        $method = $this->savedFake($person, $old);
        $newToken = 'fake-pm-succeeded-new'.bin2hex(random_bytes(3));
        $this->company->handedOver[$newToken] = new PaymentSavedMethod($newToken, PaymentMethodType::Card, 'Other', $method->last_four, $method->expiry_month, $method->expiry_year);
        [, $as] = $this->signedIn([Permission::MoneySwitchManage]);
        $body = ['pairs' => [['oldToken' => $this->app->make(PaymentMethods::class)->tokenOf($method), 'newToken' => $newToken], ['oldToken' => 'fake-pm-nobody-x', 'newToken' => '4111111111111111']]];

        $this->callOperation('POST', '/api/v1/paymentPlugins/'.$plain->id->value.'/handedOverMethods', $body, $as)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered');
        $this->callOperation('POST', '/api/v1/paymentPlugins/'.$receiving->id->value.'/handedOverMethods', $body, $as)->assertStatus(202)
            ->assertJsonPath('ordered', 1)->assertJsonPath('unmatched', [1])->assertHeader('Cache-Control', 'no-store');
        $this->callOperation('POST', '/api/v1/paymentPlugins/'.$receiving->id->value.'/handedOverMethods', [...$body, 'note' => 'x'], $as)->assertStatus(400);
        [, $member] = $this->signedIn();
        $this->callOperation('POST', '/api/v1/paymentPlugins/'.$receiving->id->value.'/handedOverMethods', $body, $member)->assertStatus(403);
        $this->work();

        $saved = $this->app->make(PaymentMethods::class)->savedFor($person);
        $this->assertSame([$receiving->recordId, 'Other'], [$saved?->plugin_id, $saved?->brand]);
        $this->assertSame(1, DB::table('payment_methods')->where('handed_over_from_id', $method->id)->count());
        $this->assertSame(PaymentsChargeState::Ordered, $this->payments->charge($this->ledgerRows->invoice($person, [100]))->state);
    }
}
