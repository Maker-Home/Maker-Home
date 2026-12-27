<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Money\Billing\BillingRunList;
use App\Http\Controllers\Admin\Money\Billing\UpcomingRenewalList;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListRegistry;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\IncludedPages;
use Tests\Support\RequirementAnswers;

/**
 * The admin's billing, with the client faked: the billing runs and the upcoming renewals on the list's bar over the
 * days its filter sets or this month, one payer's renewals, and a renewal held for a term given back resumed through a
 * reauthentication (PAY-6, PAY-7, PAY-33, MIG-27, ADM-1).
 */
final class BillingScreensTest extends AdminScreenTestCase
{
    /** Everything the treasurer does with billing. */
    private const array TREASURER = ['money.billingRun.view', 'money.account.chargeDue', 'money.membershipRenewal.delete', 'money.membershipRenewal.edit', 'money.account.view', 'members.person.view', 'members.personPhoto.view', 'members.membership.view', 'members.freeMonthGrant.view'];

    public function test_the_billing_runs_open_on_this_month_and_show_what_each_did(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/billingRuns', 200, A::list([
            B::runEntry(),
            B::runEntry(['payer' => null, 'outcome' => 'notInvoiced', 'invoiceId' => null, 'chargeId' => null, 'chargeState' => null, 'words' => 'The price could not be worked out.']),
            B::runEntry(['outcome' => 'charged', 'chargeState' => 'failed', 'words' => 'Charged, and the card was declined.']),
        ], 'nextRuns'));

        $page = $this->get('/admin/billing/runs');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Billing');
        $this->assertSame(['datePreset' => 'thisMonth', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/billingRuns')[0]['query']);
        $page->assertSeeInOrder(['Day', 'Payer', 'Result', 'Why', 'Invoice', 'Charge', 'The payer', 'Charged', 'Membership dues were invoiced and charged.', 'The invoice', 'Paid',
            'Not shown to you', 'Failed', 'The price could not be worked out.', 'None', 'None', 'Charged, and the card was declined.', 'Failed']);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('payer').'#billing"', false)
            ->assertSee('href="http://localhost/admin/charges/'.A::id('charge').'"', false)
            ->assertSee('href="http://localhost/admin/billing/runs?cursor=nextRuns"', false);
        $page->assertSee('<p class="text-secondary" data-testid="daysShown">Showing the runs from 1 Jan 2030 to 31 Jan 2030.</p>', false);
        $this->assertMatchesRegularExpression('#data-testid="pill-from".*?<summary class="btn mh-btn--soft mh-pill">Ran<#s', (string) $page->getContent(), 'Ran is shown, not set.');
        $page->assertSee('<label class="form-label" for="bar-until">To</label>', false)->assertDontSee('data-testid="runFilters"', false);
    }

    public function test_the_billing_runs_offer_only_the_presets_of_at_most_ninety_two_days(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/billingRuns', 200, A::list([]));

        $pill = (string) $this->get('/admin/billing/runs')->assertOk()->getContent();

        preg_match_all('#name="datePreset" value="([A-Za-z0-9]*)"#', $pill, $modes);
        $this->assertSame(['today', 'yesterday', 'last', 'weekToDate', 'monthToDate', 'quarterToDate', 'thisWeek', 'thisMonth', 'thisQuarter', 'lastWeek', 'lastMonth', 'lastQuarter', 'quarter', ''], $modes[1]);
        preg_match_all('#<option value="(Days|Weeks|Months|Years)"#', $pill, $units);
        $this->assertSame(['Days', 'Weeks', 'Months'], $units[1], 'Last offers no unit longer than the list takes.');
        preg_match_all('#<option value="(?:Days|Weeks|Months)" data-most="(\d+)"#', $pill, $most);
        $this->assertSame(['92', '13', '2'], $most[1], 'Last\'s number is held, unit by unit, to no more days than the list takes.');
    }

    public function test_the_billing_runs_take_the_days_set_with_no_line_and_show_a_refusal_of_them_above_the_rows(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/billingRuns', 400, A::refusal('invalidArgument', 'The last day is at most 92 days after the first.'));

        $page = $this->get('/admin/billing/runs?from=2030-01-01&until=2030-12-31');

        self::assertAdminPage($page, 400);
        $this->assertSame(['from' => '2030-01-01', 'until' => '2030-12-31', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/billingRuns')[0]['query']);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('>Ran: Jan 1 – Dec 31<', $html);
        $this->assertLessThan(strpos($html, 'The last day is at most 92 days after the first.'), strpos($html, 'data-testid="listBar"'), 'The bar stays above, to change the days.');
        $page->assertDontSee('data-testid="daysShown"', false)->assertDontSee('data-testid="noRuns"', false);
    }

    public function test_billing_and_its_two_lists_declare_a_range_of_days_through_its_last_day(): void
    {
        $lists = app(ListRegistry::class);

        foreach ([[UpcomingRenewalList::declaration(), 'listUpcomingRenewals', 'Due'], [BillingRunList::declaration(), 'listBillingRuns', 'Ran']] as [$declaration, $operation, $label]) {
            $list = $lists->named($declaration->routeName, $declaration->operation);
            $this->assertEquals($declaration, $list);
            $this->assertSame([$operation, null, null, null, [], []], [$list->operation, $list->neighbors, $list->report, $list->search, $list->orders, $list->views]);
            $this->assertSame([['from', 'until', 'datePreset', $label, true, true, []]], array_map(static fn (ListFilter $filter): array => [...$filter->fields(), $filter->label, $filter->shown, $filter->lastDayIncluded, $filter->shownWith], $list->filters));
        }
    }

    public function test_an_address_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->signInHolding(self::TREASURER);

        $this->get('/admin/billing/runs?from=2030-01-01&to=2030-01-31')->assertStatus(303)->assertRedirect('http://localhost/admin/billing/runs?from=2030-01-01');
        $this->get('/admin/billing/renewals?until=notADay&bogus=1')->assertStatus(303)->assertRedirect('http://localhost/admin/billing/renewals');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/billingRuns'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/upcomingRenewals'));
    }

    public function test_the_billing_runs_are_refused_in_the_apis_words_and_absent_from_the_menu_without_the_permission(): void
    {
        $this->signInHolding(['money.invoice.view']);
        $this->api->respond('GET', '/api/v1/billingRuns', 403, A::refusal('permissionMissing', 'You may not view billing. Ask for a role that holds the permission.', permission: 'money.billingRun.view'));

        $page = $this->get('/admin/billing/runs');

        $page->assertSee('You may not view billing. Ask for a role that holds the permission.');
        self::assertMenuDisables($page, 'Billing');
    }

    public function test_the_upcoming_renewals_open_on_this_month_and_lead_to_each_payer(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/upcomingRenewals', 200, ['items' => [B::upcomingRenewal(), B::upcomingRenewal(['payer' => null])], 'nextCursor' => null, 'previousCursor' => null]);

        $page = $this->get('/admin/billing/renewals');

        self::assertAdminPage($page);
        $this->assertSame(['datePreset' => 'thisMonth', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/upcomingRenewals')[0]['query']);
        $page->assertSeeInOrder(['Day', 'Payer', 'What falls due', 'Amount', 'The payer', 'Sample Plan dues', 'Membership dues', '$50.00', '$50.00', 'Not shown to you']);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('payer').'#billing"', false)->assertSee('A renewal on hold is not listed here.');
        $page->assertSee('<p class="text-secondary" data-testid="daysShown">Showing what falls due from 1 Jan 2030 to 31 Jan 2030.</p>', false);
        $this->assertMatchesRegularExpression('#data-testid="pill-from".*?<summary class="btn mh-btn--soft mh-pill">Due<#s', (string) $page->getContent(), 'Due is shown, not set.');
        $page->assertDontSee('data-testid="renewalFilters"', false)->assertDontSee('data-testid="pager"', false);
    }

    public function test_no_renewal_coming_on_the_days_set_says_so_and_draws_the_days_as_a_pill(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/upcomingRenewals', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);

        $page = $this->get('/admin/billing/renewals?from=2030-01-01&until=2030-01-31');

        $this->assertSame(['from' => '2030-01-01', 'until' => '2030-01-31', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/upcomingRenewals')[0]['query']);
        $page->assertSee('Nothing falls due from 1 Jan 2030 to 31 Jan 2030.')->assertSee('>Due: Jan 1 – Jan 31<', false);
        $page->assertDontSee('data-testid="daysShown"', false)->assertSee('href="http://localhost/admin/billing/renewals" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', false);
    }

    public function test_a_payers_billing_page_shows_each_thing_and_offers_the_acts_of_a_membership(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer([B::billedThing(), B::billedThing(['type' => 'itemTerm', 'forId' => A::id('holding'), 'words' => 'Sample Cubby', 'renewsByInvoice' => true])], ['termRefunded']);

        $page = $this->get('/admin/people/'.A::id('payer'));

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['data-testid="sectionLinks"', 'href="#billing"', 'data-testid="sectionBilling"', 'data-testid="balance"'], false);
        $page->assertSeeInOrder(['Sample Plan dues', 'Renewal is on hold: the last term was refunded.', 'Saved payment method', 'Bill by invoice', 'Resume renewal', 'Sample Cubby', 'Invoice, paid by hand']);
        $page->assertSee('action="http://localhost/admin/people/'.A::id('payer').'/billing/memberships/'.A::id('membership').'/by-invoice"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/memberships/'.A::id('membership')), 'Only the membership is read for its hold.');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="billByInvoice"'), 'The service offers no act of a membership.');
    }

    public function test_a_payers_billing_page_has_back_to_the_list_of_people_as_its_one_way_back(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptPayer([B::billedThing()], []);

        $html = (string) $this->get('/admin/people/'.A::id('payer'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<nav class="mh-steps[^"]*" aria-label="Back to the list" data-testid="stepping">\s*<span class="btn-group btn-group-sm" role="group">\s*<a class="btn btn-outline-primary" href="http://localhost/admin/people" title="Back to the list" data-testid="back">#', $html);
        $this->assertStringNotContainsString('mh-page-header__back', $html);
    }

    public function test_a_payers_billing_page_draws_its_acts_disabled_for_a_person_who_may_not_run_billing(): void
    {
        $this->signInHolding(['money.billingRun.view', 'money.account.view', 'members.person.view', 'members.personPhoto.view', 'members.membership.view', 'members.freeMonthGrant.view']);
        $this->scriptPayer([B::billedThing(['renewsByInvoice' => true])], ['termVoided']);

        $page = $this->get('/admin/people/'.A::id('payer'));

        $page->assertSee('Renewal is on hold: the last term was voided.')->assertSee('Invoice, paid by hand');
        self::assertControlDisabled($page, 'chargeSavedPaymentMethod');
        self::assertControlDisabled($page, 'resumeRenewal');
        $page->assertDontSee('/billing/memberships/'.A::id('membership').'/by-saved-method', false)->assertDontSee('/billing/memberships/'.A::id('membership').'/resume', false);
        $this->assertControlsDisabledNotLeftOut('/admin/people/'.A::id('payer'), [PermissionKey::MoneyBillingRunView, PermissionKey::MoneyAccountView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView], function (): void {
            $this->answerOtherSections(A::id('payer'));
            $this->scriptPayer([B::billedThing(['renewsByInvoice' => true])], ['termVoided']);
        }, ['merge', 'giveItem', 'recordPaper', 'changeSignIn', 'endAllSignIns', 'grantCertification', 'assignAccessCard', 'scansLink', 'changesToPerson', 'changesByPerson', 'recordViolation', 'discard', 'discardItem']);
    }

    public function test_a_payers_billing_page_reads_no_membership_for_a_person_who_may_not_read_memberships(): void
    {
        $this->signInHolding(['money.billingRun.view', 'money.account.view', 'members.person.view', 'members.personPhoto.view']);
        $this->scriptPayer([B::billedThing()], ['termRefunded']);

        $page = $this->get('/admin/people/'.A::id('payer'))->assertOk();

        $this->assertCount(0, $this->api->callsTo('GET', '/api/v1/memberships/'.A::id('membership')), 'The page asks for nothing it would be refused.');
        $page->assertSee('Sample Plan dues')->assertDontSee('Renewal is on hold');
    }

    public function test_a_membership_is_billed_by_invoice_and_charged_to_the_saved_method_again(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/memberships/'.A::id('membership').'/renewalByInvoice';
        $this->api->respond('PUT', $path, 200, B::membership());
        $this->api->respond('DELETE', $path, 200, B::membership());
        $base = '/admin/people/'.A::id('payer').'/billing/memberships/'.A::id('membership');

        $this->post($base.'/by-invoice', ['etag' => '"rTestTag"'])->assertRedirect('http://localhost/admin/people/'.A::id('payer').'#billing');
        $this->assertNull(session('admin.done'));
        $this->post($base.'/by-saved-method', ['etag' => '"rTestTag"'])->assertRedirect('http://localhost/admin/people/'.A::id('payer').'#billing');
        $this->assertNull(session('admin.done'));
        $this->assertCount(1, $this->api->callsTo('PUT', $path));
        $this->assertCount(1, $this->api->callsTo('DELETE', $path));
    }

    public function test_billing_by_invoice_refused_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('PUT', '/api/v1/memberships/'.A::id('membership').'/renewalByInvoice', 403, A::refusal('permissionMissing', 'You may not run billing. Ask for a role that holds the permission.', permission: 'money.membershipRenewal.edit'));
        $this->scriptPayer([B::billedThing()], []);

        $this->assertBackWithRefusal($this->post('/admin/people/'.A::id('payer').'/billing/memberships/'.A::id('membership').'/by-invoice', ['etag' => '"rTestTag"']),
            '/admin/people/'.A::id('payer').'#billing', 'You may not run billing. Ask for a role that holds the permission.');
    }

    public function test_a_held_renewal_is_resumed_through_a_reauthentication(): void
    {
        $this->signInHolding(self::TREASURER);
        $from = '/admin/people/'.A::id('payer');
        $action = $from.'/billing/memberships/'.A::id('membership').'/resume';

        $again = $this->sendThroughReauthentication('DELETE', '/api/v1/memberships/'.A::id('membership').'/renewalHold', 200, B::membership(), $from, 'POST', $action, ['etag' => '"rTestTag"'], 'clearRenewalHold', ['membershipId' => A::id('membership')]);

        $again->assertRedirect('http://localhost'.$from.'#billing');
        $this->assertNull(session('admin.done'));
    }

    /**
     * Script the payer's person, account and membership reads, and their five lists empty.
     *
     * @param  list<array<string, mixed>>  $things  What is billed to them.
     * @param  list<string>  $holds  Why the membership's renewal is on hold.
     */
    private function scriptPayer(array $things, array $holds): void
    {
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer').'/account', 200, IncludedPages::fold(['etag' => '"rfd0ef6c61dc1ca24f9f70087c68828a4"', ...M::account(), 'things' => $things], ['things']));
        $this->api->fallback('GET', '/api/v1/memberships/'.A::id('membership'), 200, B::membership($holds));
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer').'/requirements', 200, RequirementAnswers::read(A::id('payer'), [], []));
        foreach (B::payerLists() as $list) {
            $this->api->fallback('GET', $list, 200, A::list([]));
        }
    }
}
