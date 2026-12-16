<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;

/**
 * The admin's disputes (docs/design.md PAY-11, W-16, QUE-3), with the client faked: the list, open ones
 * as it opens and every one on a chip; one dispute with its reports and notes, which says nothing is
 * done to the member and why its payment is not refunded; a note added; and the task list of disputes
 * leading to a dispute's page. The dispute's page under the record head is held by DisputeAndRecoveryPagesTest.
 */
final class DisputesScreensTest extends AdminScreenTestCase
{
    /** Everything the treasurer does with disputes. */
    private const array TREASURER = ['money.dispute.view', 'money.dispute.edit', 'money.payment.view', 'money.charge.view', 'money.refundOrder.view', 'money.refundOrder.create', 'money.payment.edit', 'money.refund.create', 'money.refundOrder.confirm', 'money.refundOrder.settle'];

    public function test_the_list_shows_every_dispute_and_the_open_ones_by_the_open_filter_of_its_bar(): void
    {
        $this->signInHolding([...self::TREASURER, 'money.account.view']);
        $this->api->respond('GET', '/api/v1/disputes', 200, A::list([M::dispute('lost', ['state' => 'lost', 'events' => [['state' => 'lost', 'at' => A::MOMENT, 'amount' => null]]])]));
        $this->api->respond('GET', '/api/v1/disputes', 200, A::list([M::dispute('dispute')], 'nextDisputes'));

        $all = $this->get('/admin/disputes');
        $open = $this->get('/admin/disputes?open=yes');

        self::assertAdminPage($all);
        self::assertMenuOffers($all, 'Disputes');
        $this->assertSame(['returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/disputes')[0]['query']);
        $this->assertSame(['open' => 'true', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/disputes')[1]['query']);
        $this->assertMatchesRegularExpression('#data-testid="pill-open".*?<summary class="btn mh-btn--soft mh-pill">Open<#s', (string) $all->getContent(), 'Open is on the bar, not set.');
        $all->assertDontSee('data-testid="disputeChips"', false)->assertSeeInOrder(['Sample Payer', 'Lost', 'Not named']);
        $open->assertSee('>Open: Yes<', false)->assertSee('View: Open');
        $open->assertSeeInOrder(['Payer', 'Status', 'Recorded', 'Amount', 'Sample Payer', 'Open', '$50.00']);
        $this->assertMatchesRegularExpression('#href="http://localhost/admin/disputes/'.A::id('dispute').'\?from=%2Fadmin%2Fdisputes%3F[^"]*open%3Dyes[^"]*"#', (string) $open->getContent(), 'A row carries the list\'s address, so the dispute\'s page steps through it.');
        $open->assertSee('href="http://localhost/admin/disputes?open=yes&amp;cursor=nextDisputes"', false);
    }

    public function test_without_the_permission_for_its_field_the_open_filter_is_drawn_disabled(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/disputes', 200, A::list([]));

        $this->get('/admin/disputes?open=yes')->assertStatus(303)->assertRedirect('http://localhost/admin/disputes');
        $page = (string) $this->get('/admin/disputes')->assertOk()->getContent();

        $this->assertSame([['returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/disputes'), 'query'), 'A field the person is not shown is not sent.');
        $this->assertMatchesRegularExpression('#<button type="button" class="mh-pill mh-pill--disabled" disabled title="[^"]+" data-testid="pill-open"#', $page);
    }

    public function test_no_dispute_says_so(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/disputes', 200, A::list([]));

        $this->get('/admin/disputes')->assertSee('No payment has been disputed.');
    }

    public function test_an_open_dispute_says_nothing_is_done_to_the_member_and_why_its_payment_is_not_refunded(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute', [
            'notes' => [['id' => A::id('note'), 'etag' => '"rafd1b7bd9e2f934757488b7ad1bd2f9d"', 'words' => 'Sent the signed agreement.', 'writtenAt' => A::MOMENT, 'writtenByPersonId' => A::id('treasurer')]],
        ]));

        $page = $this->get('/admin/disputes/'.A::id('dispute'));

        self::assertAdminPage($page);
        $page->assertSee('Dispute by Sample Payer')->assertSee('Nothing is done to the member.');
        $page->assertSee('The payment is not refunded here while the bank decides: a refund now would refund the money twice.');
        $page->assertSee('href="http://localhost/admin/charges/'.A::id('charge').'"', false)->assertSee('href="http://localhost/admin/payments/'.A::id('payment').'"', false);
        $page->assertSeeInOrder(['Reports from the payment company', 'Open', '$50.00', 'Notes', 'Add note', 'Sent the signed agreement.']);
        $page->assertSee('data-testid="recordChargeback"', false)->assertDontSee('>Refund<', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/disputes/'.A::id('dispute')));
    }

    public function test_a_won_dispute_says_the_money_stays_offers_nothing_to_record_and_draws_the_note_disabled(): void
    {
        $this->signInHolding(['money.dispute.view']);
        $won = M::dispute('dispute', ['state' => 'won']);
        unset($won['notes']);
        $this->api->respond('GET', '/api/v1/disputes/'.A::id('dispute'), 200, $won);

        $page = $this->get('/admin/disputes/'.A::id('dispute'));

        $page->assertSee('The bank decided for the organization, and the money stays.')->assertSee('The notes are not shown to you.');
        $page->assertDontSee('data-testid="recordChargeback"', false);
        self::assertControlDisabled($page, 'addNote');
        $this->assertControlsDisabledNotLeftOut('/admin/disputes/'.A::id('dispute'), [PermissionKey::MoneyDisputeView], function (): void {
            $this->api->respond('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute'));
        });
    }

    public function test_a_note_is_added_with_its_key_and_a_refused_note_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/disputes/'.A::id('dispute').'/notes';
        $this->api->respond('POST', $path, 201, M::dispute('dispute'));
        $this->api->respond('POST', $path, 403, A::refusal('permissionMissing', 'You may not work disputes. Ask for a role that holds the permission.', permission: 'money.dispute.edit'));
        $this->api->fallback('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute'));

        $this->post('/admin/disputes/'.A::id('dispute').'/notes', ['words' => 'Called the payer.', 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect('http://localhost/admin/disputes/'.A::id('dispute'));
        $this->assertSame(['words' => 'Called the payer.'], $this->api->callsTo('POST', $path)[0]['body']);
        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', $path)[0]['headers']['Idempotency-Key']);
        $this->assertNull(session('admin.done'));

        $this->assertBackWithRefusal($this->post('/admin/disputes/'.A::id('dispute').'/notes', ['words' => 'Again.']), '/admin/disputes/'.A::id('dispute').'/note',
            'You may not work disputes. Ask for a role that holds the permission.');
    }

    public function test_the_task_list_of_disputes_leads_each_to_its_page(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/taskLists/disputes/tasks', 200, A::list([[
            'id' => A::id('item'),
            'etag' => '"r384d1267d8feff85097c3da79fedbac8"', 'taskListKey' => 'disputes', 'record' => ['type' => 'dispute', 'id' => A::id('dispute'), 'etag' => '"r90a6ea6c6ad550140a1707e3e5f5930f"'],
            'person' => A::personSummary('payer', 'Sample Payer'), 'since' => A::MOMENT, 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'accountingPosting' => null, 'violationReview' => null, 'notes' => [],
            'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'personEarning' => null, 'sessionListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null,
        ]]));

        $this->get('/admin/task-lists/disputes')->assertSee('href="http://localhost/admin/disputes/'.A::id('dispute').'" data-testid="itemLeadsTo">The dispute</a>', false);
    }
}
