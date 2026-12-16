<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\BillingSwitch;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\BillingSwitch\ShadowChargeList;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListRegistry;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;

/**
 * The Shadow billing page (docs/design.md MIG-15, MIG-40), with the client faked: the menu's entry in
 * the Billing switch group, each term beside what the source charged with tax as its own amount, the
 * words of each difference, a row with nothing expected or nothing charged yet, the link to the report,
 * and the list's bar (docs/design.md ADM-1): its declaration, Day and Difference shown from the start and
 * sent as the operation takes them, Any difference sent as every difference, a mended address, and a
 * refusal shown above the rows.
 */
final class ShadowBillingScreenTest extends AdminScreenTestCase
{
    /** The list's path on the API. */
    private const string LIST = '/api/v1/shadowCharges';

    /** The page's address. */
    private const string PAGE = '/admin/billing-switch/shadow-billing';

    public function test_the_page_sets_each_term_beside_what_the_source_charged_and_links_to_the_report(): void
    {
        $this->signInHolding(['money.billerSwitch.view', 'reports.report.view', 'reports.reportRun.create', 'reports.reportRun.view', 'money.invoice.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('first', 'Sample Payer', expected: [5000, 350], charged: [5000, 350, 5000])], 'nextRows'));

        $page = $this->get(self::PAGE);

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Shadow billing');
        $this->assertCount(1, $this->api->callsTo('GET', self::LIST));
        $this->assertSame(['datePreset' => 'thisMonth', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query'], 'It opens on this month.');
        $page->assertSeeInOrder(['Day', 'Member', 'Expected', 'Charged at the source', 'Difference']);
        $page->assertSeeInOrder(['Sample Payer', '$53.50', '$50.00 before tax, $3.50 tax', '$53.50', '$50.00 before tax, $3.50 tax', '$50.00 paid', 'Matches']);
        $page->assertSee('href="http://localhost/admin/invoices/'.A::id('firstInvoice').'"', false);
        $page->assertSee('href="http://localhost/admin/reports/shadowBilling" data-testid="openReport">Open report</a>', false);
        $page->assertSee('href="http://localhost/admin/billing-switch/shadow-billing?cursor=nextRows"', false);
        $page->assertDontSee('Wild Apricot');
    }

    public function test_a_caller_who_may_not_run_reports_or_view_invoices_is_drawn_the_report_disabled_and_the_invoice_as_words(): void
    {
        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('first', 'Sample Payer', expected: [5000, 0], charged: [5000, 0, 0])]));

        $page = $this->get(self::PAGE);

        self::assertControlDisabled($page, 'openReport');
        $page->assertDontSee('data-testid="shadowInvoice"', false)->assertSee('Invoice of ')->assertSee('$0.00 paid');
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MoneyBillerSwitchView], function (): void {
            $this->api->respond('GET', self::LIST, 200, A::list([self::row('first', 'Sample Payer', expected: [5000, 0], charged: [5000, 0, 0])]));
        }, ['shadowInvoice']);
    }

    public function test_each_difference_has_its_words(): void
    {
        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([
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
        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('waiting', 'Waiting Payer', expected: [5000, 0], charged: null)]));

        $this->get(self::PAGE)->assertSeeInOrder(['Waiting Payer', '$50.00', 'Not charged yet', 'None yet'])->assertDontSee('Matches');
    }

    public function test_the_screen_registers_its_lists_declaration_with_day_and_difference_from_the_start(): void
    {
        $list = app(ListRegistry::class)->named(ShadowChargeList::ROUTE, ShadowChargeList::OPERATION);

        $this->assertEquals(ShadowChargeList::declaration(), $list);
        $this->assertSame(['listShadowCharges', null, null, null, [], []], [$list->operation, $list->neighbors, $list->report, $list->search, $list->orders, $list->views]);
        $this->assertSame(
            [['from', 'Day', true, true, [], 'datePreset'], ['differences', 'Difference', true, false, [], null]],
            array_map(static fn (ListFilter $filter): array => [$filter->field, $filter->label, $filter->shown, $filter->lastDayIncluded, $filter->shownWith, $filter->preset], $list->filters),
        );
        $this->assertSame(['from', 'until', 'datePreset', 'differences'], $list->filterFields());
        $this->assertSame([
            'amount,tax,day,notCharged,notExpected' => 'Any difference', 'amount' => 'Amount differs', 'tax' => 'Tax differs',
            'day' => 'Charged on another day', 'notCharged' => 'Not charged at the source', 'notExpected' => 'Not expected here',
        ], $list->filters[1]->choices);
    }

    public function test_day_and_difference_are_on_the_bar_from_the_start_not_set(): void
    {
        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $form = self::between($html, '<form method="get" action="http://localhost'.self::PAGE.'"', '</form>');
        foreach (['from' => 'Day', 'differences' => 'Difference'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $form, $label.' is shown, not set.');
        }
        $this->assertStringContainsString('<label class="form-label" for="bar-until">To</label>', $form, 'The last day is included.');
        $this->assertMatchesRegularExpression('#name="differences" value="amount,tax,day,notCharged,notExpected"\s*>\s*<span>Any difference</span>#', $form);
        $this->assertMatchesRegularExpression('#name="differences" value="day"\s*>\s*<span>Charged on another day</span>#', $form);
        foreach (['data-testid="views"', 'data-testid="addFilter"', 'data-testid="clearAll"', 'data-testid="shadowFilters"', 'Export'] as $none) {
            $this->assertStringNotContainsString($none, $html, 'No views, nothing else to add, nothing to clear, no Export, and none of the old filters.');
        }
        $this->assertStringContainsString('<script src="/assets/listBar.js?v=', $html);
    }

    public function test_the_days_and_one_difference_are_asked_of_the_operation_drawn_as_pills_and_kept_on_the_next_page(): void
    {
        $this->travelTo(new \DateTimeImmutable(M::DAY.'T12:00:00Z'));
        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('day', 'Day Payer', expected: [5000, 0], charged: [5000, 0, 5000], differences: ['day'])], 'nextRows'));

        $html = (string) $this->get(self::PAGE.'?from=2030-01-01&until=2030-01-31&differences=day')->assertOk()->getContent();

        $this->assertSame(['from' => '2030-01-01', 'until' => '2030-01-31', 'differences' => 'day', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query']);
        $this->assertStringContainsString('>Day: Jan 1 – Jan 31<', $html);
        $this->assertStringContainsString('>Difference: Charged on another day<', $html);
        $this->assertStringContainsString('href="http://localhost'.self::PAGE.'?from=2030-01-01&amp;until=2030-01-31&amp;differences=day&amp;cursor=nextRows"', $html);
        $this->assertStringContainsString('href="http://localhost'.self::PAGE.'" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $html);
    }

    public function test_any_difference_asks_for_every_difference_with_commas_between(): void
    {
        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([]));

        $html = (string) $this->get(self::PAGE.'?differences=amount,tax,day,notCharged,notExpected')->assertOk()->getContent();

        $this->assertSame(['datePreset' => 'thisMonth', 'differences' => 'amount,tax,day,notCharged,notExpected', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query']);
        $this->assertStringContainsString('>Difference: Any difference<', $html);
        $this->assertStringContainsString('No row fits these filters.', $html);
    }

    public function test_an_address_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->signInHolding(['money.billerSwitch.view']);

        $this->get(self::PAGE.'?from=yesterday&until=2030-02-30&differences=everything&difference=day')->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE);
        $this->get(self::PAGE.'?differences=tax&cursor=')->assertStatus(303)->assertRedirect('http://localhost'.self::PAGE.'?differences=tax');

        $this->assertSame([], $this->api->callsTo('GET', self::LIST));
    }

    public function test_a_refusal_is_shown_above_the_rows_under_the_bar(): void
    {
        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 400, A::refusal('invalidArgument', 'The last day is on or after the first.'));

        $page = $this->get(self::PAGE.'?from=2030-02-01&until=2030-01-01');

        self::assertAdminPage($page, 400);
        $html = (string) $page->getContent();
        $this->assertLessThan(strpos($html, 'The last day is on or after the first.'), strpos($html, 'data-testid="listBar"'), 'The bar stays above, to change the days.');
        $this->assertLessThan(strpos($html, 'The last day is on or after the first.'), strpos($html, 'data-testid="shadowCharges"'));
        $page->assertDontSee('data-testid="shadowRow"', false)->assertDontSee('data-testid="noShadowCharges"', false);
    }

    public function test_the_menu_offers_shadow_billing_only_to_a_caller_who_may_view_the_switch(): void
    {
        $this->signInHolding(['money.invoice.view']);
        $this->api->respond('GET', self::LIST, 403, A::refusal('permissionMissing', 'You may not view the billing switch. Ask for a role that holds the permission.', permission: 'money.billerSwitch.view'));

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
            'etag' => '"r3504fd58dc6ab30ee311548a37556eb3"',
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

    /**
     * The part of a page from one text to the next text after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part begins.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
