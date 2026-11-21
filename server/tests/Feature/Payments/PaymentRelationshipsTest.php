<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Support\Facades\DB;

/**
 * Who reaches the payments operations through a relationship of PRM-15 (docs/design.md PRM-15, D187,
 * D197, R306, SEC-10): a household's payer and another adult of it read each other's saved method's
 * hints and charges, and neither charges nor removes the other's; a person under 18 on the account and a
 * guardian reach none of it. Every refusal is not found, as for a record that does not exist, and leaves
 * no charge, no job and no kept answer.
 */
final class PaymentRelationshipsTest extends PaymentsTestCase
{
    public function test_a_household_s_payer_never_charges_another_adult_s_saved_method_even_with_a_recent_reauthentication(): void
    {
        $plugin = $this->fakePlugin();
        ['payer' => $payer, 'adult' => $adult] = $this->people->household();
        $method = $this->savedFake($adult, $plugin);
        $invoice = $this->ledgerRows->invoice($adult, [2500]);
        [, $as] = $this->signedIn(person: $payer);
        $this->reauthentications->given = true;
        $before = $this->left();

        $this->callOperationFromRead('POST', $this->charging($invoice), null, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame($before, $this->left(), 'No charge, no job and no kept answer.');
        $this->assertSame(0, $this->stored(Charge::class)->where('payment_method_id', $method->id)->count());
        $this->assertSame(2500, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'Nothing of the invoice is paid.');
    }

    public function test_a_household_s_payer_reads_another_adult_s_method_and_charge_and_never_removes_the_method(): void
    {
        $plugin = $this->fakePlugin();
        ['payer' => $payer, 'adult' => $adult] = $this->people->household();
        [$method, , $charge] = $this->recordsOf($adult, $plugin);
        [, $as] = $this->signedIn(person: $payer);
        $before = $this->left();

        $this->callOperation('GET', $this->methodsOf($adult), headers: $as)->assertStatus(200)->assertJsonPath('items.0.id', $method->public_id);
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, headers: $as)->assertStatus(200)->assertJsonPath('id', $charge->public_id);
        $this->callOperationFromRead('DELETE', $this->methodsOf($adult).'/'.$method->public_id, headers: $as)->assertStatus(404);

        $this->assertSame($before, $this->left());
        $this->assertTrue($this->stored(PaymentMethod::class)->whereKey($method->id)->sole()->isLive());
    }

    public function test_another_adult_of_the_household_reads_the_payer_s_method_and_charge_and_never_charges_or_removes(): void
    {
        $plugin = $this->fakePlugin();
        ['payer' => $payer, 'adult' => $adult] = $this->people->household();
        [$method, $invoice, $charge] = $this->recordsOf($payer, $plugin);
        $unpaid = $this->ledgerRows->invoice($payer, [700]);
        [, $as] = $this->signedIn(person: $adult);
        $this->reauthentications->given = true;
        $before = $this->left();

        $this->callOperation('GET', $this->methodsOf($payer), headers: $as)->assertStatus(200)->assertJsonPath('items.0.id', $method->public_id);
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, headers: $as)->assertStatus(200)->assertJsonPath('id', $charge->public_id);
        $this->callOperationFromRead('POST', $this->charging($unpaid), null, $as)->assertStatus(404);
        $this->callOperationFromRead('POST', $this->charging($invoice), null, $as)->assertStatus(404);
        $this->callOperationFromRead('DELETE', $this->methodsOf($payer).'/'.$method->public_id, headers: $as)->assertStatus(404);

        $this->assertSame($before, $this->left());
        $this->assertTrue($this->stored(PaymentMethod::class)->whereKey($method->id)->sole()->isLive());
    }

    public function test_a_person_under_18_on_the_account_reaches_none_of_the_payer_s_methods_charges_or_invoices(): void
    {
        $plugin = $this->fakePlugin();
        ['payer' => $payer, 'minor' => $minor] = $this->people->household();
        [$method, , $charge] = $this->recordsOf($payer, $plugin);
        $unpaid = $this->ledgerRows->invoice($payer, [700]);
        [, $as] = $this->signedIn(person: $minor);
        $this->reauthentications->given = true;
        $before = $this->left();

        $this->callOperation('GET', $this->methodsOf($payer), headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, headers: $as)->assertStatus(404);
        $this->callOperationFromRead('POST', $this->charging($unpaid), null, $as)->assertStatus(404);
        $this->callOperationFromRead('DELETE', $this->methodsOf($payer).'/'.$method->public_id, headers: $as)->assertStatus(404);

        $this->assertSame($before, $this->left());
        $this->assertTrue($this->stored(PaymentMethod::class)->whereKey($method->id)->sole()->isLive());
    }

    public function test_a_guardian_reaches_none_of_their_child_s_methods_charges_or_invoices(): void
    {
        $plugin = $this->fakePlugin();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        [$method, , $charge] = $this->recordsOf($minor, $plugin);
        $unpaid = $this->ledgerRows->invoice($minor, [700]);
        [, $as] = $this->signedIn(person: $guardian);
        $this->reauthentications->given = true;
        $before = $this->left();

        $this->callOperation('GET', $this->methodsOf($minor), headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, headers: $as)->assertStatus(404);
        $this->callOperationFromRead('POST', $this->charging($unpaid), null, $as)->assertStatus(404);
        $this->callOperationFromRead('DELETE', $this->methodsOf($minor).'/'.$method->public_id, headers: $as)->assertStatus(404);

        $this->assertSame($before, $this->left());
        $this->assertTrue($this->stored(PaymentMethod::class)->whereKey($method->id)->sole()->isLive());
    }

    /**
     * A person's saved method, an invoice of theirs and a charge of it, ordered and not yet carried out.
     *
     * @param  Person  $person  Whose.
     * @param  InstalledPlugin  $plugin  The fake plugin.
     * @return array{PaymentMethod, Invoice, Charge}
     */
    private function recordsOf(Person $person, InstalledPlugin $plugin): array
    {
        $method = $this->savedFake($person, $plugin);
        $invoice = $this->ledgerRows->invoice($person, [1200]);

        return [$method, $invoice, $this->payments->charge($invoice)];
    }

    /**
     * What a refused call must leave as it was: every charge, every job waiting and every kept answer.
     *
     * @return array{charges: int, jobs: int, keptAnswers: int}
     */
    private function left(): array
    {
        return ['charges' => DB::table('charges')->count(), 'jobs' => $this->waiting(), 'keptAnswers' => DB::table('idempotency_keys')->count()];
    }

    /**
     * The path that charges an invoice to its payer's saved method.
     *
     * @param  Invoice  $invoice  The invoice.
     */
    private function charging(Invoice $invoice): string
    {
        return '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges';
    }

    /**
     * The path of a person's saved methods.
     *
     * @param  Person  $person  The person.
     */
    private function methodsOf(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/paymentMethods';
    }
}
