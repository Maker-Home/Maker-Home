<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\Http\Controllers\Admin\Money\Billing\PayerBillingReader;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\InPlace;

/**
 * The forms of billing, the ledger, payments, payment reports, pricing and public checkout send back the
 * version tag of the record they were drawn from in If-Match (docs/design.md API-26,
 * App\Support\Admin\RecordTags): the membership's on a payer's billing page, as its read gave it; the
 * invoice's, the payment's and the refund's, each beside its idempotency key; the tax table's for a type
 * of line, and none for a class not yet made; how checkout stands for a pause. A save over a version
 * changed since is drawn in place in the server's words, with the form drawn from the record as it stands.
 */
final class MoneyRecordTagsTest extends AdminScreenTestCase
{
    /** Everything the treasurer does with money. */
    private const array TREASURER = ['money.billingRun.view', 'money.account.chargeDue', 'money.membershipRenewal.delete', 'money.membershipRenewal.edit', 'money.account.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.membership.view', 'members.freeMonthGrant.view',
        'money.invoice.view', 'money.invoice.pay', 'money.checkout.create', 'money.payment.view', 'money.charge.view', 'money.refundOrder.view', 'money.refundOrder.create', 'money.payment.edit', 'money.refund.create', 'money.refundOrder.confirm', 'money.refundOrder.settle', 'money.creditPayoutOrder.create', 'money.creditPayoutOrder.confirm', 'money.creditPayoutOrder.view', 'money.payment.releaseCredit', 'money.discountCode.view', 'money.discountCodeClaim.view', 'money.discountCode.create', 'money.discountCode.edit', 'money.discountCodeClaim.delete',
        'money.taxTable.view', 'money.taxClass.edit', 'system.checkoutAlert.view', 'system.checkoutState.pause', 'system.checkoutState.resume'];

    /** The page's own address, as the script reads it. */
    private const string HERE = 'http://localhost';

    /** The server's words for a save over a version changed since. */
    private const string CHANGED = 'Someone changed this since you opened it. Open it again and make your change there.';

    public function test_a_payers_billing_row_sends_the_tag_of_the_membership_as_its_read_gave_it(): void
    {
        $this->signInHolding(self::TREASURER);
        $tag = B::membership()['etag'];
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer').'/account', 200, ['etag' => '"rc797237c9e3bdc3c7ac6504d006e3be5"', ...M::account(), 'things' => [B::billedThing()]]);
        $this->api->fallback('GET', '/api/v1/memberships/'.A::id('membership'), 200, B::membership());
        foreach (B::payerLists() as $list) {
            $this->api->fallback('GET', $list, 200, A::list([]));
        }
        $this->api->answer('PUT', '/api/v1/memberships/'.A::id('membership').'/renewalByInvoice', 200, B::membership());
        $page = self::HERE.'/admin/people/'.A::id('payer');

        $billed = InPlace::part((string) $this->get($page)->assertOk()->getContent(), 'billedList');
        $this->call('POST', $page.'/billing/memberships/'.A::id('membership').'/byInvoice', ['etag' => $tag], [], [], InPlace::pressed(PayerBillingReader::BILLED, $page))->assertNoContent();

        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($tag).'">', $billed);
        $this->assertSame($tag, $this->api->callsTo('PUT', '/api/v1/memberships/'.A::id('membership').'/renewalByInvoice')[0]['headers']['If-Match'] ?? null);
    }

    public function test_charging_an_invoice_keeping_a_payments_credit_and_confirming_a_refund_send_each_records_tag_beside_its_key(): void
    {
        $this->signInHolding(self::TREASURER);
        $invoice = M::invoice('invoice', ['creditApplied' => M::money(0), 'amountDue' => M::money(1000)]);
        $payment = M::payment('payment', ['awaitingDecision' => true, 'leftAsCredit' => M::money(2000), 'paidLines' => []]);
        $order = M::refundOrder('order');
        $this->api->answer('GET', '/api/v1/invoices/'.A::id('invoice'), 200, $invoice);
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, $payment);
        $this->api->answer('GET', '/api/v1/refundOrders/'.A::id('order'), 200, $order);
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));
        $this->api->answer('POST', '/api/v1/invoices/'.A::id('invoice').'/pay', 202, ['charge' => M::charge('charge', ['state' => 'ordered', 'settledAt' => null, 'paymentId' => null]), 'creditApplied' => M::money(0)]);
        $this->api->answer('POST', '/api/v1/payments/'.A::id('payment').'/releaseCredit', 200, M::payment('payment'));
        $this->api->answer('POST', '/api/v1/refundOrders/'.A::id('order').'/confirm', 202, M::refundOrder('order', ['state' => 'ordered']));

        $pages = [
            (string) $this->get('/admin/invoices/'.A::id('invoice'))->assertOk()->getContent(),
            (string) $this->get('/admin/payments/'.A::id('payment'))->assertOk()->getContent(),
            (string) $this->get('/admin/refundOrders/'.A::id('order'))->assertOk()->getContent(),
        ];
        $this->post('/admin/invoices/'.A::id('invoice').'/charge', ['etag' => $invoice['etag'], 'idempotencyKey' => str_repeat('b', 32), 'shown' => '1800 USD']);
        $this->post('/admin/payments/'.A::id('payment').'/creditRelease', ['etag' => $payment['etag'], 'reason' => 'Kept for the next term.', 'idempotencyKey' => str_repeat('c', 32)]);
        $this->post('/admin/refundOrders/'.A::id('order').'/confirmation', ['etag' => $order['etag'], 'idempotencyKey' => str_repeat('d', 32)]);

        foreach ([[$pages[0], $invoice, '/api/v1/invoices/'.A::id('invoice').'/pay', 'b'], [$pages[1], $payment, '/api/v1/payments/'.A::id('payment').'/releaseCredit', 'c'], [$pages[2], $order, '/api/v1/refundOrders/'.A::id('order').'/confirm', 'd']] as [$page, $record, $path, $key]) {
            $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($record['etag']).'">', $page);
            $headers = $this->api->callsTo('POST', $path)[0]['headers'];
            $this->assertSame([$record['etag'], str_repeat($key, 32)], [$headers['If-Match'] ?? null, $headers['Idempotency-Key'] ?? null], 'The tag in If-Match, and the key in its own header.');
        }
    }

    public function test_a_discount_code_saved_over_a_newer_version_is_drawn_on_its_page_in_the_servers_words_with_what_was_typed(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/discountCodes/'.A::id('code');
        $code = ['etag' => '"r3a2adc459e2bc2c71ca610d9aaabfe55"', ...B::discountCode('code'), 'claims' => []];
        $this->api->answer('GET', $path, 200, $code);
        $this->api->answer('GET', $path, 200, $code);
        $this->api->answer('PATCH', $path, 412, A::refusal('changedSinceRead', self::CHANGED));
        $this->api->answer('GET', $path, 200, ['etag' => '"r6c67224aa28af7ef3f4d8b6ca96df3b9"', ...B::discountCode('code', ['words' => 'Renamed since']), 'claims' => []]);
        $this->api->fallback('GET', $path.'/claims', 200, A::list([]));
        $page = '/admin/discountCodes/'.A::id('code');

        $form = (string) $this->get($page)->assertOk()->getContent();
        $this->patch($page, ['etag' => $code['etag'], 'words' => 'My words', 'usesAllowed' => '10', 'usesPerPerson' => '1', 'startsOn' => '2000-01-01', 'endsOn' => ''])
            ->assertRedirect(self::HERE.$page);
        $again = (string) $this->get($page)->assertOk()->getContent();

        $hidden = '<input type="hidden" name="etag" value="'.e($code['etag']).'">';
        $this->assertStringContainsString($hidden, $form);
        $this->assertSame($code['etag'], $this->api->callsTo('PATCH', $path)[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED, $again);
        $this->assertStringContainsString($hidden, $again, 'The form keeps the tag it was sent with until the code is opened again.');
        $this->assertStringContainsString('value="My words"', $again, 'What was typed is put back.');
    }

    public function test_a_type_of_line_sends_the_tax_tables_tag_and_a_class_not_yet_made_sends_an_empty_one(): void
    {
        $this->signInHolding(self::TREASURER);
        $table = B::taxTable();
        $this->api->fallback('GET', '/api/v1/taxTable', 200, $table);
        $this->api->answer('PUT', '/api/v1/lineTypes/materialsFee/taxClass', 200, $table);
        $this->api->answer('PUT', '/api/v1/taxClasses/tools', 200, B::taxClass(['key' => 'tools', 'name' => 'Tools']));

        $lineType = (string) $this->get('/admin/taxes/lineTypes/materialsFee/edit')->assertOk()->getContent();
        $addClass = (string) $this->get('/admin/taxes/classes/new')->assertOk()->getContent();
        $this->post('/admin/taxes/lineTypes/materialsFee', ['etag' => $table['etag'], 'taxClassKey' => 'goods', 'advisedBy' => 'The accountant'])->assertRedirect(self::HERE.'/admin/taxes');
        $this->post('/admin/taxes/classes', ['etag' => '', 'name' => 'Tools'])->assertRedirect(self::HERE.'/admin/taxes');

        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($table['etag']).'">', $lineType);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="">', $addClass);
        $this->assertSame($table['etag'], $this->api->callsTo('PUT', '/api/v1/lineTypes/materialsFee/taxClass')[0]['headers']['If-Match'] ?? null);
        $this->assertSame('', $this->api->callsTo('PUT', '/api/v1/taxClasses/tools')[0]['headers']['If-Match'] ?? null);
    }

    public function test_the_pause_form_sends_the_tag_of_how_checkout_stands_as_it_was_read(): void
    {
        $this->signInHolding(self::TREASURER);
        $state = ['etag' => '"re187e936001be638fbb6ebaa51421617"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null];
        $this->api->answer('GET', '/api/v1/checkoutState', 200, $state);
        $this->api->answer('POST', '/api/v1/checkoutState/pause', 200, ['etag' => '"r1f4e528e57faa920dc7715d4ad23e9f5"', ...$state, 'state' => 'paused', 'pausedAt' => A::MOMENT, 'pauseCause' => 'byHand']);

        $form = (string) $this->get('/admin/limits/checkout/pause')->assertOk()->getContent();
        $this->put('/admin/limits/checkout/pause', ['etag' => $state['etag'], 'reason' => 'Declines from many addresses at once.'])->assertRedirect(self::HERE.'/admin/limits/checkout');

        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($state['etag']).'">', $form);
        $this->assertSame($state['etag'], $this->api->callsTo('POST', '/api/v1/checkoutState/pause')[0]['headers']['If-Match'] ?? null);
    }
}
