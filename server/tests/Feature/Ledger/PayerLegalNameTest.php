<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Support\People\DetailsChange;

/**
 * The payer's legal name on an invoice and a payment (docs/design.md MEM-13, SEC-10, PAY-5): the payer
 * reads it on their own, and so does a key that may read people, on the reads and the lists alike. A key
 * that sees the money alone is given no payer, and so no legal name. An adult of the household who reads
 * the payer's money does not see the payer's profile, and is not given it.
 */
final class PayerLegalNameTest extends LedgerTestCase
{
    public function test_the_payer_reads_the_legal_name_on_their_own_invoice_and_payment(): void
    {
        $payer = $this->payer('Ada Legal Own', 'Ada Shown');
        $invoice = $this->ledgerRows->invoice($payer, [900]);
        $payment = $this->ledgerRows->pay($invoice);
        [, $own] = $this->signedInWithPersonalToken(person: $payer);

        foreach (['/api/v1/invoices/'.$invoice->public_id => 'raisedFor.legalName', '/api/v1/payments/'.$payment->public_id => 'payerLegalName'] as $read => $field) {
            $this->callOperation('GET', $read, headers: $own)->assertStatus(200)
                ->assertJsonPath('payer.name', 'Ada Shown')->assertJsonPath($field, 'Ada Legal Own');
        }
        foreach (['/api/v1/people/'.$payer->public_id.'/invoices' => 'raisedFor.legalName', '/api/v1/people/'.$payer->public_id.'/payments' => 'payerLegalName'] as $list => $field) {
            $this->callOperation('GET', $list, headers: $own)->assertStatus(200)->assertJsonPath('items.0.'.$field, 'Ada Legal Own');
        }
    }

    public function test_a_key_that_reads_people_is_given_the_legal_name_and_a_key_with_the_money_alone_is_given_no_payer(): void
    {
        $payer = $this->payer('Bea Legal Keyed', 'Bea Shown');
        $invoice = $this->ledgerRows->invoice($payer, [700]);
        $payment = $this->ledgerRows->pay($invoice);
        $money = [Permission::MoneyInvoiceView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyInvoiceView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyAccountView];
        $people = $this->key([...$money, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $alone = $this->key($money);

        foreach (['/api/v1/invoices/'.$invoice->public_id => 'raisedFor.legalName', '/api/v1/payments/'.$payment->public_id => 'payerLegalName'] as $read => $field) {
            $this->callOperation('GET', $read, headers: $people)->assertStatus(200)->assertJsonPath($field, 'Bea Legal Keyed');
            $refused = $this->callOperation('GET', $read, headers: $alone)->assertStatus(404);
            $this->assertStringNotContainsString('Bea Legal Keyed', (string) $refused->getContent());
        }
        foreach (['/api/v1/invoices?personId='.$payer->public_id => 'raisedFor.legalName', '/api/v1/payments?personId='.$payer->public_id => 'payerLegalName'] as $list => $field) {
            $this->callOperation('GET', $list, headers: $people)->assertStatus(200)->assertJsonPath('items.0.'.$field, 'Bea Legal Keyed');
            $refused = $this->callOperation('GET', $list, headers: $alone)->assertStatus(403)->assertJsonPath('error.permission', 'members.person.view');
            $this->assertStringNotContainsString('Bea Legal Keyed', (string) $refused->getContent());
        }
    }

    public function test_an_adult_of_the_household_reads_the_payers_money_without_the_legal_name(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->people->household();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonRecords::class)->changeDetails($payer, new DetailsChange(displayName: 'Household Shown')));
        $invoice = $this->ledgerRows->invoice($payer, [1100]);
        $payment = $this->ledgerRows->pay($invoice, 400);
        [, $asAdult] = $this->signedIn(person: $adult);

        $reads = ['/api/v1/invoices/'.$invoice->public_id => null, '/api/v1/payments/'.$payment->public_id => null, '/api/v1/people/'.$payer->public_id.'/invoices' => 'items', '/api/v1/people/'.$payer->public_id.'/payments' => 'items'];
        foreach ($reads as $read => $items) {
            $response = $this->callOperation('GET', $read, headers: $asAdult)->assertStatus(200);
            $answer = (array) ($items === null ? $response->json() : $response->json('items.0'));
            $this->assertSame('Household Shown', $answer['payer']['name'] ?? null, $read);
            $this->assertArrayNotHasKey('payerLegalName', $answer, $read);
            $this->assertArrayNotHasKey('raisedFor', $answer, $read);
            $this->assertStringNotContainsString($payer->legal_name, (string) $response->getContent(), $read);
        }
    }

    /**
     * A payer whose legal name and display name differ.
     *
     * @param  string  $legal  The legal name.
     * @param  string  $display  The display name.
     */
    private function payer(string $legal, string $display): Person
    {
        $changed = $this->app->make(PersonRecords::class)->changeDetails($this->people->person(name: $legal), new DetailsChange(displayName: $display));
        $this->assertInstanceOf(Person::class, $changed);

        return $changed;
    }

    /**
     * A key made through the operation by an admin who holds what it is given.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that names it.
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, ...$permissions]);
        $key = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }
}
