<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\Http\Controllers\Admin\Accounting\ListAccountingPostings;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\InPlace;

/**
 * The page Accounting postings (docs/design.md PAY-15, QBO-3, QBO-4, QBO-6, W-150), with the client faked: the
 * list under its bar, each posting with the books' words and the customer or vendor it posts to, Open in the
 * books named by the plugin, Retry and Post again in place and disabled without the permission, Set vendor on
 * a posting that waits for a person with none, whose form saves back to the list, and the clearing balances
 * under it. The admin menu does not
 * offer it: a task of the list Accounting postings leads to it, as the accounting plugin's page does.
 */
final class AccountingPostingsTest extends AdminScreenTestCase
{
    /** The treasurer's permissions of the books. */
    private const array TREASURER = ['money.accountingPosting.view', 'money.accountingPosting.retry', 'system.plugin.view', 'system.pluginSetting.view', 'money.payment.view'];

    public function test_the_list_shows_each_posting_with_its_state_words_and_acts_and_the_balances(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPage();

        $page = $this->get('/admin/accounting-postings?state=failed');

        self::assertAdminPage($page);
        $page->assertDontSee('<span class="nav-link-title">Accounting postings</span>', false);
        $this->assertSame(['state' => 'failed', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/accountingPostings')[0]['query']);
        $page->assertSeeInOrder(['Payment', 'QB-1001', 'Open in QuickBooks', '$50.00', 'Posted']);
        $page->assertSeeInOrder(['Person payment', 'Waits for a person', 'Pick the vendor for Sample Teacher.', 'Retry']);
        $page->assertSeeInOrder(['Refund', 'Deleted in the books', 'Post again']);
        $page->assertSee('href="http://localhost/admin/payments/'.A::id('payment').'"', false);
        $page->assertSeeInOrder(['Clearing balances', 'Square', '$120.00', 'Not read']);
        $page->assertSeeInOrder(['Payout', 'Held: switch off']);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="posting-retry"'), 'A posting held by its switch offers no Retry.');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="posting-repost"'));
        $page->assertSee('value="switchOff"', false);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/admin/accounting-postings/'.A::id('posting2').'/retry" data-mh-target="'.ListAccountingPostings::LIST.'"#', $html, 'Retry acts in place on the list.');
        $this->assertMatchesRegularExpression('#action="http://localhost/admin/accounting-postings/'.A::id('posting3').'/repost"#', $html);
    }

    public function test_retry_goes_back_to_the_page_it_was_pressed_on_and_a_refusal_stands_beside_it(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('POST', '/api/v1/accountingPostings/'.A::id('posting2').'/retry', 200, self::posting('posting2', 'personPayment', 'posted'));
        $this->api->respond('POST', '/api/v1/accountingPostings/'.A::id('posting3').'/repost', 409, A::refusal('alreadyExists', 'It is still in the books. Delete it there first.'));
        $from = 'http://localhost/admin/accounting-postings?state=failed';

        $this->from($from)->post('/admin/accounting-postings/'.A::id('posting2').'/retry')->assertRedirect($from);
        $this->from($from)->post('/admin/accounting-postings/'.A::id('posting3').'/repost')->assertRedirect($from);
        $this->scriptPage();
        $redrawn = (string) $this->get('/admin/accounting-postings?state=failed', InPlace::read(ListAccountingPostings::LIST))->getContent();

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/accountingPostings/'.A::id('posting2').'/retry'));
        $this->assertStringContainsString('It is still in the books. Delete it there first.', InPlace::part($redrawn, ListAccountingPostings::LIST));
    }

    public function test_without_the_permission_to_retry_the_acts_are_drawn_disabled(): void
    {
        $this->signInHolding(['money.accountingPosting.view']);
        $this->scriptPage(false);

        $html = (string) $this->get('/admin/accounting-postings')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#disabled(="")? title="'.preg_quote(NoPermission::WORDS, '#').'" data-testid="posting-retry"#', $html);
        $this->assertStringContainsString('Open in the books', $html, 'A person who may not list plugins reads "the books".');
    }

    public function test_a_row_says_the_customer_or_vendor_it_posts_to(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPage();

        $html = (string) $this->get('/admin/accounting-postings')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-testid="postingPayee"'), 'Only a posting whose person has one in the books says it.');
        $this->assertStringContainsString('data-testid="postingPayee">QuickBooks customer 58</div>', $html);
    }

    public function test_set_vendor_stands_only_on_a_waiting_posting_with_none(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPage();
        $html = (string) $this->get('/admin/accounting-postings?state=needsPerson')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-testid="setPayee"'), 'Neither a posted posting nor one deleted in the books offers it.');
        $from = rawurlencode('/admin/accounting-postings?state=needsPerson');
        $this->assertMatchesRegularExpression('#href="'.preg_quote(e('http://localhost/admin/people/'.A::id('teacher').'/accounting-payees/new?type=vendor&from='.$from), '#').'"[^>]*data-mh-target="'.ListAccountingPostings::LIST.'"#', $html, 'It opens the pick in a modal with the list\'s address, and the save redraws the list.');
        $this->assertStringContainsString('Set QuickBooks vendor', $html);
    }

    public function test_without_the_permission_to_set_it_set_vendor_is_drawn_disabled(): void
    {
        $this->signInHolding(['money.accountingPosting.view', 'system.plugin.view']);
        $this->scriptPage();

        $html = (string) $this->get('/admin/accounting-postings')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#disabled(="")? title="'.preg_quote(NoPermission::WORDS, '#').'"[^>]*data-testid="setPayee"#', $html);
    }

    public function test_set_vendor_picks_from_the_plugins_vendors_and_its_save_goes_back_to_the_list(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPlugin();
        $this->api->respond('GET', '/api/v1/people/'.A::id('teacher'), 200, A::person('teacher', 'Sample Teacher'));
        $this->api->respond('POST', '/api/v1/people/'.A::id('teacher').'/accountingPayees', 201, ['etag' => '"r5"', 'plugin' => 'QuickBooks', 'type' => 'vendor', 'reference' => '77', 'name' => 'Sample Teacher']);
        $list = '/admin/accounting-postings?state=needsPerson';
        $from = '?from='.rawurlencode($list);

        $form = (string) $this->get('/admin/people/'.A::id('teacher').'/accounting-payees/new?type=vendor&from='.rawurlencode($list))->assertOk()->getContent();
        $this->post('/admin/people/'.A::id('teacher').'/accounting-payees'.$from, ['idempotencyKey' => 'formKey', 'type' => 'vendor', 'reference' => '77', 'name' => 'Sample Teacher'])->assertRedirect($list);

        $this->assertStringContainsString('data-mh-combobox-source="'.e(url('/admin/plugins/'.A::id('plugin').'/choices').'?list=vendors').'"', $form);
        $this->assertStringContainsString('Set the QuickBooks vendor of Sample Teacher', $form);
        $this->assertStringContainsString('action="'.e(url('/admin/people/'.A::id('teacher').'/accounting-payees').$from).'"', $form, 'The form keeps the list\'s address.');
        $this->assertStringContainsString('href="'.e($list).'"', $form, 'Cancel goes back to the list.');
        $sent = $this->api->callsTo('POST', '/api/v1/people/'.A::id('teacher').'/accountingPayees');
        $this->assertCount(1, $sent);
        $this->assertSame(['type' => 'vendor', 'reference' => '77', 'name' => 'Sample Teacher'], $sent[0]['body']);
        $this->assertSame('formKey', $sent[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_vendor_taken_by_another_person_is_refused_in_the_form_and_the_picker_is_disabled_without_the_permission(): void
    {
        $this->signInHolding(['money.accountingPosting.view', 'money.accountingPosting.retry', 'system.plugin.view', 'people.person.view']);
        $this->scriptPlugin();
        $this->api->respond('GET', '/api/v1/people/'.A::id('teacher'), 200, A::person('teacher', 'Sample Teacher'));
        $this->api->respond('POST', '/api/v1/people/'.A::id('teacher').'/accountingPayees', 409, A::refusal('takenByAnother', 'That vendor is already another person\'s.'));
        $backTo = 'http://localhost/admin/people/'.A::id('teacher').'/accounting-payees/new?type=vendor';

        $this->from($backTo)->post('/admin/people/'.A::id('teacher').'/accounting-payees', ['idempotencyKey' => 'formKey', 'type' => 'vendor', 'reference' => '77', 'name' => 'Sample Teacher'])->assertRedirect($backTo);
        $form = (string) $this->get('/admin/people/'.A::id('teacher').'/accounting-payees/new?type=vendor')->assertOk()->getContent();

        $this->assertStringContainsString('That vendor is already another person&#039;s.', $form);
        $this->assertMatchesRegularExpression('#id="setAccountingPayeePick-field"[^>]*disabled#', $form, 'Without the permission to read the plugin\'s lists the picker is drawn disabled.');
    }

    public function test_a_payments_page_says_where_its_posting_stands_and_offers_retry_in_place(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));
        $this->api->respond('GET', '/api/v1/accountingPostings', 200, A::list([self::posting('posting4', 'payment', 'failed', ['lastFaultWords' => 'The account Undeposited Funds is not in QuickBooks.'])]));
        $this->api->respond('GET', '/api/v1/plugins', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));
        $this->api->respond('GET', '/api/v1/accountingPostings', 200, A::list([]));

        $page = (string) $this->get('/admin/payments/'.A::id('payment'))->assertOk()->getContent();
        $none = (string) $this->get('/admin/payments/'.A::id('payment'))->assertOk()->getContent();

        $this->assertSame(['recordType' => 'payment', 'recordId' => A::id('payment')], $this->api->callsTo('GET', '/api/v1/accountingPostings')[0]['query']);
        $line = InPlace::part($page, 'paymentPosting');
        $this->assertStringContainsString('Books:', $line);
        $this->assertStringContainsString('Failed', $line);
        $this->assertStringContainsString('The account Undeposited Funds is not in QuickBooks.', $line);
        $this->assertStringContainsString('data-mh-target="paymentPosting"', $line, 'Retry redraws the line in place.');
        $this->assertStringNotContainsString('Books:', InPlace::part($none, 'paymentPosting'), 'No posting, no line.');
    }

    public function test_a_person_who_may_not_read_the_postings_is_drawn_no_line_and_nothing_is_asked(): void
    {
        $this->signInHolding(['money.payment.view']);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));

        $page = (string) $this->get('/admin/payments/'.A::id('payment'))->assertOk()->getContent();

        $this->assertStringNotContainsString('Books:', $page);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/accountingPostings'));
    }

    public function test_a_task_of_the_list_postings_leads_to_the_posting_log_on_its_record(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/taskLists/accountingPostings/tasks', 200, A::list([[
            'id' => A::id('item'),
            'etag' => '"r00000000000000000000000000000000"', 'taskListKey' => 'accountingPostings', 'record' => ['type' => 'accountingPosting', 'id' => A::id('posting2'), 'etag' => '"r00000000000000000000000000000000"'],
            'person' => A::personSummary('payer', 'Sample Payer'), 'since' => A::MOMENT, 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'accountingPosting' => ['recordType' => 'personPayment', 'recordId' => A::id('personPayment')], 'violationReview' => null, 'notes' => [],
            'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'personEarning' => null, 'sessionListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null,
        ]]));

        $this->get('/admin/task-lists/accountingPostings')->assertSee('href="http://localhost/admin/accounting-postings?recordType=personPayment&amp;recordId='.A::id('personPayment').'" data-testid="itemLeadsTo">The posting log</a>', false);
        $this->scriptPage();
        $page = $this->get('/admin/accounting-postings?recordType=personPayment&recordId='.A::id('personPayment'))->assertOk();
        $this->assertSame(['recordType' => 'personPayment', 'recordId' => A::id('personPayment'), 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/accountingPostings')[0]['query'], 'The log is listed on the record\'s one posting.');
        $page->assertSee('Showing the posting of one record.');
    }

    /**
     * Script the page's reads.
     *
     * @param  bool  $plugins  Whether the person may list plugins and so reads the books' name.
     */
    private function scriptPage(bool $plugins = true): void
    {
        $this->api->respond('GET', '/api/v1/accountingPostings', 200, A::list([
            self::posting('posting1', 'payment', 'posted', ['payeeType' => 'customer', 'payee' => ['etag' => '"r6"', 'plugin' => 'QuickBooks', 'type' => 'customer', 'reference' => '58', 'name' => 'Sample Teacher'], 'docNumber' => 'QB-1001', 'externalLink' => 'https://app.qbo.example/app/salesreceipt?txnId=12', 'externalId' => '12', 'externalType' => 'SalesReceipt', 'recordId' => A::id('payment')]),
            self::posting('posting2', 'personPayment', 'needsPerson', ['payeeType' => 'vendor', 'lastFaultCode' => 'needsPerson', 'lastFaultWords' => 'Pick the vendor for Sample Teacher.']),
            self::posting('posting3', 'refund', 'deletedThere', ['payeeType' => 'customer', 'lastFaultWords' => 'The object was deleted in QuickBooks.']),
            self::posting('posting6', 'payout', 'switchOff'),
        ]));
        $this->api->respond('GET', '/api/v1/accountingBalances', 200, A::list([
            ['etag' => '"r2"', 'paymentPlugin' => 'Square', 'expected' => ['amount' => 12000, 'currency' => 'USD'], 'books' => null],
        ]));
        if ($plugins) {
            $this->scriptPlugin();
        }
    }

    /**
     * Script the accounting plugin that is on.
     */
    private function scriptPlugin(): void
    {
        $this->api->respond('GET', '/api/v1/plugins', 200, A::list([['id' => A::id('plugin'), 'etag' => '"r3"', 'name' => 'QuickBooks', 'capability' => 'accountingExporterInterface', 'sections' => [], 'filesMissing' => false]]));
    }

    /**
     * A posting as listAccountingPostings answers it.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $recordType  The type of its record.
     * @param  string  $state  Where it stands.
     * @param  array<string, mixed>  $fields  Fields to change.
     * @return array<string, mixed>
     */
    public static function posting(string $word, string $recordType, string $state, array $fields = []): array
    {
        return [
            'id' => A::id($word), 'etag' => '"r'.substr(hash('sha256', $word), 0, 32).'"', 'recordType' => $recordType, 'recordId' => A::id($word.'Record'),
            'day' => '2030-01-15', 'amount' => ['amount' => 5000, 'currency' => 'USD'],
            'person' => ['id' => A::id('teacher'), 'etag' => '"r4"', 'name' => 'Sample Teacher', 'photoUrl' => null],
            'payeeType' => null, 'payee' => null, 'paymentPlugin' => null, 'state' => $state, 'tries' => 1, 'nextTryAt' => null, 'lastFaultCode' => null, 'lastFaultWords' => null,
            'externalType' => null, 'externalId' => null, 'externalLink' => null, 'docNumber' => null, 'postedAt' => null, 'createdAt' => A::MOMENT,
            ...$fields,
        ];
    }
}
