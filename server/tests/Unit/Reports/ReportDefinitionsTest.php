<?php

declare(strict_types=1);

namespace Tests\Unit\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodKind;
use App\Services\Reports\ReportDefinitions;
use App\Support\PublicId;
use App\Support\Reports\KeptReportResult;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportRowValues;
use App\Support\Reports\ReportsSettings;
use PHPUnit\Framework\TestCase;
use Tests\Support\Reports\SampleReport;

/**
 * The catalogue of reports checks each definition as it is first read (docs/design.md REP-1, REP-7), a
 * kept result reads back as it was written, and the part's settings refuse what they must.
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
        $definitions->add(static fn (): SampleReport => new SampleReport('hiding', ReportPeriodKind::Day, false, Permission::MembersPersonList, static fn (): array => [], saysPersonal: false));

        $this->expectException(\LogicException::class);
        $definitions->all();
    }

    public function test_a_column_added_up_holds_whole_numbers(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ReportColumn('name', 'Name', ReportColumnType::Text, totaled: true);
    }

    public function test_a_kept_result_reads_back_as_it_was_written(): void
    {
        $person = PublicId::fromBits(str_repeat("\x01", 16));
        $result = new KeptReportResult([new ReportRowValues($person, ['name' => 'A', 'count' => 2, 'kept' => true]), new ReportRowValues(null, ['count' => null])], true, []);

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

    /**
     * A sample report under a key.
     *
     * @param  string  $key  Its key.
     */
    private static function sample(string $key): SampleReport
    {
        return new SampleReport($key, ReportPeriodKind::Day, false, Permission::MembersPersonList, static fn (): array => []);
    }
}
