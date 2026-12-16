<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\Http\Controllers\Admin\Money\Billing\PayerBillingReader;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Admin\PersonSections;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\Admin\PersonPageAnswers;

/**
 * A person's balance and their credit paid out on the Billing tab of their page (docs/design.md ADM-2, PAY-5,
 * PAY-41, SEC-59), with the client faked: the Balance card with what is owed and in credit, as money, its two
 * acts, and the orders made; a payout in two
 * steps, the order spending nothing and the confirmation asking a reauthentication; each refusal in the
 * API's words; and the way from the person's page.
 */
final class CreditPayoutScreensTest extends AdminScreenTestCase
{
    /** Everything the treasurer does on a person's account. */
    private const array TREASURER = ['money.account.view', 'money.creditPayoutOrder.create', 'money.creditPayoutOrder.confirm', 'money.creditPayoutOrder.view', 'money.payment.releaseCredit', 'money.invoice.create', 'money.invoice.view', 'money.charge.view', 'money.payment.view', 'money.refundOrder.view'];

    public function test_the_billing_tab_leads_with_the_balance_with_pay_out_and_create_an_invoice_and_lists_the_credit_paid_out(): void
    {
        $this->signInHolding([...self::TREASURER, 'members.person.view']);
        $person = '/api/v1/people/'.A::id('payer');
        $page = '/admin/people/'.A::id('payer');
        $this->api->respond('GET', $person, 200, A::person('payer', 'Sample Payer'));
        $this->api->respond('GET', $person.'/account', 200, M::account(2000));
        $this->api->respond('GET', $person.'/creditPayoutOrders', 200, A::list([M::payoutOrder('order', ['state' => 'confirmed', 'confirmedAt' => A::MOMENT])], 'nextOrders'));
        $this->answerOtherSections(A::id('payer'));

        $html = (string) $this->get($page.'?'.PayerBillingReader::PAYOUTS_CURSOR.'=here')->assertOk()->getContent();
        $billing = PersonPageAnswers::section($html, PersonSections::BILLING);
        $acts = ' data-mh-modal data-mh-target="'.PayerBillingReader::ACTS.'"';

        $this->assertMatchesRegularExpression('#data-testid="balance".*data-testid="billedThings".*data-testid="payerPayments".*data-testid="recoveryCases".*data-testid="payoutOrders"#s', $billing, 'The Balance card leads the tab; Recovery cases and Credit paid out stand under the invoices and payments.');
        $this->assertStringContainsString('data-testid="owed">$15.00</dd>', $billing);
        $this->assertStringContainsString('data-testid="inCredit">$20.00</dd>', $billing);
        $this->assertStringContainsString('href="http://localhost'.$page.'/credit-payouts/new"'.$acts.' data-testid="payOut">Pay out credit</a>', $billing);
        $this->assertStringContainsString('href="http://localhost'.$page.'/invoices/new"'.$acts.' data-testid="raiseInvoice">Create an invoice</a>', $billing);
        $this->assertStringContainsString('href="'.url('/admin/credit-payouts/'.A::id('order')).'?'.ListUrl::FIELD.'='.rawurlencode($page.'?'.PayerBillingReader::PAYOUTS_CURSOR.'=here').'"', $billing, 'Each order carries the person\'s page as its list\'s address, its page of orders kept.');
        $this->assertMatchesRegularExpression('#Credit paid out.*\$20\.00.*Check.*Paid out#s', $billing);
        $this->assertStringContainsString(PayerBillingReader::PAYOUTS_CURSOR.'=nextOrders', $billing, 'The card pages.');
        $this->assertSame('here', $this->api->callsTo('GET', $person.'/creditPayoutOrders')[0]['query']['cursor']);
    }

    public function test_a_role_that_may_not_pay_out_or_list_the_orders_finds_pay_out_disabled_and_the_kits_sentence_in_their_card(): void
    {
        $person = '/api/v1/people/'.A::id('payer');
        $this->signInHolding(['members.person.view', 'money.account.view']);
        $this->api->respond('GET', $person, 200, A::person('payer', 'Sample Payer'));
        $this->api->respond('GET', $person.'/account', 200, M::account(2000));
        $this->answerOtherSections(A::id('payer'));

        $withheld = $this->get('/admin/people/'.A::id('payer'))->assertOk();

        self::assertControlDisabled($withheld, 'payOut');
        self::assertControlDisabled($withheld, 'raiseInvoice');
        $withheld->assertSeeInOrder(['data-testid="payoutsHidden"', NoPermission::WORDS], false);
        $this->assertSame([], $this->api->callsTo('GET', $person.'/creditPayoutOrders'));
    }

    public function test_pay_out_is_drawn_disabled_with_why_while_they_have_no_credit(): void
    {
        $person = '/api/v1/people/'.A::id('payer');
        $this->signInHolding(['members.person.view', 'money.account.view', 'money.creditPayoutOrder.create']);
        $this->api->respond('GET', $person, 200, A::person('payer', 'Sample Payer'));
        $this->api->respond('GET', $person.'/account', 200, M::account(0));
        $this->answerOtherSections(A::id('payer'));

        $this->get('/admin/people/'.A::id('payer'))->assertOk()->assertSee('disabled title="They have no credit to pay out." data-testid="payOut"', false);
    }

    public function test_ordering_a_payout_spends_nothing_and_goes_on_to_the_confirmation_naming_the_amount_and_the_person(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer').'/account', 200, M::account(2000));
        $form = $this->get('/admin/people/'.A::id('payer').'/credit-payouts/new');
        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Pay out credit to Sample Payer', 'They have $20.00 in credit.', 'Amount, in USD', 'Payment method', 'Cash', 'Check', 'Bank transfer', 'Note', 'Order the payout'])->assertSee('value="20.00"', false);

        $this->api->respond('POST', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders', 201, M::payoutOrder('order'));
        $this->post('/admin/people/'.A::id('payer').'/credit-payouts', ['amount' => '20', 'method' => 'check', 'note' => 'Mail it.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('a', 32)])
            ->assertRedirect('http://localhost/admin/credit-payouts/'.A::id('order').'?from='.urlencode('/admin/people/'.A::id('payer')));

        $sent = $this->api->callsTo('POST', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders')[0];
        $this->assertSame(['amount' => ['amount' => 2000, 'currency' => 'USD'], 'method' => 'check', 'note' => 'Mail it.'], $sent['body']);
        $this->assertSame(str_repeat('a', 32), $sent['headers']['Idempotency-Key']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm'), 'Ordering confirms nothing.');

        $this->api->respond('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order'));
        $page = $this->get('/admin/credit-payouts/'.A::id('order'));
        self::assertAdminPage($page);
        $page->assertSee('Payout of $20.00 to Sample Payer')->assertSee('Hand $20.00 to Sample Payer by check, then confirm it in More.');
        $page->assertSee('Pay $20.00 of credit out to Sample Payer?')->assertSee('Pay out $20.00</button>', false);
    }

    public function test_a_payout_with_no_method_is_marked_and_more_than_the_credit_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer').'/account', 200, M::account(2000));
        $form = '/admin/people/'.A::id('payer').'/credit-payouts/new';

        $this->assertBackWithRefusal($this->post('/admin/people/'.A::id('payer').'/credit-payouts', ['amount' => '20', 'currency' => 'USD']), $form, 'Nothing was sent. Correct the fields marked.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders'));

        $this->api->respond('POST', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders', 422, A::refusal('notEnoughCredit', 'They have less in credit than that.', ['amount' => 'At most what they have in credit.']));
        $this->assertBackWithRefusal($this->post('/admin/people/'.A::id('payer').'/credit-payouts', ['amount' => '99', 'method' => 'cash', 'currency' => 'USD']), $form, 'They have less in credit than that.', 'payout-amount');
    }

    public function test_a_payout_is_confirmed_only_once_the_reauthentication_is_given(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm';
        $from = '/admin/credit-payouts/'.A::id('order');

        $again = $this->sendThroughReauthentication('POST', $path, 201, M::payoutOrder('order', ['state' => 'confirmed', 'confirmedAt' => A::MOMENT]), $from, 'POST', $from.'/confirmation',
            ['idempotencyKey' => str_repeat('b', 32)], 'confirmCreditPayout', ['creditPayoutOrderId' => A::id('order')]);

        $again->assertRedirect('http://localhost'.$from);
        $this->assertSame('Payout confirmed', session('admin.done'));
    }

    public function test_a_lapsed_payout_offers_no_confirmation_and_one_refused_is_shown_beside_its_box(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order', ['state' => 'lapsed']));
        $this->api->respond('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order'));
        $this->get('/admin/credit-payouts/'.A::id('order'))->assertSee('This payout was never confirmed and is now too old to confirm. Nothing was spent.')->assertDontSee('data-testid="confirmPayout"', false);

        $this->api->respond('POST', '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm', 422, A::refusal('payoutOrderLapsed', 'This payout waited too long. Order it again.'));
        $this->from('/admin/credit-payouts/'.A::id('order'))->post('/admin/credit-payouts/'.A::id('order').'/confirmation', ['idempotencyKey' => str_repeat('c', 32)]);
        $this->get('/admin/credit-payouts/'.A::id('order'))->assertSee('This payout waited too long. Order it again.');
    }

    public function test_the_persons_page_holds_their_billing_for_a_role_that_may_see_it(): void
    {
        $this->signInHolding(['members.person.view', 'members.personPhoto.view', 'money.account.view']);
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer').'/privatePhoto', 404, A::refusal('notFound', 'There is no such photo.'));
        $this->answerOtherSections(A::id('payer'));

        $page = $this->get('/admin/people/'.A::id('payer'));

        $page->assertSee('<a href="#billing" id="billingTab" role="tab" aria-controls="billing" aria-selected="false" data-mh-record-link="billing">Billing<', false)->assertSee('data-testid="sectionBilling"', false)->assertDontSee('Their account');
    }
}
