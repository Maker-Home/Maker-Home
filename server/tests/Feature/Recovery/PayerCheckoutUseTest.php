<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentPluginUse;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Invoice;
use App\Models\Recovery\RecoveryCase;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Integrations\FakePaymentPlugin;

/**
 * The payment settings' columns a payer asks at a checkout (docs/design.md PAY-4, PAY-24): a pay link's token
 * and a household's payer pay as customers, so their checkout asks a customer's column, never the admin's,
 * and while only the admin's column names a plugin they are told online payment is not set up. A retry
 * asks again the column its start asked, so a household member's own checkout is tried again as a
 * customer's after the household's payer has changed. Money moves, so each rule has its test.
 */
final class PayerCheckoutUseTest extends RecoveryTestCase
{
    public function test_a_pay_link_s_token_pays_as_a_customer(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'neverWorks', InvoiceLineType::MembershipTerm);
        $token = $this->exchanged($this->linkSecret($this->openCase($invoice, $charge)));

        $this->onlyAdmin();
        $this->startAt($invoice, $token)->assertStatus(422)->assertJsonPath('error.code', 'pluginNotOffered')->assertJsonPath('error.message', 'Online payment isn\'t set up yet.');
        $this->onlyCustomers();
        $this->startAt($invoice, $token)->assertStatus(201);
    }

    public function test_a_household_s_payer_pays_another_member_s_invoice_as_a_customer(): void
    {
        $family = $this->fixture->family();
        ['invoice' => $invoice] = $this->chargedInvoice($family['payer'], 'neverWorks', InvoiceLineType::MembershipTerm, $family['membership']->public_id);
        [, $as] = $this->signedIn(person: $family['payer']);

        $this->onlyAdmin();
        $this->startAt($invoice, $as)->assertStatus(422)->assertJsonPath('error.message', 'Online payment isn\'t set up yet.');
        $this->onlyCustomers();
        $this->startAt($invoice, $as)->assertStatus(201);
    }

    public function test_a_household_member_s_own_retry_after_the_payer_changed_asks_the_customer_s_column_its_start_asked(): void
    {
        $family = $this->fixture->family();
        ['invoice' => $invoice] = $this->chargedInvoice($family['payer'], 'neverWorks', InvoiceLineType::MembershipTerm, $family['membership']->public_id);
        [, $as] = $this->signedIn(person: $family['payer']);
        $this->onlyCustomers();
        $started = $this->startAt($invoice, $as)->assertStatus(201);
        $checkoutId = (string) $started->json('checkout.id');
        $checkout = $this->stored(Checkout::class)->where('public_id', $checkoutId)->sole();
        $this->assertInstanceOf(PaymentPluginUse::class, $checkout->plugin_use);
        $this->assertTrue($checkout->plugin_use->isCustomers(), 'The payer began it as a customer.');
        $entry = ['checkout' => FakePaymentPlugin::checkoutId($checkout->charge_reference), 'testOutcome' => 'payerMustAct'];
        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$checkoutId.'/complete', ['secret' => (string) $started->json('secret'), 'entry' => $entry])->assertStatus(202);
        $this->work();

        $this->assertTrue($this->app->make(HouseholdRepository::class)->changePayer($family['household'], $family['adult']));

        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$checkoutId.'/retry', ['secret' => (string) $started->json('secret')], $as)->assertStatus(200)->assertJsonPath('state', 'open');
    }

    /**
     * Start a checkout of an invoice at the recovery's plugin.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function startAt(Invoice $invoice, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/checkouts', ['invoiceIds' => [$invoice->public_id], 'pluginId' => $this->plugin->id->value], $headers);
    }

    /**
     * Give the plugin a yes in the admin's column alone.
     */
    private function onlyAdmin(): void
    {
        $this->settings->set(PaymentsSettings::PLUGIN_USES, ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => [$this->plugin->id->value]]);
    }

    /**
     * Give the plugin a yes in the customer columns alone.
     */
    private function onlyCustomers(): void
    {
        $this->settings->set(PaymentsSettings::PLUGIN_USES, ['recurringCharges' => [$this->plugin->id->value], 'singlePayments' => [$this->plugin->id->value], 'adminCharges' => []]);
    }

    /**
     * A case's pay link, issued as its messages issue it.
     *
     * @param  RecoveryCase  $case  The case.
     */
    private function linkSecret(RecoveryCase $case): string
    {
        $secret = $this->app->make(SinglePurposeLinkRepository::class)->issue(SinglePurposeLinkType::PayOverdue, $case->public_id);
        if ($secret instanceof Refusal) {
            $this->fail('The link was refused: '.$secret->devMessage);
        }

        return $secret;
    }

    /**
     * The headers of the token a link's secret is exchanged for, through the operation.
     *
     * @param  string  $secret  The secret.
     * @return array<string, string>
     */
    private function exchanged(string $secret): array
    {
        $response = $this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }
}
