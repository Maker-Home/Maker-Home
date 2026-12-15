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
 * The page Accounting postings (docs/design.md PAY-15, QBO-6, W-150), with the client faked: the list under
 * its bar, each posting with the books' words, Open in the books named by the plugin, Retry and Post again
 * in place and disabled without the permission, and the clearing balances under it. The admin menu does not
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

        $page = $this->get('/admin/accountingPostings?state=failed');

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
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/admin/accountingPostings/'.A::id('posting2').'/retry" data-mh-target="'.ListAccountingPostings::LIST.'"#', $html, 'Retry acts in place on the list.');
        $this->assertMatchesRegularExpression('#action="http://localhost/admin/accountingPostings/'.A::id('posting3').'/repost"#', $html);
    }

    public function test_retry_goes_back_to_the_page_it_was_pressed_on_and_a_refusal_stands_beside_it(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('POST', '/api/v1/accountingPostings/'.A::id('posting2').'/retry', 200, self::posting('posting2', 'personPayment', 'posted'));
        $this->api->respond('POST', '/api/v1/accountingPostings/'.A::id('posting3').'/repost', 409, A::refusal('alreadyExists', 'It is still in the books. Delete it there first.'));
        $from = 'http://localhost/admin/accountingPostings?state=failed';

        $this->from($from)->post('/admin/accountingPostings/'.A::id('posting2').'/retry')->assertRedirect($from);
        $this->from($from)->post('/admin/accountingPostings/'.A::id('posting3').'/repost')->assertRedirect($from);
        $this->scriptPage();
        $redrawn = (string) $this->get('/admin/accountingPostings?state=failed', InPlace::read(ListAccountingPostings::LIST))->getContent();

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/accountingPostings/'.A::id('posting2').'/retry'));
        $this->assertStringContainsString('It is still in the books. Delete it there first.', InPlace::part($redrawn, ListAccountingPostings::LIST));
    }

    public function test_without_the_permission_to_retry_the_acts_are_drawn_disabled(): void
    {
        $this->signInHolding(['money.accountingPosting.view']);
        $this->scriptPage(false);

        $html = (string) $this->get('/admin/accountingPostings')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#disabled(="")? title="'.preg_quote(NoPermission::WORDS, '#').'" data-testid="posting-retry"#', $html);
        $this->assertStringContainsString('Open in the books', $html, 'A person who may not list plugins reads "the books".');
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

        $this->get('/admin/taskLists/accountingPostings')->assertSee('href="http://localhost/admin/accountingPostings?recordType=personPayment&amp;recordId='.A::id('personPayment').'" data-testid="itemLeadsTo">The posting log</a>', false);
        $this->scriptPage();
        $page = $this->get('/admin/accountingPostings?recordType=personPayment&recordId='.A::id('personPayment'))->assertOk();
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
            self::posting('posting1', 'payment', 'posted', ['docNumber' => 'QB-1001', 'externalLink' => 'https://app.qbo.example/app/salesreceipt?txnId=12', 'externalId' => '12', 'externalType' => 'SalesReceipt', 'recordId' => A::id('payment')]),
            self::posting('posting2', 'personPayment', 'needsPerson', ['lastFaultCode' => 'needsPerson', 'lastFaultWords' => 'Pick the vendor for Sample Teacher.']),
            self::posting('posting3', 'refund', 'deletedThere', ['lastFaultWords' => 'The object was deleted in QuickBooks.']),
            self::posting('posting6', 'payout', 'switchOff'),
        ]));
        $this->api->respond('GET', '/api/v1/accountingBalances', 200, A::list([
            ['etag' => '"r2"', 'paymentPlugin' => 'Square', 'expected' => ['amount' => 12000, 'currency' => 'USD'], 'books' => null],
        ]));
        if ($plugins) {
            $this->api->respond('GET', '/api/v1/plugins', 200, A::list([['id' => A::id('plugin'), 'etag' => '"r3"', 'name' => 'QuickBooks', 'capability' => 'accountingExporterInterface', 'sections' => [], 'filesMissing' => false]]));
        }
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
            'paymentPlugin' => null, 'state' => $state, 'tries' => 1, 'nextTryAt' => null, 'lastFaultCode' => null, 'lastFaultWords' => null,
            'externalType' => null, 'externalId' => null, 'externalLink' => null, 'docNumber' => null, 'postedAt' => null, 'createdAt' => A::MOMENT,
            ...$fields,
        ];
    }
}
