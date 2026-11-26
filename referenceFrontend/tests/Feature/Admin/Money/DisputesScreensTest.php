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
 * done to the member and why its payment is not refunded; a note added; and the queue of disputes
 * leading to a dispute's page.
 */
final class DisputesScreensTest extends AdminScreenTestCase
{
    /** Everything the treasurer does with disputes. */
    private const array TREASURER = ['money.dispute.view', 'money.dispute.edit', 'money.payment.view', 'money.charge.view', 'money.refundOrder.view', 'money.refundOrder.create', 'money.payment.edit', 'money.refund.create', 'money.refundOrder.confirm', 'money.refundOrder.settle'];

    public function test_the_list_shows_the_open_disputes_first_and_every_one_on_its_chip(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/disputes', 200, A::list([M::dispute('dispute')], 'nextDisputes'));
        $this->api->answer('GET', '/api/v1/disputes', 200, A::list([M::dispute('lost', ['state' => 'lost', 'events' => [['state' => 'lost', 'at' => A::MOMENT, 'amount' => null]]])]));

        $open = $this->get('/admin/disputes');
        $all = $this->get('/admin/disputes?show=all');

        self::assertAdminPage($open);
        self::assertMenuOffers($open, 'Disputes');
        $this->assertSame(['open' => 'true', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/disputes')[0]['query']);
        $this->assertSame(['returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/disputes')[1]['query']);
        $open->assertSeeInOrder(['Payer', 'Status', 'Recorded', 'Amount', 'Sample Payer', 'Open', '$50.00']);
        $open->assertSee('href="http://localhost/admin/disputes/'.A::id('dispute').'"', false)->assertSee('href="http://localhost/admin/disputes?cursor=nextDisputes"', false);
        $all->assertSeeInOrder(['Sample Payer', 'Lost', 'Not named']);
    }

    public function test_no_open_dispute_says_so(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/disputes', 200, A::list([]));

        $this->get('/admin/disputes')->assertSee('No dispute is open.');
    }

    public function test_an_open_dispute_says_nothing_is_done_to_the_member_and_why_its_payment_is_not_refunded(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute', [
            'notes' => [['id' => A::id('note'), 'etag' => '"rafd1b7bd9e2f934757488b7ad1bd2f9d"', 'words' => 'Sent the signed agreement.', 'writtenAt' => A::MOMENT, 'writtenByPersonId' => A::id('treasurer')]],
        ]));

        $page = $this->get('/admin/disputes/'.A::id('dispute'));

        self::assertAdminPage($page);
        $page->assertSee('Dispute by Sample Payer')->assertSee('Nothing is done to the member.');
        $page->assertSee('The payment is not refunded here while the bank decides: a refund now would refund the money twice.');
        $page->assertSee('href="http://localhost/admin/charges/'.A::id('charge').'"', false)->assertSee('href="http://localhost/admin/payments/'.A::id('payment').'"', false);
        $page->assertSeeInOrder(['Reports from the payment company', 'Open', '$50.00', 'Notes', 'Sent the signed agreement.', 'Add a note', 'Add the note']);
        $page->assertSee('data-testid="recordChargeback"', false)->assertDontSee('>Refund<', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/disputes/'.A::id('dispute')));
    }

    public function test_a_won_dispute_says_the_money_stays_offers_nothing_to_record_and_draws_the_note_disabled(): void
    {
        $this->signInHolding(['money.dispute.view']);
        $won = M::dispute('dispute', ['state' => 'won']);
        unset($won['notes']);
        $this->api->answer('GET', '/api/v1/disputes/'.A::id('dispute'), 200, $won);

        $page = $this->get('/admin/disputes/'.A::id('dispute'));

        $page->assertSee('The bank decided for the organization, and the money stays.')->assertSee('The notes are not shown to you.');
        $page->assertDontSee('data-testid="recordChargeback"', false);
        self::assertControlDisabled($page, 'addNote');
        $this->assertControlsDisabledNotLeftOut('/admin/disputes/'.A::id('dispute'), [PermissionKey::MoneyDisputeView], function (): void {
            $this->api->answer('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute'));
        });
        $this->assertMatchesRegularExpression('/<textarea[^>]*name="words"[^>]*\sdisabled\s/', (string) $page->getContent(), 'The note is drawn disabled.');
    }

    public function test_a_note_is_added_with_its_key_and_a_refused_note_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/disputes/'.A::id('dispute').'/notes';
        $this->api->answer('POST', $path, 201, M::dispute('dispute'));
        $this->api->answer('POST', $path, 403, A::refusal('permissionMissing', 'You may not work disputes. Ask for a role that holds the permission.', permission: 'money.dispute.edit'));
        $this->api->fallback('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute'));

        $this->post('/admin/disputes/'.A::id('dispute').'/notes', ['words' => 'Called the payer.', 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect('http://localhost/admin/disputes/'.A::id('dispute'));
        $this->assertSame(['words' => 'Called the payer.'], $this->api->callsTo('POST', $path)[0]['body']);
        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', $path)[0]['headers']['Idempotency-Key']);
        $this->assertSame('The note is added.', session('admin.done'));

        $this->assertBackWithRefusal($this->post('/admin/disputes/'.A::id('dispute').'/notes', ['words' => 'Again.']), '/admin/disputes/'.A::id('dispute'),
            'You may not work disputes. Ask for a role that holds the permission.');
    }

    public function test_the_queue_of_disputes_leads_each_to_its_page(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/queues/disputes/items', 200, A::list([[
            'id' => A::id('item'),
            'etag' => '"r384d1267d8feff85097c3da79fedbac8"', 'queueKey' => 'disputes', 'record' => ['type' => 'dispute', 'id' => A::id('dispute'), 'etag' => '"r90a6ea6c6ad550140a1707e3e5f5930f"'],
            'person' => A::personSummary('payer', 'Sample Payer'), 'since' => A::MOMENT, 'takenBy' => null, 'takenAt' => null, 'notes' => [],
            'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'instructorEarning' => null, 'eventListing' => null, 'sourceRoll' => null,
        ]]));

        $this->get('/admin/queues/disputes')->assertSee('href="http://localhost/admin/disputes/'.A::id('dispute').'" data-testid="itemLeadsTo">The dispute</a>', false);
    }
}
