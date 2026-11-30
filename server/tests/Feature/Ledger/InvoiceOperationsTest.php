<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Ledger\LineTax;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The operations on invoices (docs/design.md PAY-5, PAY-13, PAY-19, PRM-15, SEC-10, D187): raiseInvoice
 * by hand through the price quote with its reauthentication, once for one key; createInvoiceAdjustment, answered with the adjustment; readInvoice and
 * listPersonInvoices for the payer and the adults on their account and nobody else; and listInvoices with
 * its filters, every figure worked out as it is read and never stored along the way.
 * A key alone adjusts a line in the name of the key.
 */
final class InvoiceOperationsTest extends LedgerTestCase
{
    /** The fields of an invoice, in their order, for a caller who sees the admin class too. */
    private const array FIELDS = ['id', 'etag', 'reference', 'payer', 'raisedFor', 'reassigned', 'type', 'state', 'reason', 'raisedAt', 'dueOn', 'overdue', 'lines', 'total', 'tax', 'paid', 'owed', 'payments', 'broughtByImport', 'checkoutUse', 'raisedByIntegrationKey', 'creditApplied', 'amountDue'];

    public function test_an_admin_raises_an_invoice_by_hand_priced_through_the_quote_and_the_payer_is_told(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MoneyInvoiceCreate, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $payer = $this->people->person();
        $this->quotes->tax($payer->public_id, [new LineTax('Sales tax', 70000, $this->ledgerRows->money(105))]);

        $response = $this->callOperationFromRead('POST', '/api/v1/invoices', [
            'personId' => $payer->public_id,
            'lines' => [['type' => 'fee', 'words' => 'A replaced blade', 'amount' => ['amount' => 1500, 'currency' => self::CURRENCY]]],
            'reason' => 'The blade broken in the shop.',
            'dueOn' => $this->ledgerRows->day(14),
        ], $as);

        $response->assertStatus(201);
        $this->assertSame(self::FIELDS, array_values(array_diff(array_keys((array) $response->json()), ['raisedByPersonId'])));
        $response->assertJsonPath('payer', ['id' => $payer->public_id, 'name' => $payer->display_name])->assertJsonPath('type', 'byHand')->assertJsonPath('state', 'open')
            ->assertJsonPath('total.amount', 1605)->assertJsonPath('tax.amount', 105)->assertJsonPath('owed.amount', 1605)
            ->assertJsonPath('lines.0.taxes.0.name', 'Sales tax')->assertJsonPath('lines.0.forId', $payer->public_id)
            ->assertJsonPath('dueOn', $this->ledgerRows->day(14))->assertJsonPath('overdue', false)
            ->assertJsonPath('reference', substr((string) $response->json('id'), 0, 8));
        $this->assertSame([['fresh' => 'recent', 'operation' => 'raiseInvoice']], ApiTestCase::withoutTags(array_map(static fn (array $asked): array => ['fresh' => $asked[0]->value, 'operation' => $asked[1]], $this->reauthentications->asked)));
        $this->assertSame($payer->public_id, $this->quotes->requests[0]->payerPersonId, 'The quote priced the line for the payer.');
        $invoice = $this->stored(Invoice::class)->where('public_id', $response->json('id'))->sole();
        $this->assertSame($admin->id, $invoice->raised_by_person_id);
        $entry = DB::table('audit_entries')->where('record_type', 'invoice')->where('record_public_id', $invoice->public_id)->sole();
        $this->assertSame([$admin->public_id, 'raiseInvoice'], [$entry->actor_person_id, $entry->operation_id]);
        $this->assertSame([LedgerNotices::INVOICE_RAISED], $this->noticesQueued($invoice->public_id));
    }

    public function test_a_repeat_with_the_same_idempotency_key_raises_one_invoice(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyInvoiceCreate, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $payer = $this->people->person();
        $headers = [...$as, 'Idempotency-Key' => 'raise-'.$this->unknownId()->value];
        $body = ['personId' => $payer->public_id, 'lines' => [['type' => 'fee', 'words' => 'A lost key', 'amount' => ['amount' => 1000, 'currency' => self::CURRENCY]]], 'reason' => 'A key not given back.'];

        $first = $this->callOperationFromRead('POST', '/api/v1/invoices', $body, $headers)->assertStatus(201);
        $again = $this->callOperationFromRead('POST', '/api/v1/invoices', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count());
        $this->assertCount(1, $this->noticesQueued((string) $first->json('id')));
    }

    public function test_a_raise_is_refused_without_its_reauthentication_its_permission_a_payer_a_price_or_the_currency_and_writes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyInvoiceCreate, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        [, $plain] = $this->signedIn([Permission::MoneyInvoiceView]);
        $payer = $this->people->person();
        $line = ['type' => 'fee', 'words' => 'A fee', 'amount' => ['amount' => 900, 'currency' => self::CURRENCY]];
        $body = ['personId' => $payer->public_id, 'lines' => [$line], 'reason' => 'A fee.'];
        $before = $this->stored(Invoice::class)->count();

        $this->callOperationFromRead('POST', '/api/v1/invoices', $body, $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('POST', '/api/v1/invoices', [...$body, 'personId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', '/api/v1/invoices', [...$body, 'lines' => [[...$line, 'type' => 'membershipTerm']]], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['lines.0.type']]]);
        foreach (['noShowFee', 'noSuchType'] as $unknown) {
            $this->callOperationFromRead('POST', '/api/v1/invoices', [...$body, 'lines' => [[...$line, 'type' => $unknown]]], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['lines.0.type']]]);
        }
        $this->callOperationFromRead('POST', '/api/v1/invoices', [...$body, 'total' => 900], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['total']]]);
        $this->callOperationFromRead('POST', '/api/v1/invoices', [...$body, 'blocksRegistrations' => true], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['blocksRegistrations']]]);
        $this->callOperationFromRead('POST', '/api/v1/invoices', [...$body, 'lines' => [[...$line, 'amount' => ['amount' => 900, 'currency' => 'EUR']]]], $as)->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused');
        $this->quotes->refuseWith(RefusalCode::PriceUnavailable);
        $this->callOperationFromRead('POST', '/api/v1/invoices', $body, $as)->assertStatus(503)->assertJsonPath('error.code', 'priceUnavailable');
        $this->reauthentications->given = false;
        $this->callOperationFromRead('POST', '/api/v1/invoices', $body, $as)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame($before, $this->stored(Invoice::class)->count());
    }

    public function test_a_payer_reads_their_own_invoice_and_another_persons_is_refused(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1200, 300]);
        $this->ledgerRows->pay($invoice, 500);
        [, $own] = $this->signedInWithPersonalToken(person: $payer);
        [, $other] = $this->signedIn();
        $entries = $this->auditEntries();

        $response = $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $own)->assertStatus(200);

        $response->assertJsonPath('state', 'partPaid')->assertJsonPath('paid.amount', 500)->assertJsonPath('owed.amount', 1000)
            ->assertJsonPath('lines.0.state', 'partPaid')->assertJsonPath('lines.1.state', 'open')->assertJsonPath('payments.0.amount.amount', 500);
        $this->assertArrayNotHasKey('raisedByPersonId', (array) $response->json(), 'The admin class is not the payer\'s to see.');
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/invoices/'.$this->unknownId()->value, headers: $own)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/invoices', headers: $own)->assertStatus(200)->assertJsonPath('items.0.id', $invoice->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/invoices', headers: $other)->assertStatus(403);
        $this->assertSame($entries, $this->auditEntries(), 'Reading stores nothing.');
    }

    public function test_an_adult_on_the_account_reads_the_payers_invoice_and_a_person_under_18_on_it_reads_none(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
        $invoice = $this->ledgerRows->invoice($payer, [4000]);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asMinor] = $this->signedIn(person: $minor);

        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $asAdult)->assertStatus(200)->assertJsonPath('owed.amount', 4000);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $asMinor)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/invoices', headers: $asMinor)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id, headers: $asMinor)->assertStatus(403);
    }

    public function test_the_payer_of_a_household_reads_an_adults_own_invoice_and_balance(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->people->household();
        $invoice = $this->ledgerRows->invoice($adult, [1800]);
        [, $asPayer] = $this->signedIn(person: $payer);

        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $asPayer)->assertStatus(200)->assertJsonPath('payer.id', $adult->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$adult->public_id.'/invoices', headers: $asPayer)->assertStatus(200)->assertJsonPath('items.0.id', $invoice->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $asPayer)->assertStatus(200)->assertJsonPath('balance.owed.amount', 1800);
    }

    public function test_an_admin_lists_invoices_by_payer_type_state_and_overdue(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $payer = $this->people->person();
        $open = $this->ledgerRows->invoice($payer, [500], dueInDays: -2);
        $paid = $this->ledgerRows->invoice($payer, [700]);
        $this->ledgerRows->pay($paid);
        $part = $this->ledgerRows->invoice($payer, [900], dueInDays: 5);
        $this->ledgerRows->pay($part, 100);
        $void = $this->ledgerRows->invoice($payer, [300]);
        $line = $this->app->make(LedgerReader::class)->linesOf($void)[0];
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($void, $line, LedgerAdjustmentType::Void, 300, 'Raised by mistake.', ActedBy::system()));
        $listed = fn (string $query): array => array_map(static fn (array $item): string => (string) $item['id'], (array) $this->callOperation('GET', '/api/v1/invoices?personId='.$payer->public_id.$query, headers: $as)->assertStatus(200)->json('items'));

        $this->assertSame([$void->public_id, $part->public_id, $paid->public_id, $open->public_id], $listed(''));
        $this->assertSame([$open->public_id], $listed('&state=open'));
        $this->assertSame([$part->public_id], $listed('&state=partPaid'));
        $this->assertSame([$paid->public_id], $listed('&state=paid'));
        $this->assertSame([$void->public_id], $listed('&state=void'));
        $this->assertSame([$open->public_id], $listed('&overdue=true'));
        $this->assertSame([$void->public_id, $part->public_id, $paid->public_id], $listed('&overdue=false'));
        $this->assertSame([], $listed('&type=renewal'));
        $this->assertSame([], array_map(static fn (array $item): string => (string) $item['id'], (array) $this->callOperation('GET', '/api/v1/invoices?personId='.$this->unknownId()->value, headers: $as)->json('items')));
        [, $member] = $this->signedIn();
        $this->callOperation('GET', '/api/v1/invoices', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_key_alone_waives_part_of_a_line_in_the_name_of_the_key(): void
    {
        $this->freezeTime();
        $invoice = $this->ledgerRows->invoice(amounts: [1000]);
        $line = $this->app->make(LedgerReader::class)->linesOf($invoice)[0];
        $made = KeysAlone::make($this->app, $this->people, [Permission::MoneyInvoiceAdjustmentCreate, Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MoneyAccountView]);

        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/adjustments', ['type' => 'waive', 'lineId' => $line->public_id, 'amount' => ['amount' => 250, 'currency' => self::CURRENCY], 'reason' => 'Goodwill.'], KeysAlone::headers($made))
            ->assertStatus(201)->assertJsonPath('invoiceId', $invoice->public_id)->assertJsonPath('lineId', $line->public_id)->assertJsonPath('amount.amount', 250);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, null, KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('owed.amount', 750);

        $adjustment = $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->sole();
        $this->assertSame([null, $made->key->id], [$adjustment->made_by_person_id, $adjustment->made_by_integration_key_id]);
    }

    public function test_an_admin_waives_part_of_a_line_and_no_more_than_is_owed(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MoneyInvoiceAdjustmentCreate, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $invoice = $this->ledgerRows->invoice(amounts: [1000]);
        $this->ledgerRows->pay($invoice, 400);
        $other = $this->ledgerRows->invoice(amounts: [1000]);
        $line = $this->app->make(LedgerReader::class)->linesOf($invoice)[0];
        $body = ['type' => 'waive', 'lineId' => $line->public_id, 'amount' => ['amount' => 250, 'currency' => self::CURRENCY], 'reason' => 'Goodwill.'];
        $headers = [...$as, 'Idempotency-Key' => 'adjust-'.$this->unknownId()->value];

        $made = $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/adjustments', $body, $headers)->assertStatus(201)
            ->assertJsonPath('type', 'waive')->assertJsonPath('amount.amount', 250)->assertJsonPath('reason', 'Goodwill.')->assertJsonPath('invoiceId', $invoice->public_id)->assertJsonPath('lineId', $line->public_id);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, null, $as)->assertStatus(200)
            ->assertJsonPath('owed.amount', 350)->assertJsonPath('lines.0.adjusted.amount', 250)->assertJsonPath('lines.0.adjustments.0.id', $made->json('id'));
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/adjustments', $body, $headers)->assertStatus(201)->assertJsonPath('id', $made->json('id'));
        $this->assertSame(1, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->count(), 'A repeat adjusts nothing twice.');
        $this->assertSame($admin->id, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->sole()->made_by_person_id);

        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/adjustments', [...$body, 'amount' => ['amount' => 351, 'currency' => self::CURRENCY]], $as)->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$other->public_id.'/adjustments', $body, $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/adjustments', [...$body, 'amount' => ['amount' => 10, 'currency' => 'EUR']], $as)->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused');
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/adjustments', [...$body, 'type' => 'erase'], $as)->assertStatus(400);
        $this->assertSame(1, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->count());
    }
}
