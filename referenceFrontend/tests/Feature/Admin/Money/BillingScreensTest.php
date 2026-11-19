<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;

/**
 * The admin's billing (docs/design.md PAY-6, PAY-33, MIG-27, R636), with the client faked: the billing
 * runs over the days the filters choose, the upcoming renewals, and one payer's renewals, where a
 * membership is billed by invoice or charged to the saved method again, and a renewal held for a term
 * given back is resumed through a reauthentication.
 */
final class BillingScreensTest extends AdminScreenTestCase
{
    /** Everything the treasurer does with billing. */
    private const array TREASURER = ['money.billing.view', 'money.billing.run', 'money.account.view', 'members.person.view', 'members.membership.view'];

    public function test_the_billing_runs_open_on_the_last_seven_days_and_show_what_each_did(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/billingRuns', 200, A::list([
            B::runEntry(),
            B::runEntry(['payer' => null, 'outcome' => 'notInvoiced', 'invoiceId' => null, 'chargeId' => null, 'chargeState' => null, 'words' => 'The price could not be worked out.']),
            B::runEntry(['outcome' => 'charged', 'chargeState' => 'failed', 'words' => 'Charged, and the card was declined.']),
        ], 'nextRuns'));

        $page = $this->get('/admin/billing/runs');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Billing');
        $this->assertSame(['from' => '2030-01-09', 'until' => M::DAY], $this->api->callsTo('GET', '/api/v1/billingRuns')[0]['query']);
        $page->assertSeeInOrder(['Day', 'Payer', 'Result', 'Why', 'Invoice', 'Charge', 'The payer', 'Charged', 'Membership dues were invoiced and charged.', 'The invoice', 'Paid',
            'Not shown to you', 'Failed', 'The price could not be worked out.', 'None', 'None', 'Charged, and the card was declined.', 'Failed']);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('payer').'/billing"', false)
            ->assertSee('href="http://localhost/admin/charges/'.A::id('charge').'"', false)
            ->assertSee('href="http://localhost/admin/billing/runs?from=2030-01-09&amp;to=2030-01-15&amp;cursor=nextRuns"', false);
    }

    public function test_the_billing_runs_take_the_days_of_the_filters_and_show_a_refusal_of_them_in_place_of_the_list(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/billingRuns', 400, A::refusal('malformed', 'The last day is at most 92 days after the first.'));

        $page = $this->get('/admin/billing/runs?from=2030-01-01&to=2030-12-31');

        self::assertAdminPage($page);
        $this->assertSame(['from' => '2030-01-01', 'until' => '2030-12-31'], $this->api->callsTo('GET', '/api/v1/billingRuns')[0]['query']);
        $page->assertSee('The last day is at most 92 days after the first.')->assertSee('value="2030-12-31"', false);
    }

    public function test_the_billing_runs_are_refused_in_the_apis_words_and_absent_from_the_menu_without_the_permission(): void
    {
        $this->signInHolding(['money.invoice.list']);
        $this->api->answer('GET', '/api/v1/billingRuns', 403, A::refusal('permissionMissing', 'You may not view billing. Ask for a role that holds the permission.', permission: 'money.billing.view'));

        $page = $this->get('/admin/billing/runs');

        $page->assertSee('You may not view billing. Ask for a role that holds the permission.');
        self::assertMenuDisables($page, 'Billing');
    }

    public function test_the_upcoming_renewals_open_on_the_next_thirty_days_and_lead_to_each_payer(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/upcomingRenewals', 200, ['items' => [B::upcomingRenewal(), B::upcomingRenewal(['payer' => null])]]);

        $page = $this->get('/admin/billing/renewals');

        self::assertAdminPage($page);
        $this->assertSame(['from' => M::DAY, 'until' => '2030-02-14'], $this->api->callsTo('GET', '/api/v1/upcomingRenewals')[0]['query']);
        $page->assertSeeInOrder(['Day', 'Payer', 'What falls due', 'Amount', 'The payer', 'Sample Plan dues', 'Membership dues', '$50.00', '$50.00', 'Not shown to you']);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('payer').'/billing"', false)->assertSee('A renewal on hold is not listed here.');
    }

    public function test_no_renewal_coming_says_so(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/upcomingRenewals', 200, ['items' => []]);

        $this->get('/admin/billing/renewals?from=2030-01-01&to=2030-01-31')->assertSee('Nothing falls due from');
    }

    public function test_a_payers_billing_page_shows_each_thing_and_offers_the_acts_of_a_membership(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer([B::billedThing(), B::billedThing(['type' => 'itemTerm', 'forId' => A::id('holding'), 'words' => 'Sample Locker', 'renewsByInvoice' => true])], ['termRefunded']);

        $page = $this->get('/admin/people/'.A::id('payer').'/billing');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Pages of Sample Payer', 'aria-current="page"', 'Billing'], false)->assertSee('href="http://localhost/admin/people/'.A::id('payer').'"', false)->assertSee('data-testid="toAccount"', false);
        $page->assertSeeInOrder(['Sample Plan dues', 'Renewal is on hold: the last term was refunded.', 'Saved payment method', 'Bill by invoice', 'Resume renewal', 'Sample Locker', 'Invoice, paid by hand']);
        $page->assertSee('action="http://localhost/admin/people/'.A::id('payer').'/billing/memberships/'.A::id('membership').'/byInvoice"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/memberships/'.A::id('membership')), 'Only the membership is read for its hold.');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="billByInvoice"'), 'The service offers no act of a membership.');
    }

    public function test_a_payers_billing_page_has_back_to_the_list_of_people_as_its_one_way_back(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer([B::billedThing()], []);

        $html = (string) $this->get('/admin/people/'.A::id('payer').'/billing')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<nav class="mh-steps mb-2" aria-label="Back to the list" data-testid="stepping">\s*<span class="btn-group btn-group-sm" role="group">\s*<a class="btn btn-outline-secondary" href="http://localhost/admin/people" data-testid="back">#', $html);
        $this->assertStringNotContainsString('mh-page-header__back', $html);
    }

    public function test_a_payers_billing_page_draws_its_acts_disabled_for_a_person_who_may_not_run_billing(): void
    {
        $this->signInHolding(['money.billing.view', 'money.account.view', 'members.person.view']);
        $this->scriptPayer([B::billedThing(['renewsByInvoice' => true])], ['termVoided']);

        $page = $this->get('/admin/people/'.A::id('payer').'/billing');

        $page->assertSee('Renewal is on hold: the last term was voided.')->assertSee('Invoice, paid by hand');
        self::assertControlDisabled($page, 'chargeSavedMethod');
        self::assertControlDisabled($page, 'resumeRenewal');
        $page->assertDontSee('/billing/memberships/'.A::id('membership').'/bySavedMethod', false)->assertDontSee('/billing/memberships/'.A::id('membership').'/resume', false);
        $this->assertControlsDisabledNotLeftOut('/admin/people/'.A::id('payer').'/billing', [PermissionKey::MoneyBillingView, PermissionKey::MoneyAccountView, PermissionKey::MembersPersonView], function (): void {
            $this->scriptPayer([B::billedThing(['renewsByInvoice' => true])], ['termVoided']);
        }, ['merge']);
    }

    public function test_a_membership_is_billed_by_invoice_and_charged_to_the_saved_method_again(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/memberships/'.A::id('membership').'/renewalByInvoice';
        $answer = ['membershipId' => A::id('membership'), 'personId' => A::id('payer'), 'renewsByInvoice' => true];
        $this->api->answer('PUT', $path, 200, $answer);
        $this->api->answer('DELETE', $path, 200, [...$answer, 'renewsByInvoice' => false]);
        $base = '/admin/people/'.A::id('payer').'/billing/memberships/'.A::id('membership');

        $this->post($base.'/byInvoice')->assertRedirect('http://localhost/admin/people/'.A::id('payer').'/billing');
        $this->assertSame('The membership is billed by invoice from its next billing day.', session('admin.done'));
        $this->post($base.'/bySavedMethod')->assertRedirect('http://localhost/admin/people/'.A::id('payer').'/billing');
        $this->assertSame('The membership is charged to the saved payment method from its next billing day.', session('admin.done'));
        $this->assertCount(1, $this->api->callsTo('PUT', $path));
        $this->assertCount(1, $this->api->callsTo('DELETE', $path));
    }

    public function test_billing_by_invoice_refused_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('PUT', '/api/v1/memberships/'.A::id('membership').'/renewalByInvoice', 403, A::refusal('permissionMissing', 'You may not run billing. Ask for a role that holds the permission.', permission: 'money.billing.run'));
        $this->scriptPayer([B::billedThing()], []);

        $this->assertBackWithRefusal($this->post('/admin/people/'.A::id('payer').'/billing/memberships/'.A::id('membership').'/byInvoice'),
            '/admin/people/'.A::id('payer').'/billing', 'You may not run billing. Ask for a role that holds the permission.');
    }

    public function test_a_held_renewal_is_resumed_through_a_reauthentication(): void
    {
        $this->signInHolding(self::TREASURER);
        $from = '/admin/people/'.A::id('payer').'/billing';
        $action = $from.'/memberships/'.A::id('membership').'/resume';

        $again = $this->sendThroughReauthentication('DELETE', '/api/v1/memberships/'.A::id('membership').'/renewalHold', 200, B::membership(), $from, 'POST', $action, [], 'resumeRenewal', ['membershipId' => A::id('membership')]);

        $again->assertRedirect('http://localhost'.$from);
        $this->assertSame('Renewal is back on. The next term is billed at the next billing run.', session('admin.done'));
    }

    /**
     * Script the payer's person, account and membership reads.
     *
     * @param  list<array<string, mixed>>  $things  What is billed to them.
     * @param  list<string>  $holds  Why the membership's renewal is on hold.
     */
    private function scriptPayer(array $things, array $holds): void
    {
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer').'/account', 200, [...M::account(), 'things' => $things]);
        $this->api->fallback('GET', '/api/v1/memberships/'.A::id('membership'), 200, B::membership($holds));
    }
}
