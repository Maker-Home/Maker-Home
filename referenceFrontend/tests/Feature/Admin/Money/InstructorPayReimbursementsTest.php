<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The treasurer's answers to instructors' reimbursement requests, on the page of instructor pay (docs/design.md
 * INS-10 to INS-12), with the client faked: the Waiting tab's card Reimbursements waiting lists each request with
 * its receipt, and its Approve and Decline open their forms; Approve sends no amount where
 * it is the one asked and the amount with the reason where less; Decline sends the reason; both are drawn disabled
 * without the permission; and the Approved tab offers Void on a reimbursement line, whose form sends the reason.
 */
final class InstructorPayReimbursementsTest extends AdminScreenTestCase
{
    /** The treasurer's permissions for instructor pay and its reimbursements. */
    private const array TREASURER = ['money.instructorEarning.view', 'money.instructorPayment.view', 'money.instructorEarning.approve', 'money.instructorEarning.correct', 'money.instructorPayment.create', 'money.instructorPayment.void',
        'money.reimbursementRequest.view', 'money.reimbursementRequest.approve', 'money.reimbursementRequest.decline', 'money.reimbursementRequest.void'];

    /** The requests' path on the API. */
    private const string REQUESTS = '/api/v1/reimbursementRequests';

    /** The version tag of the request as its read answers it. */
    private const string TAG = '"r6d6d6d6d6d6d6d6d6d6d6d6d6d6d6d6d"';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/instructorEarnings', 200, A::list([]));
    }

    /**
     * A request as the API answers it, waiting, with one picture of its receipt.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields that differ.
     * @return array<string, mixed>
     */
    private static function request(string $word, array $fields = []): array
    {
        return [
            'id' => A::id($word), 'etag' => self::TAG,
            'instructor' => ['id' => A::id('instructor'), 'etag' => '"ra77ab3bfea17814815f195d91e9af8d8"', 'name' => 'Sample Instructor'],
            'event' => ['id' => A::id('laser'), 'etag' => '"rd402aad571ef3e60a296fba34d4466ee"', 'name' => 'Laser engraver basics'],
            'amount' => ['amount' => 4250, 'currency' => 'USD'], 'description' => 'Plywood and glue',
            'receipts' => [['id' => A::id('receipt'), 'etag' => '"r9decc5e5bf3883cf5259f7c30ba2b843"', 'url' => 'https://server.example.org/api/v1/reimbursementRequests/'.A::id($word).'/receipts/'.A::id('receipt'), 'width' => 600, 'height' => 800]],
            'state' => 'waiting', 'createdAt' => A::MOMENT, 'endedAt' => null, 'reason' => null, 'approvedAmount' => null, 'earning' => null, 'endedByIntegrationKey' => null,
            ...$fields,
        ];
    }

    public function test_the_waiting_tab_lists_the_requests_that_wait_with_their_receipts_and_offers_approve_and_decline(): void
    {
        $this->signInHolding([...self::TREASURER, 'members.person.view']);
        $this->api->answer('GET', self::REQUESTS, 200, A::list([self::request('asked')]));

        $page = $this->get('/admin/instructorPay');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Reimbursements waiting', 'Instructor', 'Class', 'Amount', 'What for', 'Receipt', 'Asked', 'Sample Instructor', 'Laser engraver basics', '$42.50', 'Plywood and glue']);
        $page->assertSee('id="reimbursementRequest-'.A::id('asked').'"', false);
        $page->assertSee('href="/photos/reimbursementRequests/'.A::id('asked').'/receipts/'.A::id('receipt').'" target="_blank"', false);
        $page->assertSee('href="http://localhost/admin/instructorPay/reimbursements/'.A::id('asked').'/approve" data-mh-modal="" data-mh-target="reimbursementsWaiting"', false);
        $page->assertSee('href="http://localhost/admin/instructorPay/reimbursements/'.A::id('asked').'/decline" data-mh-modal="" data-mh-target="reimbursementsWaiting"', false);
        $this->assertSame('waiting', $this->api->callsTo('GET', self::REQUESTS)[0]['query']['state'] ?? null);

    }

    public function test_approve_sends_no_amount_where_it_is_the_one_asked_and_the_amount_with_the_reason_where_it_differs(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', self::REQUESTS.'/'.A::id('asked'), 200, self::request('asked'));
        $form = $this->get('/admin/instructorPay/reimbursements/'.A::id('asked').'/approve')->assertOk();
        $form->assertSeeInOrder(['Approve the reimbursement for Sample Instructor', 'Laser engraver basics', '$42.50', 'Plywood and glue', 'Amount', 'Reason', 'Approve']);
        $form->assertSee('value="42.50"', false);
        $path = self::REQUESTS.'/'.A::id('asked').'/approve';
        $this->api->answer('POST', $path, 200, self::request('asked', ['state' => 'approved', 'approvedAmount' => ['amount' => 4250, 'currency' => 'USD']]));
        $this->api->answer('POST', $path, 200, self::request('asked', ['state' => 'approved', 'approvedAmount' => ['amount' => 2000, 'currency' => 'USD']]));

        $this->post('/admin/instructorPay/reimbursements/'.A::id('asked').'/approve', ['etag' => self::TAG, 'currency' => 'USD', 'asked' => '4250', 'amount' => '42.50', 'reason' => ''])->assertRedirect('/admin/instructorPay');
        $this->from('/admin/instructorPay/reimbursements/'.A::id('asked').'/approve')->post('/admin/instructorPay/reimbursements/'.A::id('asked').'/approve', ['etag' => self::TAG, 'currency' => 'USD', 'asked' => '4250', 'amount' => '20', 'reason' => ''])
            ->assertRedirect('/admin/instructorPay/reimbursements/'.A::id('asked').'/approve');
        $this->post('/admin/instructorPay/reimbursements/'.A::id('asked').'/approve', ['etag' => self::TAG, 'currency' => 'USD', 'asked' => '4250', 'amount' => '20', 'reason' => 'Half went to another class.'])->assertRedirect('/admin/instructorPay');

        $sent = $this->api->callsTo('POST', $path);
        $this->assertCount(2, $sent, 'A changed amount with no reason is not sent.');
        $this->assertSame([], $sent[0]['body'] ?? []);
        $this->assertSame(['amount' => ['amount' => 2000, 'currency' => 'USD'], 'reason' => 'Half went to another class.'], $sent[1]['body']);
        $this->assertSame(self::TAG, $sent[0]['headers']['If-Match'] ?? null);
    }

    public function test_decline_sends_the_reason_the_instructor_is_told(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = self::REQUESTS.'/'.A::id('asked').'/decline';
        $this->api->answer('POST', $path, 200, self::request('asked', ['state' => 'declined', 'reason' => 'A personal purchase.']));

        $this->post('/admin/instructorPay/reimbursements/'.A::id('asked').'/decline', ['etag' => self::TAG, 'reason' => 'A personal purchase.', 'idempotencyKey' => str_repeat('d', 32)])->assertRedirect('/admin/instructorPay');

        $this->assertSame(['reason' => 'A personal purchase.'], $this->api->callsTo('POST', $path)[0]['body']);
        $this->get('/admin/instructorPay')->assertSee('Reimbursement declined');
    }

    public function test_approve_and_decline_are_drawn_disabled_with_their_words_without_the_permission(): void
    {
        $this->signInHolding(['money.instructorEarning.view', 'money.instructorPayment.view', 'money.reimbursementRequest.view']);
        $this->api->answer('GET', self::REQUESTS, 200, A::list([self::request('asked')]));

        $page = (string) $this->get('/admin/instructorPay')->getContent();

        foreach (['approveReimbursement', 'declineReimbursement'] as $testid) {
            $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-outline-secondary btn-sm" disabled(="")? title="'.preg_quote(NoPermission::WORDS, '#').'" data-testid="'.$testid.'">#', $page);
        }
        $this->assertStringNotContainsString('/reimbursements/'.A::id('asked').'/approve"', $page);
    }

    public function test_the_approved_tab_offers_void_on_a_reimbursement_line_and_its_form_sends_the_reason(): void
    {
        $this->signInHolding(self::TREASURER);
        $line = [
            'id' => A::id('back'), 'etag' => '"rad6e01b67aa0eccd5893014cb4193e35"',
            'instructor' => ['id' => A::id('instructor'), 'etag' => '"ra77ab3bfea17814815f195d91e9af8d8"', 'name' => 'Sample Instructor'],
            'event' => ['id' => A::id('laser'), 'etag' => '"rd402aad571ef3e60a296fba34d4466ee"', 'name' => 'Laser engraver basics'],
            'type' => 'reimbursement', 'amount' => ['amount' => 4250, 'currency' => 'USD'], 'corrects' => null, 'reason' => null, 'madeByIntegrationKey' => null, 'facts' => null,
            'status' => 'approved', 'approvedByIntegrationKey' => null, 'payment' => null,
        ];
        $this->api->answer('GET', '/api/v1/instructorPaymentsDue', 200, ['items' => [['etag' => '"rb5b43a9a307499f19bb871f46b5e99dd"', 'instructor' => ['id' => A::id('instructor'), 'etag' => '"r8ff7bc754e05eb9d931f014b2c096561"', 'name' => 'Sample Instructor'], 'amount' => ['amount' => 4250, 'currency' => 'USD'], 'payable' => true, 'earnings' => [$line]]]]);
        $this->api->answer('GET', self::REQUESTS, 200, A::list([self::request('asked', ['state' => 'approved', 'approvedAmount' => ['amount' => 4250, 'currency' => 'USD'], 'earning' => A::id('back')])]));

        $page = $this->get('/admin/instructorPay/approved');

        $page->assertSeeInOrder(['Type', 'Laser engraver basics', 'Reimbursement', 'Supplies paid back against a receipt', '$42.50', 'Void']);
        $page->assertSee('href="http://localhost/admin/instructorPay/reimbursements/'.A::id('asked').'/void" data-mh-modal="" data-mh-target="approvedList"', false);
        $this->assertSame('approved', $this->api->callsTo('GET', self::REQUESTS)[0]['query']['state'] ?? null);
        $path = self::REQUESTS.'/'.A::id('asked').'/void';
        $this->api->answer('POST', $path, 200, self::request('asked', ['state' => 'voided', 'reason' => 'Wrong class.']));

        $this->post('/admin/instructorPay/reimbursements/'.A::id('asked').'/void', ['etag' => self::TAG, 'reason' => 'Wrong class.', 'idempotencyKey' => str_repeat('v', 32)])->assertRedirect('/admin/instructorPay/approved');

        $sent = $this->api->callsTo('POST', $path)[0];
        $this->assertSame(['reason' => 'Wrong class.'], $sent['body']);
        $this->assertSame([str_repeat('v', 32), self::TAG], [$sent['headers']['Idempotency-Key'] ?? null, $sent['headers']['If-Match'] ?? null]);
    }
}
