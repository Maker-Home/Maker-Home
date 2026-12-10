<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The treasurer's page Reimbursements (docs/design.md PAY-75 to PAY-78), with the client faked: Waiting lists each
 * request that waits, of a class or none, with its way and receipt, and its Approve and Decline open their forms;
 * Approve sends the way where the treasurer changes it and comes back to Waiting; To pay draws a card of each
 * person's reimbursement lines alone, whose Record payment opens instructor pay's payment marked as opened from
 * here and comes back here; All lists every request with Void where the server says it may be voided, whose form
 * says what a void of credit does and comes back to All; and the answers are drawn disabled without the
 * permission.
 */
final class ReimbursementsPageTest extends AdminScreenTestCase
{
    /** The treasurer's permissions for reimbursements and the payment that pays them. */
    private const array TREASURER = ['money.reimbursementRequest.view', 'money.reimbursementRequest.approve', 'money.instructorEarning.view', 'money.instructorPayment.view', 'money.instructorPayment.create', 'members.person.view'];

    /** The requests' path on the API. */
    private const string REQUESTS = '/api/v1/reimbursementRequests';

    /** The version tag of a request as its read answers it. */
    private const string TAG = '"r7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e"';

    /**
     * A request as the API answers it, waiting, paid out, naming no class, with one picture of its receipt.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields that differ.
     * @return array<string, mixed>
     */
    private static function request(string $word, array $fields = []): array
    {
        return [
            'id' => A::id($word), 'etag' => self::TAG,
            'person' => ['id' => A::id('member'), 'etag' => '"ra77ab3bfea17814815f195d91e9af8d8"', 'name' => 'Sample Member'],
            'event' => null,
            'amount' => ['amount' => 2899, 'currency' => 'USD'], 'description' => 'Filament for the printers', 'method' => 'paidOut',
            'receipts' => [['id' => A::id('receipt'), 'etag' => '"r9decc5e5bf3883cf5259f7c30ba2b843"', 'url' => 'https://server.example.org/api/v1/reimbursementRequests/'.A::id($word).'/receipts/'.A::id('receipt'), 'width' => 600, 'height' => 800]],
            'state' => 'waiting', 'createdAt' => A::MOMENT, 'endedAt' => null, 'reason' => null, 'approvedAmount' => null, 'earning' => null, 'credit' => null, 'paid' => false, 'voidable' => false, 'endedByIntegrationKey' => null, 'instructorPayment' => null,
            ...$fields,
        ];
    }

    /**
     * A line owed to a person as the API answers it: a reimbursement naming no class, or pay on a class.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields that differ from an approved reimbursement naming no class.
     * @return array<string, mixed>
     */
    private static function line(string $word, array $fields = []): array
    {
        return [
            'id' => A::id($word), 'etag' => '"r8ff7bc754e05eb9d931f014b2c096561"',
            'instructor' => ['id' => A::id('member'), 'etag' => '"r629a19f285e160960c2251905c46908e"', 'name' => 'Sample Member'],
            'event' => null,
            'reimbursementRequest' => ['id' => A::id('asked'), 'etag' => self::TAG, 'name' => 'Filament for the printers'],
            'type' => 'reimbursement', 'amount' => ['amount' => 2899, 'currency' => 'USD'], 'corrects' => null, 'reason' => null, 'madeByIntegrationKey' => null, 'facts' => null,
            'status' => 'approved', 'approvedByIntegrationKey' => null, 'payment' => null,
            ...$fields,
        ];
    }

    public function test_waiting_lists_each_request_with_its_way_and_receipt_and_opens_approve_and_decline(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', self::REQUESTS, 200, A::list([self::request('asked')]));

        $page = $this->get('/admin/reimbursements');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['>Waiting<', '>To pay<', '>All<'], false);
        $page->assertSeeInOrder(['Person', 'Class', 'Amount', 'What for', 'Way', 'Receipt', 'Asked', 'Sample Member', '—', '$28.99', 'Filament for the printers', 'Paid out']);
        $page->assertSee('id="reimbursementRequest-'.A::id('asked').'"', false);
        $page->assertSee('href="/photos/reimbursementRequests/'.A::id('asked').'/receipts/'.A::id('receipt').'" target="_blank"', false);
        $page->assertSee('href="http://localhost/admin/reimbursements/'.A::id('asked').'/approve" data-mh-modal="" data-mh-target="reimbursementsWaiting"', false);
        $page->assertSee('href="http://localhost/admin/reimbursements/'.A::id('asked').'/decline" data-mh-modal="" data-mh-target="reimbursementsWaiting"', false);
        $asked = $this->api->callsTo('GET', self::REQUESTS)[0]['query'];
        $this->assertSame('waiting', $asked['state'] ?? null);
        $this->assertArrayNotHasKey('onClass', $asked, 'Waiting holds every request, of a class or none.');
    }

    public function test_approve_prefills_the_persons_way_and_sends_the_way_only_where_it_is_changed(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', self::REQUESTS.'/'.A::id('asked'), 200, self::request('asked'));
        $form = $this->get('/admin/reimbursements/'.A::id('asked').'/approve')->assertOk();
        $form->assertSeeInOrder(['Approve the reimbursement for Sample Member', '$28.99', 'Filament for the printers', 'Way', 'Paid out', 'Amount', 'Way', 'Paid out', 'Credit', 'Reason', 'Approve']);
        $form->assertSee('name="method" value="paidOut" required checked', false)->assertDontSee('name="from"', false);
        $path = self::REQUESTS.'/'.A::id('asked').'/approve';
        $this->api->answer('POST', $path, 200, self::request('asked', ['state' => 'approved', 'approvedAmount' => ['amount' => 2899, 'currency' => 'USD']]));
        $this->api->answer('POST', $path, 200, self::request('asked', ['state' => 'approved', 'method' => 'credit', 'approvedAmount' => ['amount' => 2899, 'currency' => 'USD']]));
        $fields = ['etag' => self::TAG, 'currency' => 'USD', 'asked' => '2899', 'askedMethod' => 'paidOut', 'amount' => '28.99', 'reason' => ''];

        $this->post('/admin/reimbursements/'.A::id('asked').'/approve', [...$fields, 'method' => 'paidOut'])->assertRedirect('/admin/reimbursements');
        $this->post('/admin/reimbursements/'.A::id('asked').'/approve', [...$fields, 'method' => 'credit'])->assertRedirect('/admin/reimbursements');

        $sent = $this->api->callsTo('POST', $path);
        $this->assertSame([], $sent[0]['body'] ?? [], 'The person\'s own way is not sent again.');
        $this->assertStringNotContainsString('Expense account', (string) $form->getContent(), 'No picker where the person may not list the plugins.');
        $this->assertSame(['method' => 'credit'], $sent[1]['body']);
    }

    public function test_approve_picks_the_receipts_expense_account_from_the_accounting_plugins_list_where_one_is_on(): void
    {
        $this->signInHolding([...self::TREASURER, 'system.plugin.view', 'system.pluginSetting.view']);
        $this->api->answer('GET', '/api/v1/plugins', 200, A::list([['id' => A::id('books'), 'etag' => '"r2"', 'name' => 'QuickBooks', 'capability' => 'accountingExporterInterface', 'sections' => [], 'filesMissing' => false]]));
        $this->api->answer('GET', self::REQUESTS.'/'.A::id('asked'), 200, self::request('asked'));
        $form = (string) $this->get('/admin/reimbursements/'.A::id('asked').'/approve')->assertOk()->getContent();
        $path = self::REQUESTS.'/'.A::id('asked').'/approve';
        $this->api->answer('POST', $path, 200, self::request('asked', ['state' => 'approved', 'approvedAmount' => ['amount' => 2899, 'currency' => 'USD']]));

        $this->post('/admin/reimbursements/'.A::id('asked').'/approve', ['etag' => self::TAG, 'currency' => 'USD', 'asked' => '2899', 'askedMethod' => 'paidOut', 'amount' => '28.99', 'reason' => '', 'method' => 'paidOut', 'expenseAccount' => '81', 'expenseAccountName' => 'Supplies'])->assertRedirect('/admin/reimbursements');

        $this->assertStringContainsString('data-mh-combobox-source="'.e(url('/admin/plugins/'.A::id('books').'/choices').'?list=expenseAccounts').'"', $form);
        $this->assertStringContainsString('Expense account', $form);
        $this->assertSame(['expenseAccount' => ['id' => '81', 'name' => 'Supplies']], $this->api->callsTo('POST', $path)[0]['body']);
    }

    public function test_to_pay_draws_each_persons_reimbursement_lines_alone_and_record_payment_comes_back_here(): void
    {
        $this->signInHolding(self::TREASURER);
        $pay = self::line('pay', ['type' => 'pay', 'reimbursementRequest' => null, 'event' => ['id' => A::id('laser'), 'etag' => '"re50bb2fb35a2339fec3b1facc308632c"', 'name' => 'Laser engraver basics'], 'amount' => ['amount' => 5000, 'currency' => 'USD']]);
        $this->api->answer('GET', '/api/v1/instructorPaymentsDue', 200, ['items' => [
            ['etag' => '"rb5b43a9a307499f19bb871f46b5e99dd"', 'instructor' => ['id' => A::id('member'), 'etag' => '"r8ff7bc754e05eb9d931f014b2c096561"', 'name' => 'Sample Member'], 'amount' => ['amount' => 7899, 'currency' => 'USD'], 'payable' => true, 'earnings' => [$pay, self::line('back')]],
            ['etag' => '"rb5b43a9a307499f19bb871f46b5e99dd"', 'instructor' => ['id' => A::id('teacher'), 'etag' => '"r8ff7bc754e05eb9d931f014b2c096561"', 'name' => 'Sample Teacher'], 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'payable' => true, 'earnings' => [$pay]],
        ]]);

        $page = $this->get('/admin/reimbursements/toPay');

        self::assertAdminPage($page);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="toPayCard"'), 'A person owed pay alone has no card here.');
        $page->assertSeeInOrder(['Sample Member', 'Filament for the printers', '$28.99', 'The payment is the total of the lines ticked.', 'They are also owed pay', 'Record payment']);
        $page->assertDontSee('Laser engraver basics');
        $page->assertSee('name="earnings[]" value="'.A::id('back').'" checked', false)->assertDontSee('value="'.A::id('pay').'"', false);
        $page->assertSee('<input type="hidden" name="from" value="reimbursements">', false);
        $this->api->answer('POST', '/api/v1/instructorPayments', 201, [
            'id' => A::id('payment'), 'etag' => '"rd07ba7c9506c4da64e19a6e73c3bd158"',
            'instructor' => ['id' => A::id('member'), 'etag' => '"r629a19f285e160960c2251905c46908e"', 'name' => 'Sample Member'],
            'method' => 'check', 'reference' => null, 'paidOn' => '2030-01-15', 'note' => null, 'amount' => ['amount' => 2899, 'currency' => 'USD'],
            'earnings' => [self::line('back', ['status' => 'paid', 'payment' => ['id' => A::id('payment'), 'etag' => '"rd07ba7c9506c4da64e19a6e73c3bd158"', 'paidOn' => '2030-01-15']])],
            'recordedAt' => A::MOMENT, 'recordedBy' => A::personSummary('treasurer', 'Sample Treasurer'), 'recordedByIntegrationKey' => null, 'void' => null,
        ]);

        $this->post('/admin/instructorPay/instructors/'.A::id('member').'/payments', ['earningIds' => [A::id('back')], 'method' => 'check', 'paidOn' => '2030-01-15', 'from' => 'reimbursements', 'idempotencyKey' => str_repeat('p', 32)])
            ->assertRedirect('/admin/reimbursements/toPay');

        $this->assertSame([A::id('back')], $this->api->callsTo('POST', '/api/v1/instructorPayments')[0]['body']['earningIds'] ?? null);
    }

    public function test_all_offers_void_where_the_server_says_and_the_form_of_a_credit_says_it_is_taken_back(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', self::REQUESTS, 200, A::list([
            self::request('credited', ['state' => 'approved', 'method' => 'credit', 'approvedAmount' => ['amount' => 2899, 'currency' => 'USD'], 'credit' => A::id('credit'), 'voidable' => true]),
            self::request('paid', ['state' => 'approved', 'approvedAmount' => ['amount' => 2899, 'currency' => 'USD'], 'earning' => A::id('back'), 'paid' => true]),
        ]));

        $page = $this->get('/admin/reimbursements/all');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Person', 'Class', 'Amount', 'What for', 'Way', 'Stands', 'Asked', 'Credit', 'Approved', 'Void', 'Paid out', 'Approved', 'Paid']);
        $html = (string) $page->getContent();
        $this->assertSame(1, substr_count($html, 'data-testid="voidReimbursement"'), 'Void is offered on the request the server says may be voided alone.');
        $page->assertSee('href="http://localhost/admin/reimbursements/'.A::id('credited').'/void" data-mh-modal="" data-mh-target="reimbursementsAll"', false);
        $this->api->answer('GET', self::REQUESTS.'/'.A::id('credited'), 200, self::request('credited', ['state' => 'approved', 'method' => 'credit', 'approvedAmount' => ['amount' => 2899, 'currency' => 'USD'], 'credit' => A::id('credit'), 'voidable' => true]));
        $this->get('/admin/reimbursements/'.A::id('credited').'/void')->assertOk()->assertSeeText('The credit is taken back whole');
        $path = self::REQUESTS.'/'.A::id('credited').'/void';
        $this->api->answer('POST', $path, 200, self::request('credited', ['state' => 'voided', 'method' => 'credit', 'reason' => 'Asked twice.']));

        $this->post('/admin/reimbursements/'.A::id('credited').'/void', ['etag' => self::TAG, 'reason' => 'Asked twice.', 'idempotencyKey' => str_repeat('v', 32)])->assertRedirect('/admin/reimbursements/all');

        $this->assertSame(['reason' => 'Asked twice.'], $this->api->callsTo('POST', $path)[0]['body']);
    }

    public function test_all_says_where_a_credited_or_paid_requests_posting_stands_in_a_column_books(): void
    {
        $this->signInHolding([...self::TREASURER, 'money.accountingPosting.view']);
        $this->api->answer('GET', self::REQUESTS, 200, A::list([
            self::request('credited', ['state' => 'approved', 'method' => 'credit', 'approvedAmount' => ['amount' => 2899, 'currency' => 'USD'], 'credit' => A::id('credit'), 'voidable' => true]),
            self::request('paid', ['state' => 'approved', 'approvedAmount' => ['amount' => 2899, 'currency' => 'USD'], 'earning' => A::id('back'), 'paid' => true, 'instructorPayment' => A::id('payment')]),
            self::request('owed', ['state' => 'approved', 'approvedAmount' => ['amount' => 2899, 'currency' => 'USD'], 'earning' => A::id('owed')]),
        ]));
        $this->api->answer('GET', '/api/v1/accountingPostings', 200, A::list([AccountingPostingsTest::posting('posting', 'reimbursementCredit', 'failed', ['recordId' => A::id('credit')])]));
        $this->api->answer('GET', '/api/v1/accountingPostings', 200, A::list([AccountingPostingsTest::posting('paidPosting', 'instructorPayment', 'posted', ['recordId' => A::id('payment')])]));

        $page = $this->get('/admin/reimbursements/all')->assertOk();

        $page->assertSeeInOrder(['Asked', 'Books', 'Actions', 'Filament for the printers', 'Failed', 'Posted']);
        $this->assertSame([
            ['recordType' => 'reimbursementCredit', 'recordId' => A::id('credit')],
            ['recordType' => 'instructorPayment', 'recordId' => A::id('payment')],
        ], array_column($this->api->callsTo('GET', '/api/v1/accountingPostings'), 'query'), 'A credited request is read by its credit, a paid-out one by its instructor payment, and one still owed not at all.');
        $this->assertSame(3, substr_count((string) $page->getContent(), 'data-testid="reimbursementBooks"'));
    }

    public function test_the_answers_are_drawn_disabled_with_their_words_without_the_permission(): void
    {
        $this->signInHolding(['money.reimbursementRequest.view', 'members.person.view']);
        $this->api->answer('GET', self::REQUESTS, 200, A::list([self::request('asked')]));

        $page = (string) $this->get('/admin/reimbursements')->assertOk()->getContent();

        foreach (['approveReimbursement', 'declineReimbursement'] as $testid) {
            $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-outline-secondary btn-sm" disabled(="")? title="'.preg_quote(NoPermission::WORDS, '#').'" data-testid="'.$testid.'">#', $page);
        }
        $this->assertStringNotContainsString('/reimbursements/'.A::id('asked').'/approve"', $page);
    }
}
