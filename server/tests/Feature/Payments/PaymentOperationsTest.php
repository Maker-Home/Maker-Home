<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Enums\Catalogue\Permission;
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
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * The payments tag's operations through the whole API layer: the payer charges their own invoice once under a key, an
 * admin gives a reauthentication and is named on the charge, and another person's records are not found (PAY-3, PAY-9,
 * PAY-16, PAY-19, PAY-48, PRM-15, SEC-10, SEC-59, SEC-62, PRM-14, API-4).
 */
final class PaymentOperationsTest extends PaymentsTestCase
{
    public function test_what_a_charge_pays_is_listed_in_order_a_page_at_a_time_to_its_payer_and_refused_to_another_person(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        [, $other] = $this->signedIn();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [1500, 500]);
        $chargeId = (string) $this->payInvoiceFromRead($invoice->public_id, [...$as, 'Idempotency-Key' => 'pay-'.self::idempotencyKey()])->assertStatus(202)->json('charge.id');
        $path = '/api/v1/charges/'.$chargeId.'/lines';

        $first = $this->callOperation('GET', $path.'?limit=1', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([[$invoice->public_id, 1500]], array_map(static fn (array $line): array => [$line['invoiceId'], $line['amount']['amount']], (array) $first->json('items')));
        $next = $this->callOperation('GET', $path.'?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);
        $this->assertSame([[$invoice->public_id, 500]], array_map(static fn (array $line): array => [$line['invoiceId'], $line['amount']['amount']], (array) $next->json('items')), 'In order.');
        $this->assertNull($next->json('nextCursor'));

        $this->callOperation('GET', $path, headers: $other)->assertStatus(403);
    }

    public function test_a_payer_charges_their_own_invoice_with_no_reauthentication_and_a_repeat_charges_nothing_more(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [1500]);
        $this->reauthentications->given = false;
        $headers = [...$as, 'Idempotency-Key' => 'pay-'.self::idempotencyKey()];

        $response = $this->payInvoiceFromRead($invoice->public_id, $headers)->assertStatus(202)
            ->assertJsonPath('charge.state', 'ordered')->assertJsonPath('charge.amount.amount', 1500)->assertJsonPath('charge.payer.id', $payer->public_id)
            ->assertHeader('Cache-Control', 'no-store');
        $this->callOperation('GET', '/api/v1/charges/'.$response->json('charge.id').'?include=lines', headers: $as)->assertStatus(200)->assertJsonPath('included.lines.items.0.invoiceId', $invoice->public_id);
        $this->payInvoiceFromRead($invoice->public_id, $headers)->assertStatus(202)->assertJsonPath('charge.id', $response->json('charge.id'));
        $this->payInvoiceFromRead($invoice->public_id, $as)->assertStatus(202)->assertJsonPath('charge.id', $response->json('charge.id'));

        $this->assertSame([], array_filter($this->reauthentications->asked, static fn (array $asked): bool => $asked[1] === 'payInvoiceWithSavedMethod'), 'The payer is asked for no reauthentication.');
        $charge = $this->stored(Charge::class)->where('public_id', $response->json('charge.id'))->sole();
        $this->assertTrue($charge->payer_present);
        $this->assertNull($charge->ordered_by_person_id);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->work();
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'succeeded')
            ->assertJsonPath('failureReason', null)->assertHeader('Cache-Control', 'no-store');
        $this->payInvoiceFromRead($invoice->public_id, $as)->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');
    }

    public function test_an_admin_charges_an_invoice_for_its_payer_with_a_recent_reauthentication_and_is_named_on_the_charge(): void
    {
        $plugin = $this->fakePlugin();
        [$admin, $as] = $this->signedIn([Permission::MoneyInvoicePay, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MoneyAccountChargeDue, Permission::MembersPersonView]);
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [800]);
        $this->reauthentications->given = false;

        $this->payInvoiceFromRead($invoice->public_id, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertContains(['recent', 'payInvoiceWithSavedMethod', [$invoice->public_id]], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1], $asked[2]], $this->reauthentications->asked));

        $this->reauthentications->given = true;
        $response = $this->payInvoiceFromRead($invoice->public_id, $as)->assertStatus(202)->assertJsonPath('charge.payer.id', $payer->public_id);

        $charge = $this->stored(Charge::class)->where('public_id', $response->json('charge.id'))->sole();
        $this->assertSame($admin->id, $charge->ordered_by_person_id);
        $this->assertFalse($charge->payer_present, 'An order made for the payer is not dropped as one the payer walked away from.');
    }

    public function test_another_person_s_invoice_charge_and_methods_are_refused_and_an_undeclared_field_is_refused(): void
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

        $this->payInvoiceFromRead($invoice->public_id, [...$other, 'Idempotency-Key' => 'pay-'.self::idempotencyKey()])->assertStatus(403);
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, headers: $other)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/paymentMethods', headers: $other)->assertStatus(403);
        $this->callOperationFromRead('DELETE', '/api/v1/people/'.$payer->public_id.'/paymentMethods/'.$method->public_id, headers: $other)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/charges/'.$this->unknownId()->value, headers: $other)->assertStatus(403);
        [, $own] = $this->signedIn(person: $payer);
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/pay', ['amount' => 1], $own)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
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
            $this->payInvoiceFromRead($invoice->public_id, $as)->assertStatus(400)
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

        $this->payInvoiceFromRead($invoice->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused');

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(0, $this->waiting(), 'Nothing was ordered.');
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, self::CURRENCY);
        $charged = $this->payInvoiceFromRead($invoice->public_id, $as)->assertStatus(202)->assertJsonPath('charge.amount.currency', self::CURRENCY);
        $this->assertSame(self::CURRENCY, $this->stored(Charge::class)->where('public_id', $charged->json('charge.id'))->sole()->currency, 'The charge is written in the invoice\'s currency.');
    }

    public function test_an_invoice_with_no_saved_method_to_charge_is_refused_and_nothing_is_ordered(): void
    {
        $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $invoice = $this->ledgerRows->invoice($payer, [300]);

        $this->payInvoiceFromRead($invoice->public_id, $as)->assertStatus(422)->assertJsonPath('error.code', 'noSavedMethod');

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertSame(0, $this->waiting());
    }

    public function test_a_person_reads_their_saved_method_s_hints_alone_and_whether_it_expires_before_it_renews(): void
    {
        $plugin = $this->fakePlugin();
        $membership = $this->fixture->inGoodStanding();
        $payer = $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();
        $saved = $this->fakeMethod(expiryYear: (int) now()->subYear()->format('Y'), expiryMonth: 1);
        $method = $this->payments->savedMethod($payer, $plugin, $saved);
        [, $own] = $this->signedInWithPersonalToken(person: $payer);

        $response = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/paymentMethods', headers: $own)->assertStatus(200)
            ->assertJsonPath('items.0.id', $method->public_id)->assertJsonPath('items.0.lastFour', '4242')->assertJsonPath('items.0.brand', 'Fake')
            ->assertJsonPath('items.0.plugin.id', $plugin->id->value)->assertJsonPath('items.0.expiresBeforeNextRenewal', true)
            ->assertHeader('Cache-Control', 'no-store');

        $this->assertStringNotContainsString($saved->token, (string) $response->getContent());
        $later = $this->payments->savedMethod($payer, $plugin, $this->fakeMethod());
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/paymentMethods', headers: $own)->assertStatus(200)
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $later->public_id)->assertJsonPath('items.0.expiresBeforeNextRenewal', false);
    }

    public function test_a_person_removes_their_own_saved_method_behind_a_standing_reauthentication_and_its_removal_is_carried_out(): void
    {
        $plugin = $this->fakePlugin();
        [$person, $as] = $this->signedIn();
        $saved = $this->fakeMethod();
        $method = $this->payments->savedMethod($person, $plugin, $saved);
        [, $admin] = $this->signedIn([Permission::MoneyPaymentMethodView, Permission::MoneyInvoicePay, Permission::MembersPersonView]);

        $this->callOperationFromRead('DELETE', '/api/v1/people/'.$person->public_id.'/paymentMethods/'.$method->public_id, headers: $admin)->assertStatus(403);
        $this->callOperationFromRead('DELETE', '/api/v1/people/'.$person->public_id.'/paymentMethods/'.$method->public_id, headers: $as)->assertStatus(204);
        $this->assertContains(['recent', 'removePaymentMethod', [$person->public_id, $method->public_id]], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1], $asked[2]], $this->reauthentications->asked));
        $this->callOperationFromRead('DELETE', '/api/v1/people/'.$person->public_id.'/paymentMethods/'.$method->public_id, headers: $as)->assertStatus(404);
        $this->work();

        $this->assertArrayNotHasKey($saved->token, $this->provider->methods);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/paymentMethods', headers: $as)->assertStatus(200)->assertJsonCount(0, 'items');
    }

    public function test_a_saved_method_at_a_plugin_the_payment_settings_offer_in_no_column_is_still_removed(): void
    {
        $plugin = $this->fakePlugin();
        GivenPaymentPluginUses::remove($this->settings, $plugin);
        [$person, $as] = $this->signedIn();
        $saved = $this->fakeMethod();
        $method = $this->payments->savedMethod($person, $plugin, $saved);

        $this->callOperationFromRead('DELETE', '/api/v1/people/'.$person->public_id.'/paymentMethods/'.$method->public_id, headers: $as)->assertStatus(204);
        $this->work();

        $this->assertArrayNotHasKey($saved->token, $this->provider->methods, 'The company forgot the method.');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/paymentMethods', headers: $as)->assertStatus(200)->assertJsonCount(0, 'items');
    }

    public function test_an_admin_records_methods_handed_over_to_a_plugin_that_takes_them(): void
    {
        $old = $this->fakePlugin();
        $receiving = $this->fakePlugin();
        $plain = $this->fakePlugin(['abilities' => [PaymentAbility::ChargesPaymentMethods->value]]);
        $person = $this->people->person();
        $method = $this->savedFake($person, $old);
        $newToken = 'fake-pm-succeeded-new'.bin2hex(random_bytes(3));
        $this->provider->handedOver[$newToken] = new SavedPaymentMethod($newToken, PaymentMethodType::Card, 'Other', $method->last_four, $method->expiry_month, $method->expiry_year);
        [, $as] = $this->signedIn([Permission::MoneyBillerSwitchRecordHandedOverMethods]);
        $body = ['pairs' => [['oldToken' => $this->app->make(PaymentMethods::class)->tokenOf($method), 'newToken' => $newToken], ['oldToken' => 'fake-pm-nobody-x', 'newToken' => '4111111111111111']]];

        $this->callOperationFromRead('POST', '/api/v1/paymentPlugins/'.$plain->id->value.'/recordHandedOverMethods', $body, $as)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered');
        $this->callOperationFromRead('POST', '/api/v1/paymentPlugins/'.$receiving->id->value.'/recordHandedOverMethods', $body, $as)->assertStatus(202)
            ->assertJsonPath('ordered', 1)->assertJsonPath('unmatched', [1])->assertHeader('Cache-Control', 'no-store');
        $this->callOperationFromRead('POST', '/api/v1/paymentPlugins/'.$receiving->id->value.'/recordHandedOverMethods', [...$body, 'note' => 'x'], $as)->assertStatus(400);
        [, $member] = $this->signedIn();
        $this->callOperationFromRead('POST', '/api/v1/paymentPlugins/'.$receiving->id->value.'/recordHandedOverMethods', $body, $member)->assertStatus(403);
        $this->work();

        $saved = $this->app->make(PaymentMethods::class)->savedFor($person);
        $this->assertSame([$receiving->recordId, 'Other'], [$saved?->plugin_id, $saved?->brand]);
        $this->assertSame(1, DB::table('payment_methods')->where('handed_over_from_id', $method->id)->count());
        $this->assertSame(PaymentsChargeState::Ordered, $this->payments->charge($this->ledgerRows->invoice($person, [100]))->state);
    }
}
