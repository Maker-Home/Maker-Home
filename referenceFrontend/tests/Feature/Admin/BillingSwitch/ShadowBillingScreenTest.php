<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\BillingSwitch;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;

/**
 * The Shadow billing page (docs/design.md MIG-15, MIG-40), with the client faked: the menu's entry in
 * the Billing switch group, each term beside what the source charged with tax as its own amount, the
 * words of each difference, a row with nothing expected or nothing charged yet, each filter as the
 * operation takes it, the link to the report, and a refusal drawn in place of the list.
 */
final class ShadowBillingScreenTest extends AdminScreenTestCase
{
    /** The list's path on the API. */
    private const string LIST = '/api/v1/shadowCharges';

    /** The page's address. */
    private const string PAGE = '/admin/billingSwitch/shadowBilling';

    public function test_the_page_sets_each_term_beside_what_the_source_charged_and_links_to_the_report(): void
    {
        $this->signInHolding(['money.switch.view', 'reports.report.run', 'money.invoice.view']);
        $this->api->answer('GET', self::LIST, 200, A::list([self::row('first', 'Sample Payer', expected: [5000, 350], charged: [5000, 350, 5000])], 'nextRows'));

        $page = $this->get(self::PAGE);

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Shadow billing');
        $this->assertCount(1, $this->api->callsTo('GET', self::LIST));
        $this->assertSame([], $this->api->callsTo('GET', self::LIST)[0]['query']);
        $page->assertSeeInOrder(['Day', 'Member', 'Expected', 'Charged at the source', 'Difference']);
        $page->assertSeeInOrder(['Sample Payer', '$53.50', '$50.00 before tax, $3.50 tax', '$53.50', '$50.00 before tax, $3.50 tax', '$50.00 paid', 'Matches']);
        $page->assertSee('href="http://localhost/admin/invoices/'.A::id('firstInvoice').'"', false);
        $page->assertSee('href="http://localhost/admin/reports/shadowBilling" data-testid="openReport">Open report</a>', false);
        $page->assertSee('href="http://localhost/admin/billingSwitch/shadowBilling?cursor=nextRows"', false);
        $page->assertDontSee('Wild Apricot');
    }

    public function test_a_caller_who_may_not_run_reports_or_view_invoices_is_drawn_the_report_disabled_and_the_invoice_as_words(): void
    {
        $this->signInHolding(['money.switch.view']);
        $this->api->answer('GET', self::LIST, 200, A::list([self::row('first', 'Sample Payer', expected: [5000, 0], charged: [5000, 0, 0])]));

        $page = $this->get(self::PAGE);

        self::assertControlDisabled($page, 'openReport');
        $page->assertDontSee('data-testid="shadowInvoice"', false)->assertSee('Invoice of ')->assertSee('$0.00 paid');
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MoneySwitchView], function (): void {
            $this->api->answer('GET', self::LIST, 200, A::list([self::row('first', 'Sample Payer', expected: [5000, 0], charged: [5000, 0, 0])]));
        }, ['shadowInvoice']);
    }

    public function test_each_difference_has_its_words(): void
    {
        $this->signInHolding(['money.switch.view']);
        $this->api->answer('GET', self::LIST, 200, A::list([
            self::row('amount', 'Amount Payer', expected: [5000, 0], charged: [4500, 0, 4500], differences: ['amount']),
            self::row('tax', 'Tax Payer', expected: [5000, 0], charged: [5000, 350, 5350], differences: ['tax']),
            self::row('day', 'Day Payer', expected: [5000, 0], charged: [5000, 0, 5000], differences: ['day']),
            self::row('missing', 'Missing Payer', expected: [5000, 0], charged: null, differences: ['notCharged']),
            self::row('extra', 'Extra Payer', expected: null, charged: [5000, 0, 5000], differences: ['notExpected']),
        ]));

        $page = $this->get(self::PAGE);

        $page->assertSeeInOrder([
            'Amount Payer', 'Amount differs',
            'Tax Payer', 'Tax differs',
            'Day Payer', 'Charged on another day',
            'Missing Payer', 'Not charged yet', 'Not charged at the source',
            'Extra Payer', 'Nothing expected', 'Not expected here',
        ]);
    }

    public function test_a_row_the_source_has_not_charged_yet_says_so_and_names_no_difference(): void
    {
        $this->signInHolding(['money.switch.view']);
        $this->api->answer('GET', self::LIST, 200, A::list([self::row('waiting', 'Waiting Payer', expected: [5000, 0], charged: null)]));

        $this->get(self::PAGE)->assertSeeInOrder(['Waiting Payer', '$50.00', 'Not charged yet', 'None yet'])->assertDontSee('Matches');
    }

    public function test_the_days_and_one_difference_are_asked_of_the_operation_and_kept_on_the_next_page(): void
    {
        $this->signInHolding(['money.switch.view']);
        $this->api->answer('GET', self::LIST, 200, A::list([self::row('day', 'Day Payer', expected: [5000, 0], charged: [5000, 0, 5000], differences: ['day'])], 'nextRows'));

        $page = $this->get(self::PAGE.'?from=2030-01-01&until=2030-01-31&difference=day');

        $this->assertSame(['from' => '2030-01-01', 'until' => '2030-01-31', 'differences' => 'day'], $this->api->callsTo('GET', self::LIST)[0]['query']);
        $page->assertSee('<option value="day" selected>Charged on another day</option>', false);
        $page->assertSee('value="2030-01-01"', false)->assertSee('value="2030-01-31"', false)->assertSee('3 on');
        $page->assertSee('href="http://localhost/admin/billingSwitch/shadowBilling?from=2030-01-01&amp;until=2030-01-31&amp;difference=day&amp;cursor=nextRows"', false);
    }

    public function test_any_difference_asks_for_every_difference(): void
    {
        $this->signInHolding(['money.switch.view']);
        $this->api->answer('GET', self::LIST, 200, A::list([]));

        $page = $this->get(self::PAGE.'?difference=any');

        $this->assertSame(['differences' => 'amount,tax,day,notCharged,notExpected'], $this->api->callsTo('GET', self::LIST)[0]['query']);
        $page->assertSee('<option value="any" selected>Any difference</option>', false);
        $page->assertSee('No row fits these filters.');
    }

    public function test_a_filter_the_list_does_not_take_is_dropped(): void
    {
        $this->signInHolding(['money.switch.view']);
        $this->api->answer('GET', self::LIST, 200, A::list([]));

        $page = $this->get(self::PAGE.'?from=yesterday&until=2030-02-30&difference=everything');

        $this->assertSame([], $this->api->callsTo('GET', self::LIST)[0]['query']);
        $page->assertSee('Shadow billing has nothing to compare yet.');
    }

    public function test_a_refusal_is_drawn_in_place_of_the_list(): void
    {
        $this->signInHolding(['money.switch.view']);
        $this->api->answer('GET', self::LIST, 400, A::refusal('malformed', 'The last day is on or after the first.'));

        $page = $this->get(self::PAGE.'?from=2030-02-01&until=2030-01-01');

        self::assertAdminPage($page);
        $page->assertSee('The last day is on or after the first.')->assertDontSee('data-testid="shadowRow"', false);
    }

    public function test_the_menu_offers_shadow_billing_only_to_a_caller_who_may_view_the_switch(): void
    {
        $this->signInHolding(['money.invoice.view']);
        $this->api->answer('GET', self::LIST, 403, A::refusal('permissionMissing', 'You may not view the billing switch. Ask for a role that holds the permission.', permission: 'money.switch.view'));

        $page = $this->get(self::PAGE);

        self::assertMenuDisables($page, 'Shadow billing');
        $page->assertSee('You may not view the billing switch. Ask for a role that holds the permission.');
    }

    /**
     * One row of the list.
     *
     * @param  string  $word  Its id's word, and its payer's.
     * @param  string  $name  The payer's name.
     * @param  ?array{int, int}  $expected  What this system would have charged, before tax and tax, in cents; null for nothing expected.
     * @param  ?array{int, int, int}  $charged  What the source charged, before tax, tax and paid, in cents; null for nothing charged yet.
     * @param  list<string>  $differences  How the two differ.
     * @return array<string, mixed>
     */
    private static function row(string $word, string $name, ?array $expected, ?array $charged, array $differences = []): array
    {
        return [
            'id' => $expected === null ? null : A::id($word),
            'onDay' => '2030-01-15',
            'payer' => A::personSummary($word.'Payer', $name),
            'membershipId' => $expected === null ? null : A::id($word.'Membership'),
            'expected' => $expected === null ? null : ['beforeTax' => M::money($expected[0]), 'tax' => M::money($expected[1]), 'total' => M::money($expected[0] + $expected[1])],
            'charged' => $charged === null ? null : [
                'invoiceId' => A::id($word.'Invoice'), 'raisedOn' => '2030-01-15',
                'beforeTax' => M::money($charged[0]), 'tax' => M::money($charged[1]), 'total' => M::money($charged[0] + $charged[1]), 'paid' => M::money($charged[2]),
            ],
            'differences' => $differences,
        ];
    }
}
