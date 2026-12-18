<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;

/**
 * A range of days with presets on the list's bar (docs/design.md ADM-1), with the client faked: its panel
 * of modes, Today, Yesterday, Last with a number and a unit, the three groups of periods, Quarter and
 * Custom range, each read back from the address with the days a mode covers today beside it; a count's
 * pill and days; the reader making the one preset, or a quarter's days, from what a form with script off
 * sends; a preset sent alone and a custom range sent as its days alone, with script off too; the pill's
 * words, a quarter's by its name; Apply and Clear all; the invoices, the access record and the audit trail calling
 * the server with their preset; a saved view, Export and stepping from an invoice keeping the preset; and
 * the server's refusal drawn under the bar. Today is a fixed day, so a day of this year is written
 * without its year.
 */
final class ListBarPresetsTest extends AdminScreenTestCase
{
    /** Who works with invoices, and runs their report. */
    private const array TREASURER = ['money.invoice.view', 'money.invoice.view', 'money.account.view', 'reports.report.view', 'reports.reportRun.create', 'reports.reportRun.view'];

    /** The list of invoices. */
    private const string INVOICES = '/admin/invoices';

    /** The operation's path. */
    private const string LIST = '/api/v1/invoices';

    /** The day the tests run on, in the organization's time zone. */
    private const string TODAY = '2030-03-15';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable(self::TODAY.'T12:00:00Z'));
    }

    public function test_the_panel_offers_each_preset_and_a_custom_range_and_reads_the_preset_back_from_the_address(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([]));

        $html = (string) $this->get(self::INVOICES.'?raisedPreset=last30Days')->assertOk()->getContent();

        $this->assertSame(['raisedPreset' => 'last30Days', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query'], 'The preset alone is asked.');
        $pill = self::between($html, 'data-testid="pill-raisedFrom"', '</details>');
        $this->assertStringContainsString('>Created: Last 30 days<', $pill);
        preg_match_all('#name="raisedPreset" value="([A-Za-z0-9]*)"[^>]*>\s*<span>([^<]+)</span>#', $pill, $modes);
        $this->assertSame(['today', 'yesterday', 'last', 'weekToDate', 'monthToDate', 'quarterToDate', 'yearToDate', 'thisWeek', 'thisMonth', 'thisQuarter', 'thisYear', 'lastWeek', 'lastMonth', 'lastQuarter', 'lastYear', 'quarter', ''], $modes[1]);
        $this->assertSame(['Today', 'Yesterday', 'Last', 'Week', 'Month', 'Quarter', 'Year', 'This week', 'This month', 'This quarter', 'This year', 'Last week', 'Last month', 'Last quarter', 'Last year', 'Quarter', 'Custom range'], $modes[2]);
        $this->assertMatchesRegularExpression('#value="last" data-mh-range-last data-days="Feb 14 – Mar 15"\s+checked#', $pill, 'A count the address holds chooses Last.');
        $this->assertStringContainsString('name="raisedPresetCount" value="30"', $pill);
        $this->assertMatchesRegularExpression('#<option value="Days"\s+selected>Days</option>#', $pill);
        foreach (['Period to date', 'This period', 'Previous period'] as $heading) {
            $this->assertStringContainsString('<legend class="mh-bar__mode-heading">'.$heading.'</legend>', $pill);
        }
        $this->assertStringContainsString('data-days="Mar 15" data-name="Today"', $pill, 'Today is one day.');
        $this->assertStringContainsString('data-days="Mar 10 – Mar 15" data-name="Week to date"', $pill, 'A week runs from Sunday.');
        $this->assertStringContainsString('data-days="Jan 1 – Mar 31" data-name="This quarter"', $pill);
        $this->assertStringContainsString('data-days="Feb 1 – Feb 28" data-name="Last month"', $pill, 'Last month is the calendar month before.');
        $this->assertStringContainsString('data-days="Oct 1, 2029 – Dec 31, 2029" data-name="Last quarter"', $pill);
        preg_match_all('#<option value="(\d{4}Q\d)"[^>]*>([^<]+)</option>#', $pill, $quarters);
        $this->assertSame(['Q4 2029', 'Q3 2029', 'Q2 2029', 'Q1 2029'], $quarters[2], 'Quarter offers the last four whole quarters by name.');
        $this->assertMatchesRegularExpression('#data-testid="rangeDays"\s*>Feb 14 – Mar 15<#', $pill, 'The line says the days the chosen mode covers today.');
        $this->assertStringContainsString('name="raisedFrom" value=""', $pill, 'Both day fields are drawn, for a person with script off.');
        $this->assertStringContainsString('name="raisedBefore" value=""', $pill);
        $this->assertStringContainsString('href="http://localhost'.self::INVOICES.'" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $html, 'Clear all clears the preset.');
    }

    public function test_a_range_not_set_is_an_empty_custom_range(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([]));

        $html = (string) $this->get(self::INVOICES)->assertOk()->getContent();

        $pill = self::between($html, 'data-testid="pill-raisedFrom"', '</details>');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft mh-pill">Created<', $pill, 'Unset, it reads its label alone.');
        $this->assertMatchesRegularExpression('#value="" data-mh-range-custom\s+checked#', $pill);
        $this->assertMatchesRegularExpression('#data-testid="rangeDays"\s+hidden\s*>#', $pill);
    }

    public function test_with_script_off_a_preset_is_sent_alone_and_a_custom_range_as_its_days_alone(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([]));

        $this->get(self::INVOICES.'?raisedFrom=2030-01-01&raisedBefore=2030-02-01&raisedPreset=lastMonth')
            ->assertStatus(303)->assertRedirect('http://localhost'.self::INVOICES.'?raisedPreset=lastMonth');
        $this->get(self::INVOICES.'?raisedFrom=2030-01-01&raisedBefore=2030-02-01&raisedPreset=')
            ->assertStatus(303)->assertRedirect('http://localhost'.self::INVOICES.'?raisedFrom=2030-01-01&raisedBefore=2030-02-01');
        $this->assertCount(0, $this->api->callsTo('GET', self::LIST), 'Nothing is asked of an address to mend.');

        $html = (string) $this->get(self::INVOICES.'?raisedFrom=2030-01-01&raisedBefore=2030-02-01')->assertOk()->getContent();

        $this->assertSame(['raisedFrom' => '2030-01-01T00:00:00Z', 'raisedBefore' => '2030-02-01T00:00:00Z', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query'], 'A custom range sends its days alone.');
        $pill = self::between($html, 'data-testid="pill-raisedFrom"', '</details>');
        $this->assertStringContainsString('>Created: Jan 1 – Jan 31<', $pill, 'A range that ends before a day says the day before it.');
        $this->assertMatchesRegularExpression('#value="" data-mh-range-custom\s+checked#', $pill);
        $this->assertStringContainsString('<label class="form-label" for="bar-raisedBefore">Before</label>', $pill);
    }

    public function test_a_count_says_its_number_and_unit_and_covers_its_days(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([]));

        $html = (string) $this->get(self::INVOICES.'?raisedPreset=last2Weeks')->assertOk()->getContent();

        $this->assertSame(['raisedPreset' => 'last2Weeks', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query']);
        $pill = self::between($html, 'data-testid="pill-raisedFrom"', '</details>');
        $this->assertStringContainsString('>Created: Last 2 weeks<', $pill);
        $this->assertStringContainsString('name="raisedPresetCount" value="2"', $pill);
        $this->assertMatchesRegularExpression('#<option value="Weeks"\s+selected>Weeks</option>#', $pill);
        $this->assertMatchesRegularExpression('#data-testid="rangeDays"\s*>Mar 2 – Mar 15<#', $pill);
    }

    public function test_with_script_off_the_reader_makes_the_one_preset_from_last_and_the_days_from_a_quarter(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([]));

        $this->get(self::INVOICES.'?raisedPreset=last&raisedPresetCount=6&raisedPresetUnit=Months&raisedPresetQuarter=2029Q4&raisedFrom=&raisedBefore=')
            ->assertStatus(303)->assertRedirect('http://localhost'.self::INVOICES.'?raisedPreset=last6Months');
        $this->get(self::INVOICES.'?raisedPreset=quarter&raisedPresetCount=30&raisedPresetUnit=Days&raisedPresetQuarter=2029Q3&raisedFrom=&raisedBefore=')
            ->assertStatus(303)->assertRedirect('http://localhost'.self::INVOICES.'?raisedFrom=2029-07-01&raisedBefore=2029-10-01');
        $this->get(self::INVOICES.'?raisedPreset=last&raisedPresetCount=0&raisedPresetUnit=Days')
            ->assertStatus(303)->assertRedirect('http://localhost'.self::INVOICES);
    }

    public function test_a_quarter_chosen_is_sent_as_its_days_and_the_pill_names_it(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([]));

        $html = (string) $this->get(self::INVOICES.'?raisedFrom=2029-07-01&raisedBefore=2029-10-01')->assertOk()->getContent();

        $this->assertSame(['raisedFrom' => '2029-07-01T00:00:00Z', 'raisedBefore' => '2029-10-01T00:00:00Z', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query']);
        $pill = self::between($html, 'data-testid="pill-raisedFrom"', '</details>');
        $this->assertStringContainsString('>Created: Q3 2029<', $pill);
        $this->assertMatchesRegularExpression('#value="quarter" data-mh-range-quarter data-mh-range-helper\s+checked#', $pill, 'Quarter is chosen, with its quarter.');
        $this->assertMatchesRegularExpression('#<option value="2029Q3" data-from="2029-07-01" data-until="2029-10-01" data-days="Jul 1, 2029 – Sep 30, 2029"\s+selected>Q3 2029</option>#', $pill);
        $this->assertMatchesRegularExpression('#data-testid="rangeDays"\s*>Jul 1, 2029 – Sep 30, 2029<#', $pill);
    }

    public function test_the_pill_says_one_bound_alone_and_a_day_of_another_year_with_its_year(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([]));

        $from = (string) $this->get(self::INVOICES.'?raisedFrom=2029-12-01')->assertOk()->getContent();
        $until = (string) $this->get(self::INVOICES.'?raisedBefore=2030-03-02')->assertOk()->getContent();

        $this->assertStringContainsString('>Created: from Dec 1, 2029<', $from);
        $this->assertStringContainsString('>Created: until Mar 1<', $until);
    }

    public function test_the_form_holds_the_modes_so_apply_sends_the_one_chosen(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([]));

        $html = (string) $this->get(self::INVOICES)->assertOk()->getContent();

        $form = self::between($html, '<form method="get" action="http://localhost'.self::INVOICES.'"', '</form>');
        $this->assertSame(17, substr_count($form, 'name="raisedPreset"'), 'Every mode belongs to the bar\'s one form, sent by its Apply.');
        $this->assertStringContainsString('data-testid="apply"', $form);
        $this->assertStringContainsString('<script src="/assets/listBar.js?v=', $html, 'With script, the fields of the mode not chosen are disabled.');
    }

    public function test_the_access_record_and_the_audit_trail_call_the_server_with_their_preset(): void
    {
        $this->signInHolding(['access.accessRecord.view', 'access.toolSession.view', 'system.auditEntry.view']);
        $this->api->respond('GET', '/api/v1/accessRecords', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('GET', '/api/v1/auditEntries', 200, [...A::list([]), 'recordsNotFollowed' => 0]);

        $access = (string) $this->get('/admin/access-records?checkedAtPreset=yesterday')->assertOk()->getContent();
        $audit = (string) $this->get('/admin/audit?datePreset=thisMonth')->assertOk()->getContent();

        $this->assertSame(['checkedAtPreset' => 'yesterday', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/accessRecords')[0]['query']);
        $this->assertSame(['datePreset' => 'thisMonth', 'actorOrigin' => 'request,commandLine', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/auditEntries')[0]['query']);
        $this->assertStringContainsString('>When: Yesterday<', $access);
        $this->assertStringContainsString('>When: This month<', $audit);
    }

    public function test_a_saved_view_keeps_the_preset_as_the_preset(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine', ['raisedPreset' => 'last7Days'])]));

        $html = (string) $this->get(self::INVOICES)->assertOk()->getContent();
        $this->assertStringContainsString('href="http://localhost'.self::INVOICES.'?raisedPreset=last7Days&amp;view='.A::id('mine').'"', $html, 'The view opens on the preset.');
        $open = (string) $this->get(self::INVOICES.'?raisedPreset=last7Days')->assertOk()->getContent();
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: This week<', $open);

        $this->api->respond('POST', '/api/v1/savedViews', 201, self::savedView('made', ['raisedPreset' => 'last7Days']));
        $this->post('/admin/list-views', ['name' => 'This week', 'shared' => '1', 'from' => self::INVOICES.'?raisedPreset=last7Days', 'idempotencyKey' => str_repeat('p', 20)])->assertRedirect();

        $this->assertSame(['reportKey' => 'invoiceList', 'name' => 'This week', 'shared' => true, 'parameters' => ['raisedPreset' => 'last7Days']], $this->api->callsTo('POST', '/api/v1/savedViews')[0]['body']);
    }

    public function test_stepping_from_an_invoice_carries_the_preset(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors', 200, [
            'etag' => '"r5e3a163a961535d1bce369dbf44b351d"',
            'previous' => null, 'next' => ['id' => A::id('after'), 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'I-AFTER'], 'place' => 1, 'totalSize' => 2, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $from = self::INVOICES.'?raisedPreset=thisMonth';

        $html = (string) $this->get('/admin/invoices/'.A::id('invoice').'?from='.rawurlencode($from))->assertOk()->getContent();

        $this->assertSame(['raisedPreset' => 'thisMonth'], $this->api->callsTo('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors')[0]['query']);
        $this->assertStringContainsString('href="http://localhost/admin/invoices/'.A::id('after').'?from='.rawurlencode($from).'" rel="next"', $html);
    }

    public function test_the_servers_refusal_of_a_preset_is_drawn_under_the_bar(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::LIST, 400, A::refusal('invalidArgument', 'Send a preset or its days, not both.'));

        $page = $this->get(self::INVOICES.'?raisedPreset=today');

        self::assertAdminPage($page, 400);
        $html = (string) $page->getContent();
        $this->assertLessThan(strpos($html, 'Send a preset or its days, not both.'), strpos($html, 'data-testid="listBar"'), 'The bar stays above, to change the days.');
    }

    /**
     * A saved view of the invoices' report, as `listSavedViews` answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, string>  $parameters  Its parameters.
     * @return array<string, mixed>
     */
    private static function savedView(string $word, array $parameters): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r6db6992eb0b2adc66319e4e08236113d"', 'reportKey' => 'invoiceList', 'name' => 'This week', 'groupBy' => null, 'parameters' => $parameters,
            'sort' => null, 'shared' => true, 'madeBy' => null, 'yours' => ['mayChange' => true, 'mayRemove' => true], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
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
