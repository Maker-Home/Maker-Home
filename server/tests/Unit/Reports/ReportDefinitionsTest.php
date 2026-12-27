<?php

declare(strict_types=1);

namespace Tests\Unit\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Reports\ReportDefinitions;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Reports\KeptReportResult;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportRowValues;
use App\Support\Reports\ReportsSettings;
use PHPUnit\Framework\TestCase;
use Tests\Support\Reports\SampleReport;

/**
 * The catalogue of reports checks each definition as it is first read, a kept result reads back as written,
 * and the part's settings refuse what they must (REP-1, REP-7).
 */
final class ReportDefinitionsTest extends TestCase
{
    public function test_definitions_are_given_by_key_in_the_order_of_their_keys(): void
    {
        $definitions = new ReportDefinitions;
        $definitions->add(static fn (): SampleReport => self::sample('zeta'));
        $definitions->add(static fn (): SampleReport => self::sample('alpha'));

        $this->assertSame(['alpha', 'zeta'], array_keys($definitions->all()));
        $this->assertNull($definitions->find('missing'));
    }

    public function test_two_reports_of_one_key_are_refused(): void
    {
        $definitions = new ReportDefinitions;
        $definitions->add(static fn (): SampleReport => self::sample('twice'));
        $definitions->add(static fn (): SampleReport => self::sample('twice'));

        $this->expectException(\LogicException::class);
        $definitions->all();
    }

    public function test_a_report_that_shows_a_persons_field_and_says_it_holds_no_personal_data_is_refused(): void
    {
        $definitions = new ReportDefinitions;
        $definitions->add(static fn (): SampleReport => new SampleReport('hiding', ReportPeriodType::Day, false, Permission::MembersPersonListView, static fn (): array => [], saysPersonal: false));

        $this->expectException(\LogicException::class);
        $definitions->all();
    }

    public function test_a_report_of_more_columns_than_a_definition_has_is_refused(): void
    {
        $definitions = new ReportDefinitions;
        $definitions->add(static fn (): SampleReport => new SampleReport('wide', ReportPeriodType::Day, false, Permission::MembersPersonListView, static fn (): array => [], moreColumns: ReportDefinition::MOST_PARTS - 4));
        $this->assertSame(['wide'], array_keys($definitions->all()));

        $definitions->add(static fn (): SampleReport => new SampleReport('wider', ReportPeriodType::Day, false, Permission::MembersPersonListView, static fn (): array => [], moreColumns: ReportDefinition::MOST_PARTS - 3));
        $this->expectException(\LogicException::class);
        $definitions->all();
    }

    public function test_a_column_added_up_holds_whole_numbers(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ReportColumn('name', 'Name', ReportColumnType::Text, totaled: true);
    }

    public function test_a_column_of_money_may_be_totaled(): void
    {
        $this->assertTrue((new ReportColumn('amount', 'Amount', ReportColumnType::Money, totaled: true))->totaled);
    }

    public function test_a_report_that_filters_on_a_persons_field_and_says_it_holds_no_personal_data_is_refused(): void
    {
        $definitions = new ReportDefinitions;
        $definitions->add(static fn (): SampleReport => new SampleReport('filtering', ReportPeriodType::Day, false, Permission::MembersPersonListView, static fn (): array => [], personal: false, colourFilters: VisibilityClass::Account));

        $this->expectException(\LogicException::class);
        $definitions->all();
    }

    public function test_a_kept_result_reads_back_as_it_was_written(): void
    {
        $person = PublicId::fromBytes(str_repeat("\x01", 16));
        $result = new KeptReportResult(
            [new ReportRowValues($person, ['name' => 'A', 'count' => 2, 'kept' => true, 'amount' => new Money(-250, 'EUR')]), new ReportRowValues(null, ['count' => null])],
            true,
            [],
            ['amount' => [new Money(1200, 'USD'), new Money(-250, 'EUR')]],
            ['amount' => []],
        );

        $read = KeptReportResult::fromStored(json_decode((string) json_encode($result->toStored()), true));

        $this->assertEquals($result, $read);
    }

    public function test_the_settings_refuse_a_run_kept_for_no_time_and_no_rows(): void
    {
        $checks = ReportsSettings::checks();

        $this->assertNotNull($checks[ReportsSettings::RUN_KEEP_HOURS](0));
        $this->assertNull($checks[ReportsSettings::RUN_KEEP_HOURS](24));
        $this->assertNotNull($checks[ReportsSettings::ROW_LIMIT](0));
        $this->assertNull($checks[ReportsSettings::ROW_LIMIT](500));
    }

    public function test_the_row_limit_is_held_to_what_one_read_of_a_run_can_carry(): void
    {
        $checks = ReportsSettings::checks();

        $this->assertNull($checks[ReportsSettings::ROW_LIMIT](10_000));
        $this->assertNotNull($checks[ReportsSettings::ROW_LIMIT](10_001));
        $this->assertNotNull($checks[ReportsSettings::ROW_LIMIT](100_000));
    }

    /**
     * A sample report under a key.
     *
     * @param  string  $key  Its key.
     */
    private static function sample(string $key): SampleReport
    {
        return new SampleReport($key, ReportPeriodType::Day, false, Permission::MembersPersonListView, static fn (): array => []);
    }
}
