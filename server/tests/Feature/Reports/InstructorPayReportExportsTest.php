<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ExportPath;
use App\Models\Reports\Export;
use App\Services\Memberships\MembershipDays;
use PHPUnit\Framework\Attributes\Group;

/**
 * The reports on instructor pay as the engine exports them (docs/design.md INS-8, REP-3, REP-7): each is
 * run by a caller who reads instructor pay and may export personal data, and its file is given with its
 * columns' headings and recorded as an export. What each report's rows hold is tested with the instructor
 * pay part's own tests.
 *
 * The test takes more than two seconds, so it is in the group `slow`.
 */
final class InstructorPayReportExportsTest extends ReportsTestCase
{
    /** Each report, whether it is run over a period, and the start of its file. */
    private const array REPORTS = [
        'instructorPayOwed' => [false, 'Instructor,Class,"Last meeting",Amount'],
        'instructorActivity' => [true, 'Instructor,Class,Arrangement,Meetings,"Hours scheduled","Hours taught",Registered,"Showed up",Passed,"Fees collected",Earned,Approved,Paid,Owed'],
        'classPay' => [true, 'Class,Course,"Took in",Earned,Left'],
        'instructorPaidInYear' => [true, '"Legal name",Email,Payments,"Total paid"'],
        'instructorPayToCheck' => [false, 'Type,Class,Meeting,Instructor,Since'],
    ];

    #[Group('slow')]
    public function test_each_report_is_exported_with_its_headings_and_recorded(): void
    {
        $this->storage();
        $today = $this->app->make(MembershipDays::class)->today();
        [, $treasurer] = $this->signedIn([Permission::ReportsReportRun, Permission::ReportsPersonalDataExport, Permission::MoneyInstructorPayView, Permission::MembersPersonView]);

        foreach (self::REPORTS as $key => [$overPeriod, $headings]) {
            $runId = (string) $this->callOperation('POST', '/api/v1/reports/'.$key.'/runs', $overPeriod ? ['from' => $today, 'to' => $today] : ['on' => $today], $treasurer)->assertStatus(202)->json('id');
            $file = $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/personalExports', null, $treasurer)->assertStatus(200);
            $this->assertStringContainsString('no-store', (string) $file->headers->get('Cache-Control'), $key);
            $this->assertStringStartsWith($headings, (string) $file->streamedContent(), $key);
            $this->assertSame(1, $this->stored(Export::class)->where('report_run', $runId)->where('path', ExportPath::PersonalDownload->value)->count(), $key);
        }
    }
}
