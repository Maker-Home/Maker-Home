<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;

/**
 * The admin's cases of a failed payment (docs/design.md PAY-21 to PAY-26, R647), with the client faked:
 * a person's cases on their account page, one case's page with its lines, its charges and its next
 * retry, closing it with a reason, and the task list of payments to recover leading to a case's page.
 */
final class RecoveryScreensTest extends AdminScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** Everything an admin who follows failed payments does. */
    private const array FOLLOWS = ['money.recoveryCase.view', 'money.graceExtension.delete', 'money.graceExtension.edit', 'money.recoveryCase.close', 'money.recoveryCase.edit', 'money.recoveryCase.hold', 'money.recoveryCase.release', 'money.recoveryCase.edit', 'money.account.view', 'members.person.view', 'members.personPhoto.view', 'money.billingRun.view'];

    public function test_the_account_page_lists_the_persons_cases_and_leads_to_their_billing(): void
    {
        $this->signInHolding(self::FOLLOWS);
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer').'/account', 200, M::account());
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer').'/recoveryCases', 200, A::list([B::recoveryCase('case', ['status' => 'withAdmins'])], 'nextCases'));

        $page = $this->get('/admin/people/'.A::id('payer').'/account');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Recovery cases', 'Opened', 'For', 'Owed', 'Reason', 'Status', 'Membership dues', '$50.00', 'Declined for now; it may work later', 'With admins']);
        $page->assertSee('href="http://localhost/admin/recoveryCases/'.A::id('case').'"', false)
            ->assertSee('href="http://localhost/admin/people/'.A::id('payer').'/account?casesCursor=nextCases"', false)
            ->assertSee('href="http://localhost/admin/people/'.A::id('payer').'#billing"', false);
    }

    public function test_the_account_page_draws_the_tabs_of_cases_and_payouts_disabled_for_a_person_who_may_not_view_them(): void
    {
        $this->signInHolding(['money.account.view', 'members.person.view', 'members.personPhoto.view']);
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer').'/account', 200, M::account());

        $page = $this->get('/admin/people/'.A::id('payer').'/account');

        $page->assertSee('id="accountCasesTab" role="tab" aria-disabled="true" aria-selected="false" title="'.NoPermission::WORDS.'" data-testid="sectionOff">Recovery cases<span class="visually-hidden">, '.NoPermission::WORDS.'</span>', false);
        $page->assertSee('id="accountPayoutsTab" role="tab" aria-disabled="true" aria-selected="false" title="'.NoPermission::WORDS.'" data-testid="sectionOff">Credit paid out<span class="visually-hidden">, '.NoPermission::WORDS.'</span>', false);
        $page->assertDontSee('data-testid="sectionCases"', false)->assertDontSee('data-testid="sectionPayouts"', false);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('payer').'#billing"', false);
        $this->assertCount(0, $this->api->callsTo('GET', '/api/v1/people/'.A::id('payer').'/recoveryCases'));
    }

    public function test_a_case_shows_what_it_owes_its_charges_its_next_retry_and_offers_close(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-01-20T12:00:00Z'));
        $this->signInHolding(self::FOLLOWS);
        $this->api->respond('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, B::recoveryCase('case', ['held' => true]));

        $page = $this->get('/admin/recoveryCases/'.A::id('case'));

        self::assertAdminPage($page);
        $page->assertSee('Recovery case: Sample Payer')->assertSee('Retrying');
        $page->assertSeeInOrder(['Owed', '$50.00', 'Days overdue', '12, due 8 Jan 2030', 'Reason', 'Declined for now; it may work later', 'Hold', 'On hold', 'Next retry', '18 Jan 2030']);
        $page->assertSeeInOrder(['What it owes', 'Sample Plan dues', 'The invoice', '$50.00', 'Charges and retries', '$50.00', 'Failed', 'The card was declined for now. It may work later.']);
        $page->assertSee('data-testid="closeCase"', false);
        $page->assertSee('href="http://localhost/admin/memberships/'.A::id('membership').'"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/recoveryCases/'.A::id('case')));
    }

    public function test_a_recovered_case_offers_no_close(): void
    {
        $this->signInHolding(self::FOLLOWS);
        $this->api->respond('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, B::recoveryCase('case', ['status' => 'recovered', 'nextRetryOn' => null]));
        $this->get('/admin/recoveryCases/'.A::id('case'))->assertSee('Recovered')->assertSee('None to come')->assertDontSee('data-testid="closeCase"', false);
    }

    public function test_an_open_case_draws_close_disabled_for_a_person_who_may_not_work_cases(): void
    {
        $this->signInHolding(['money.recoveryCase.view']);
        $this->api->respond('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, B::recoveryCase('case'));
        self::assertControlDisabled($this->get('/admin/recoveryCases/'.A::id('case')), 'closeCase');
        $this->assertControlsDisabledNotLeftOut('/admin/recoveryCases/'.A::id('case'), [PermissionKey::MoneyRecoveryCaseView], function (): void {
            $this->api->respond('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, B::recoveryCase('case', ['held' => true, 'hold' => ['reason' => 'Pays Friday.', 'expectedPaymentOn' => null, 'heldAt' => A::MOMENT, 'heldBy' => null]]));
        });
    }

    public function test_a_case_of_another_is_answered_as_the_api_answers_it(): void
    {
        $this->signInHolding(self::FOLLOWS);
        $this->api->respond('GET', '/api/v1/recoveryCases/'.A::id('case'), 404, A::refusal('notFound', 'There is no such case.'));

        $this->get('/admin/recoveryCases/'.A::id('case'))->assertStatus(404)->assertSee('There is no such case.');
    }

    public function test_a_case_is_closed_with_its_reason_and_an_empty_reason_sends_nothing(): void
    {
        $this->signInHolding(self::FOLLOWS);
        $path = '/api/v1/recoveryCases/'.A::id('case').'/close';
        $this->api->respond('POST', $path, 200, B::recoveryCase('case', ['status' => 'ended', 'closedAt' => A::MOMENT]));
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, B::recoveryCase('case'));

        $form = $this->get('/admin/recoveryCases/'.A::id('case').'/close');
        self::assertAdminPage($form);
        $form->assertSee('Close the case of Sample Payer')->assertSee('The $50.00 it owes stays owed, and no money moves.');

        $this->assertBackWithRefusal($this->post('/admin/recoveryCases/'.A::id('case').'/closure', ['etag' => self::TAG, 'reason' => '  ']),
            '/admin/recoveryCases/'.A::id('case').'/close', 'Nothing was sent. Correct the fields marked.', 'closeRecoveryCase-reason');
        $this->assertCount(0, $this->api->callsTo('POST', $path));

        $this->post('/admin/recoveryCases/'.A::id('case').'/closure', ['etag' => self::TAG, 'reason' => 'Moved away; agreed with the treasurer.'])
            ->assertRedirect('http://localhost/admin/recoveryCases/'.A::id('case'));
        $this->assertSame(['reason' => 'Moved away; agreed with the treasurer.'], $this->api->callsTo('POST', $path)[0]['body']);
        $this->assertNull(session('admin.done'));
    }

    public function test_closing_a_recovered_case_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding(self::FOLLOWS);
        $this->api->respond('POST', '/api/v1/recoveryCases/'.A::id('case').'/close', 409, A::refusal('caseNotOpen', 'This case is recovered, so it is not closed.'));
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, B::recoveryCase('case'));

        $this->assertBackWithRefusal($this->post('/admin/recoveryCases/'.A::id('case').'/closure', ['etag' => self::TAG, 'reason' => 'Paid in cash.']),
            '/admin/recoveryCases/'.A::id('case').'/close', 'This case is recovered, so it is not closed.');
    }

    public function test_the_task_list_of_payments_to_recover_leads_each_case_to_its_page(): void
    {
        $this->signInHolding([...self::FOLLOWS, 'system.task.mine.edit', 'system.task.mine.release', 'system.task.mine.take', 'system.task.mine.view']);
        $this->api->respond('GET', '/api/v1/taskLists/paymentsToRecover/tasks', 200, A::list([[
            'id' => A::id('item'),
            'etag' => '"r8f2e07bbede710b45d3e02edac5b420e"', 'taskListKey' => 'paymentsToRecover', 'record' => ['type' => 'recoveryCase', 'id' => A::id('case'), 'etag' => '"rfac824d1565a64f5f4b4c55f243b081a"'],
            'person' => A::personSummary('payer', 'Sample Payer'), 'since' => A::MOMENT, 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'accountingPosting' => null, 'violationReview' => null, 'notes' => [],
            'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'personEarning' => null, 'sessionListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null,
        ]]));

        $this->get('/admin/taskLists/paymentsToRecover')->assertSee('href="http://localhost/admin/recoveryCases/'.A::id('case').'" data-testid="itemLeadsTo">The recovery case</a>', false);
    }
}
