<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\ApiClient\Area;
use App\ApiClient\Omitted;
use App\ApiClient\Report;
use App\ApiClient\ReportCell;
use App\ApiClient\ReportColumnType;
use App\ApiClient\ReportPeriodType;
use App\ApiClient\ReportRun;
use App\ApiClient\ReportScheduleFrequency;
use App\ApiClient\SavedView;
use App\ApiClient\SavedViewYours;
use App\ApiClient\VisibilityClass;
use App\Http\Controllers\Admin\Reports\ListReports;
use App\Http\Controllers\Admin\Reports\ReportChoices;
use App\Http\Controllers\Admin\Reports\ReportViews;
use App\Http\Controllers\Admin\Reports\ReportWords;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * What the Reports screens show of a report's cells, totals, areas and schedules, and what the run form
 * and the forms of a saved view send (App\Http\Controllers\Admin\Reports).
 */
final class ReportWordsTest extends TestCase
{
    /**
     * A report of the catalogue with the permission and the period given.
     *
     * @param  string  $key  Its key.
     * @param  string  $permission  Its own permission.
     * @param  ReportPeriodType  $period  What it is run for.
     */
    private static function report(string $key, string $permission, ReportPeriodType $period = ReportPeriodType::Day): Report
    {
        return new Report($key, '"r2e6d117375bdbc19954844e34609af38"', $key, '', [], [], [], [], $period, false, $permission, false, false, false, VisibilityClass::Name, null);
    }

    /**
     * A run of a report, done or not, for the days given.
     *
     * @param  string  $from  Its first day.
     * @param  string  $to  Its last day.
     */
    private static function reportRun(string $from, string $to): ReportRun
    {
        return new ReportRun('run', '"r1e4c22be1169d783be162d1b4f5c3bf6"', 'report', 'done', $from, $to, true, 'standing', ['standing' => 'lapsed'], null, new \DateTimeImmutable, null, null);
    }

    public function test_a_cell_is_written_as_its_columns_type_writes_it(): void
    {
        $this->assertSame('—', ReportWords::cell(ReportColumnType::Money, null, null));
        $this->assertSame('Yes', ReportWords::cell(ReportColumnType::Boolean, true, null));
        $this->assertSame('No', ReportWords::cell(ReportColumnType::Boolean, false, null));
        $this->assertSame('1,234,567', ReportWords::cell(ReportColumnType::Integer, 1234567, null));
        $this->assertSame('$12.34', ReportWords::cell(ReportColumnType::Money, 1234, 'USD'));
        $this->assertSame('Sample text', ReportWords::cell(ReportColumnType::Text, 'Sample text', null));
        $this->assertSame('1234', ReportWords::cell('aTypeThisFrontendDoesNotKnow', 1234, null), 'A type a newer server sends is written as it came.');
    }

    public function test_a_money_columns_totals_stand_side_by_side_one_for_each_currency(): void
    {
        $totals = ReportWords::totals([new ReportCell('payments', 12, null), new ReportCell('received', 1000, 'USD'), new ReportCell('received', 500, 'EUR')], ['payments' => ReportColumnType::Integer, 'received' => ReportColumnType::Money]);

        $this->assertSame(['payments' => '12', 'received' => '$10.00, €5.00'], $totals);
    }

    public function test_reports_stand_under_the_area_of_their_permission_in_the_order_of_the_areas(): void
    {
        $areas = ListReports::byArea([self::report('income', 'money.payment.list'), self::report('other', 'notAnArea.thing.view'), self::report('people', 'members.person.list'), self::report('tax', 'money.taxTable.view')]);

        $this->assertSame(['Members', 'Money', 'Other'], array_column($areas, 'heading'));
        $this->assertSame(['income', 'tax'], array_map(static fn (Report $report): string => $report->key, $areas[1]['reports']));
        $this->assertSame(Area::Money, ReportWords::area('money.payment.list'));
        $this->assertNull(ReportWords::area('nothing'));
    }

    public function test_a_schedules_frequency_and_a_runs_days_are_said_in_words(): void
    {
        $this->assertSame('Daily', ReportWords::frequency(ReportScheduleFrequency::Daily));
        $this->assertSame('Monthly', ReportWords::frequency(ReportScheduleFrequency::Monthly));
        $this->assertSame('Every other day', ReportWords::frequency('everyOtherDay'));
        $this->assertSame('On one day', ReportWords::runFor(self::report('people', 'members.person.list'), self::reportRun('one day', 'one day')));
        $this->assertSame('From first to last', ReportWords::runFor(self::report('income', 'money.payment.list', ReportPeriodType::Period), self::reportRun('first', 'last')));
        $this->assertSame('As of when it was run', ReportWords::runFor(self::report('toolCertifiedMembers', 'certifications.certificationHolding.view', 'certifications.certificationHolding.mine.view', ReportPeriodType::Now), self::reportRun('today', 'today')));
    }

    public function test_the_run_form_sends_only_what_was_given(): void
    {
        $sent = ReportChoices::ofForm(Request::create('/', 'POST', ['on' => '', 'from' => 'first', 'to' => 'last', 'groupBy' => '', 'parameters' => ['standing' => '', 'plan' => 'basic', 'nested' => ['no']]]))->toRun();

        $this->assertSame(['from' => 'first', 'to' => 'last', 'parameters' => ['plan' => 'basic']], $sent->toArray());
        $this->assertSame(Omitted::Field, ReportChoices::ofForm(Request::create('/', 'POST', []))->toRun()->comparePrevious, 'An unticked box is not sent, so a report that compares nothing is never sent it.');
        $this->assertTrue(ReportChoices::ofForm(Request::create('/', 'POST', ['comparePrevious' => '1']))->toRun()->comparePrevious);
    }

    public function test_the_form_is_filled_from_a_run_a_view_or_the_address(): void
    {
        $ofDay = ReportChoices::ofRun(self::reportRun('day', 'day'), true);
        $this->assertSame(['day', '', ''], [$ofDay->on, $ofDay->from, $ofDay->to]);
        $ofPeriod = ReportChoices::ofRun(self::reportRun('first', 'last'), false);
        $this->assertSame(['', 'first', 'last', true, 'standing'], [$ofPeriod->on, $ofPeriod->from, $ofPeriod->to, $ofPeriod->comparePrevious, $ofPeriod->groupBy]);
        $this->assertSame(['groupBy' => 'standing', 'parameters' => ['standing' => 'lapsed']], $ofPeriod->query());

        $view = new SavedView('view', '"r7dba091d765de58a3bac1a3d55bc5e64"', 'report', 'Mine', null, ['plan' => 'basic'], null, true, null, new SavedViewYours(true), new \DateTimeImmutable, new \DateTimeImmutable);
        $this->assertSame(['parameters' => ['plan' => 'basic']], ReportChoices::ofView($view)->query());

        $ofQuery = ReportChoices::ofQuery(Request::create('/', 'GET', ['groupBy' => 'plan', 'parameters' => ['standing' => 'lapsed', 'blank' => '']]));
        $this->assertSame(['groupBy' => 'plan', 'parameters' => ['standing' => 'lapsed']], $ofQuery->query());
        $this->assertSame([], (new ReportChoices)->query());
    }

    public function test_a_view_is_found_by_its_id_among_the_views_of_its_report(): void
    {
        $view = new SavedView('mine', '"rf9ed25456fcc673d6076a61dd0902ca7"', 'report', 'Mine', null, [], null, true, null, new SavedViewYours(true), new \DateTimeImmutable, new \DateTimeImmutable);

        $this->assertSame($view, ReportViews::find([$view], 'mine'));
        $this->assertNull(ReportViews::find([$view], 'another'));
    }
}
