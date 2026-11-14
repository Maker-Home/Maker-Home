<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Files\StoredFileType;
use App\Jobs\Reports\PurgeReportRuns;
use App\Jobs\Reports\SendReportSchedules;
use App\Models\Reports\Export;
use App\Services\Reports\Lists\MembershipListReport;
use App\Services\Reports\Lists\PeopleListReport;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportExports;
use App\Services\Reports\ReportKeyPathResolver;
use App\Services\Reports\ReportNotices;
use App\Services\Reports\ReportRunPathResolver;
use App\Services\Reports\ReportSchedulePathResolver;
use App\Services\Reports\ReportsReferenceHolder;
use App\Services\Reports\SavedViewPathResolver;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Files\FilePurpose;
use App\Support\Files\FilePurposes;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Reports\ReportsSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The reports part (docs/design.md REP-1 to REP-9, ADM-1, SLK-10): the catalogue of reports and the one
 * engine that runs, keeps, exports and schedules them.
 *
 * It binds the catalogue, to which every part adds its definitions from its own service provider
 * ({@see ReportDefinitions::add()}), and adds the lists of people and memberships, so each can be saved
 * as a view and exported (REP-3). It declares its settings with their checks, its two notices, the
 * purpose its downloads' files are kept for, resolves and declares the path parameters `reportKey`,
 * `reportRunId`, `savedViewId` and `reportScheduleId`, registers its holder of references to people for
 * a merge, and adds two daily jobs: sending the schedules due, and purging kept runs by age.
 */
final class ReportsServiceProvider extends ServiceProvider
{
    /**
     * Bind the catalogue.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ReportDefinitions::class);
    }

    /**
     * Declare what the part adds.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ReportsSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (ReportsSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ReportNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(FilePurposes::class)->declare(new FilePurpose(ReportExports::PURPOSE, Export::class, [StoredFileType::Csv, StoredFileType::Text], ReportExports::MAX_BYTES, true));

        $definitions = $this->app->make(ReportDefinitions::class);
        $definitions->add(fn (): ReportDefinition => $this->app->make(PeopleListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(MembershipListReport::class));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('reportKey', fn (): PathRecordResolver => $this->app->make(ReportKeyPathResolver::class));
        $paths->register('reportRunId', fn (): PathRecordResolver => $this->app->make(ReportRunPathResolver::class));
        $paths->register('savedViewId', fn (): PathRecordResolver => $this->app->make(SavedViewPathResolver::class));
        $paths->register('reportScheduleId', fn (): PathRecordResolver => $this->app->make(ReportSchedulePathResolver::class));
        $this->app->make(PathParameterSchemas::class)->declare('reportKey', 'The report\'s key.', pattern: ReportKeyPathResolver::KEY_PATTERN, maxLength: ReportKeyPathResolver::KEY_MAX_LENGTH);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ReportsReferenceHolder::class));

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(SendReportSchedules::class)->daily();
            $schedule->job(PurgeReportRuns::class)->daily();
        });
    }
}
