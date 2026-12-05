<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;

/**
 * A person's account and their credit paid out (docs/design.md PAY-5, PAY-41, SEC-59), with the client
 * faked: the account with what is owed and in credit, as money, and the orders made; a payout in two
 * steps, the order spending nothing and the confirmation asking a reauthentication; each refusal in the
 * API's words; and the way from the person's page.
 */
final class CreditPayoutScreensTest extends AdminScreenTestCase
{
    /** Everything the treasurer does on a person's account. */
    private const array TREASURER = ['money.account.view', 'money.creditPayoutOrder.create', 'money.creditPayoutOrder.confirm', 'money.creditPayoutOrder.view', 'money.payment.releaseCredit', 'money.invoice.create', 'money.invoice.view', 'money.charge.view', 'money.payment.view', 'money.refundOrder.view'];

    public function test_the_account_shows_what_is_owed_and_in_credit_as_money_with_the_orders_and_its_ways_on(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer').'/account', 200, M::account(2000));
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders', 200, A::list([M::payoutOrder('order', ['state' => 'confirmed', 'confirmedAt' => A::MOMENT])]));

        $page = $this->get('/admin/people/'.A::id('payer').'/account');

        self::assertAdminPage($page);
        $page->assertSee('Sample Payer&#039;s account', false);
        $page->assertSee('data-testid="owed">$15.00</dd>', false)->assertSee('data-testid="inCredit">$20.00</dd>', false);
        $page->assertSeeInOrder(['Credit paid out', '$20.00', 'Check', 'Paid out']);
        $page->assertSee('href="http://localhost/admin/invoices?personId='.A::id('payer').'"', false)->assertSee('href="http://localhost/admin/payments?personId='.A::id('payer').'"', false);
        $page->assertSee('data-testid="payOut"', false)->assertSee('data-testid="raiseInvoice"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/people/'.A::id('payer').'/account'));
    }

    public function test_an_account_with_no_credit_offers_no_payout_and_a_role_that_may_not_pay_out_is_not_shown_the_orders(): void
    {
        $this->signInHolding(['money.account.view']);
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer').'/account', 200, M::account(0));

        $page = $this->get('/admin/people/'.A::id('payer').'/account');

        $page->assertOk()->assertDontSee('data-testid="payOut"', false)->assertDontSee('data-testid="payoutOrders"', false);
        self::assertControlDisabled($page, 'raiseInvoice');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders'));
    }

    public function test_the_account_and_a_waiting_payout_draw_what_the_person_may_not_do_disabled(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/people/'.A::id('payer').'/account', [PermissionKey::MoneyAccountView], function (): void {
            $this->api->answer('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
            $this->api->answer('GET', '/api/v1/people/'.A::id('payer').'/account', 200, M::account(2000));
            $this->api->answer('GET', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders', 200, A::list([]));
            $this->api->answer('GET', '/api/v1/people/'.A::id('payer').'/recoveryCases', 200, A::list([]));
        });

        $this->signInHolding(['money.account.view']);
        $this->api->answer('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order'));
        $order = $this->get('/admin/creditPayouts/'.A::id('order'))->assertSee('Nothing has been spent yet')
            ->assertDontSee('action="http://localhost/admin/creditPayouts/'.A::id('order').'/confirmation"', false);
        self::assertControlDisabled($order, 'confirmPayout');
    }

    public function test_ordering_a_payout_spends_nothing_and_goes_on_to_the_confirmation_naming_the_amount_and_the_person(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer').'/account', 200, M::account(2000));
        $form = $this->get('/admin/people/'.A::id('payer').'/creditPayouts/new');
        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Pay out credit to Sample Payer', 'They have $20.00 in credit.', 'Amount, in USD', 'Payment method', 'Cash', 'Check', 'Bank transfer', 'Note', 'Order the payout'])->assertSee('value="20.00"', false);

        $this->api->answer('POST', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders', 201, M::payoutOrder('order'));
        $this->post('/admin/people/'.A::id('payer').'/creditPayouts', ['amount' => '20', 'method' => 'check', 'note' => 'Mail it.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('a', 32)])
            ->assertRedirect('http://localhost/admin/creditPayouts/'.A::id('order').'?from='.urlencode('/admin/people/'.A::id('payer').'/account'));

        $sent = $this->api->callsTo('POST', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders')[0];
        $this->assertSame(['amount' => ['amount' => 2000, 'currency' => 'USD'], 'method' => 'check', 'note' => 'Mail it.'], $sent['body']);
        $this->assertSame(str_repeat('a', 32), $sent['headers']['Idempotency-Key']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm'), 'Ordering confirms nothing.');

        $this->api->answer('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order'));
        $page = $this->get('/admin/creditPayouts/'.A::id('order'));
        self::assertAdminPage($page);
        $page->assertSee('Payout of $20.00 to Sample Payer')->assertSee('Hand $20.00 to Sample Payer by check, then confirm it in More.');
        $page->assertSee('Pay $20.00 of credit out to Sample Payer?')->assertSee('Pay out $20.00</button>', false);
    }

    public function test_a_payout_with_no_method_is_marked_and_more_than_the_credit_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer').'/account', 200, M::account(2000));
        $form = '/admin/people/'.A::id('payer').'/creditPayouts/new';

        $this->assertBackWithRefusal($this->post('/admin/people/'.A::id('payer').'/creditPayouts', ['amount' => '20', 'currency' => 'USD']), $form, 'Nothing was sent. Correct the fields marked.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders'));

        $this->api->answer('POST', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders', 422, A::refusal('notEnoughCredit', 'They have less in credit than that.', ['amount' => 'At most what they have in credit.']));
        $this->assertBackWithRefusal($this->post('/admin/people/'.A::id('payer').'/creditPayouts', ['amount' => '99', 'method' => 'cash', 'currency' => 'USD']), $form, 'They have less in credit than that.', 'payout-amount');
    }

    public function test_a_payout_is_confirmed_only_once_the_reauthentication_is_given(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm';
        $from = '/admin/creditPayouts/'.A::id('order');

        $again = $this->sendThroughReauthentication('POST', $path, 201, M::payoutOrder('order', ['state' => 'confirmed', 'confirmedAt' => A::MOMENT]), $from, 'POST', $from.'/confirmation',
            ['idempotencyKey' => str_repeat('b', 32)], 'confirmCreditPayout', ['creditPayoutOrderId' => A::id('order')]);

        $again->assertRedirect('http://localhost'.$from);
        $this->assertSame('The payout is confirmed, and Sample Payer\'s credit is spent by $20.00.', session('admin.done'));
    }

    public function test_a_lapsed_payout_offers_no_confirmation_and_one_refused_is_shown_beside_its_box(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order', ['state' => 'lapsed']));
        $this->api->answer('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order'));
        $this->get('/admin/creditPayouts/'.A::id('order'))->assertSee('This payout was never confirmed and is now too old to confirm. Nothing was spent.')->assertDontSee('data-testid="confirmPayout"', false);

        $this->api->answer('POST', '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm', 422, A::refusal('payoutOrderLapsed', 'This payout waited too long. Order it again.'));
        $this->from('/admin/creditPayouts/'.A::id('order'))->post('/admin/creditPayouts/'.A::id('order').'/confirmation', ['idempotencyKey' => str_repeat('c', 32)]);
        $this->get('/admin/creditPayouts/'.A::id('order'))->assertSee('This payout waited too long. Order it again.');
    }

    public function test_the_persons_page_holds_their_billing_for_a_role_that_may_see_it(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'money.account.view']);
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer').'/privatePhoto', 404, A::refusal('notFound', 'There is no such photo.'));
        $this->answerOtherSections(A::id('payer'));

        $page = $this->get('/admin/people/'.A::id('payer'));

        $page->assertSee('<a href="#billing" id="billingTab" role="tab" aria-controls="billing" aria-selected="false" data-mh-record-link="billing">Billing<', false)->assertSee('data-testid="sectionBilling"', false)->assertDontSee('Their account');
    }
}
