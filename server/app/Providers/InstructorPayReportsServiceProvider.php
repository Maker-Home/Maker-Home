<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Reports\ReportDefinition;
use App\Services\InstructorPay\Reports\ClassPayReport;
use App\Services\InstructorPay\Reports\InstructorActivityReport;
use App\Services\InstructorPay\Reports\InstructorPaidInYearReport;
use App\Services\InstructorPay\Reports\InstructorPayOwedReport;
use App\Services\InstructorPay\Reports\InstructorPayToCheckReport;
use App\Services\Reports\ReportDefinitions;
use Illuminate\Support\ServiceProvider;

/**
 * The treasurer's reports on instructor pay (docs/design.md INS-8, REP-1, REP-2, REP-5): the instructor
 * pay part adds to the catalogue of reports what is owed now, each instructor's activity over a period,
 * what each class took in and paid, what each instructor was paid in a year, and what to look at. Each is
 * a definition the report engine runs for any day or period, exports and sends on a schedule, and every
 * figure is worked out from the records on file when it is run.
 */
final class InstructorPayReportsServiceProvider extends ServiceProvider
{
    /**
     * Add the five reports to the catalogue.
     */
    public function boot(): void
    {
        $definitions = $this->app->make(ReportDefinitions::class);
        $definitions->add(fn (): ReportDefinition => $this->app->make(InstructorPayOwedReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(InstructorActivityReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ClassPayReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(InstructorPaidInYearReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(InstructorPayToCheckReport::class));
    }
}
