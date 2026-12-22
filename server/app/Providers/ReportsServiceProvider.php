<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Files\StoredFileType;
use App\Enums\SettingGroup;
use App\Http\Controllers\Api\Reports\ListReportSchedules;
use App\Http\Controllers\Api\Reports\ListSavedViews;
use App\Http\Resources\Reports\ReportSchedule;
use App\Http\Resources\Reports\SavedView;
use App\Jobs\Reports\PurgeReportRuns;
use App\Jobs\Reports\RunHeavyReport;
use App\Jobs\Reports\SendReportSchedules;
use App\Jobs\Reports\TellReportRun;
use App\Models\Reports\Export;
use App\Models\Reports\ReportSchedule as ReportScheduleRecord;
use App\Models\Reports\SavedView as SavedViewRecord;
use App\Services\Audit\AuditRecordNames;
use App\Services\Metrics\MetricSources;
use App\Services\Reports\Access\AccessEntriesByHourReport;
use App\Services\Reports\Access\AccessRefusalsReport;
use App\Services\Reports\Access\ToolHoursReport;
use App\Services\Reports\Access\ToolTimeOutOfServiceReport;
use App\Services\Reports\Agreements\AgreementSignaturesExpiringReport;
use App\Services\Reports\Agreements\AgreementSignaturesReport;
use App\Services\Reports\Agreements\AgreementStatusReport;
use App\Services\Reports\Agreements\AgreementsUnsignedForSessionsReport;
use App\Services\Reports\Agreements\ReportAgreements;
use App\Services\Reports\Board\BoardSummaryReport;
use App\Services\Reports\Board\TaskListsWaitingReport;
use App\Services\Reports\Certifications\CertificationGrantsReport;
use App\Services\Reports\Certifications\CertificationHoldersReport;
use App\Services\Reports\Certifications\ToolCertifiedMembersReport;
use App\Services\Reports\Lists\AccessRecordListReport;
use App\Services\Reports\Lists\AuditTrailReport;
use App\Services\Reports\Lists\CertificationHoldingListReport;
use App\Services\Reports\Lists\CertificationListReport;
use App\Services\Reports\Lists\IntegrationKeyListReport;
use App\Services\Reports\Lists\InvoiceListReport;
use App\Services\Reports\Lists\ListFilters;
use App\Services\Reports\Lists\ManagedSessionListReport;
use App\Services\Reports\Lists\MembershipListReport;
use App\Services\Reports\Lists\NoSensitiveValues;
use App\Services\Reports\Lists\PaymentListReport;
use App\Services\Reports\Lists\PeopleListReport;
use App\Services\Reports\Lists\ProgramListReport;
use App\Services\Reports\Lists\RecurringItemListReport;
use App\Services\Reports\Lists\ToolListReport;
use App\Services\Reports\Lists\VotingRollReport;
use App\Services\Reports\Membership\AgeBandChangesReport;
use App\Services\Reports\Membership\HouseholdsReport;
use App\Services\Reports\Membership\JoiningFunnelReport;
use App\Services\Reports\Membership\JoinsAndDeparturesReport;
use App\Services\Reports\Membership\LapsedMembersReport;
use App\Services\Reports\Membership\MemberCounts;
use App\Services\Reports\Membership\MembersByAgeBandReport;
use App\Services\Reports\Membership\MembershipLengthReport;
use App\Services\Reports\Membership\MembersNotSeenReport;
use App\Services\Reports\Membership\YoungMembersWithoutGuardianReport;
use App\Services\Reports\Messages\BroadcastResultsReport;
use App\Services\Reports\Messages\ListSizesReport;
use App\Services\Reports\Messages\UndeliveredNotificationsReport;
use App\Services\Reports\Money\AccountingExportReport;
use App\Services\Reports\Money\AgedReceivablesReport;
use App\Services\Reports\Money\IncomeByTypeReport;
use App\Services\Reports\Money\PaymentsCollectedMetric;
use App\Services\Reports\Money\RefundsAndDisputesReport;
use App\Services\Reports\Money\RenewalsExpectedReport;
use App\Services\Reports\Money\SalesTaxReport;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportExports;
use App\Services\Reports\ReportKeyPathResolver;
use App\Services\Reports\ReportNotices;
use App\Services\Reports\ReportOrderColumns;
use App\Services\Reports\ReportRunPathResolver;
use App\Services\Reports\ReportRunResources;
use App\Services\Reports\ReportRuns;
use App\Services\Reports\ReportSchedulePathResolver;
use App\Services\Reports\ReportSchedules;
use App\Services\Reports\ReportScheduleSends;
use App\Services\Reports\ReportsReferenceHolder;
use App\Services\Reports\SavedViewPathResolver;
use App\Services\Reports\SavedViewResources;
use App\Services\Reports\SavedViews;
use App\Services\Reports\Security\AdminRolesReport;
use App\Services\Reports\Security\SecurityEventsReport;
use App\Services\Reports\Sessions\NonmembersWhoJoinedReport;
use App\Services\Reports\Sessions\ProgramsNotTaughtReport;
use App\Services\Reports\Sessions\SessionActivityReport;
use App\Services\Reports\Sessions\SessionReviewCommentsReport;
use App\Services\Reports\Sessions\SessionReviewsReport;
use App\Services\Reports\System\FailedJobsReport;
use App\Services\Reports\System\PluginFaultsReport;
use App\Services\Reports\Violations\ViolationsReport;
use App\Support\Api\Caller;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Files\FilePurpose;
use App\Support\Files\FilePurposes;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\RecordNames;
use App\Support\People\PersonReferenceHolders;
use App\Support\Reports\ReportsSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The reports part (docs/design.md REP-1 to REP-9, ADM-1, SLK-10): the catalogue of reports and the one
 * engine that runs, keeps, exports and schedules them.
 *
 * It binds the catalogue, to which every part adds its definitions from its own service provider
 * ({@see ReportDefinitions::add()}), and the catalogue of metrics, to which every part adds its sources
 * the same way ({@see MetricSources::add()}), and adds the lists of people, memberships, invoices,
 * payments, the audit trail, the tools, the integration keys, the recurring items, the holdings of certifications, the access record, the sessions, the certifications and the programs, so each can be saved as a view and exported (REP-3), the board summary with the queues waiting too long (REP-4, REP-5), the access record's entries by hour and refusals by reason with each tool's time out of service, and the security events with every admin's roles, the broadcasts' results, the notifications not delivered and the mailing lists' sizes, with the plugins' faults and the failed jobs (REP-4). It declares its settings with their checks, its two notices, the purpose its
 * downloads' files are kept for, resolves and declares the path parameters `reportKey`, `reportRunId`,
 * `savedViewId` and `reportScheduleId`, names an export and a schedule for the board's notices of them,
 * registers its holder of references to people for a merge, fails a heavy run whose job failed for good and
 * tells its person, and adds two jobs: sending the schedules due, hourly, and collecting the runs that no
 * longer stand and the old downloads' files, daily.
 */
final class ReportsServiceProvider extends ServiceProvider
{
    /**
     * Bind the catalogue of reports and that of metrics, and the one answer of whether the reports' order
     * and sharing columns are there yet.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ReportDefinitions::class);
        $this->app->singleton(MetricSources::class);
        $this->app->singleton(ReportOrderColumns::class);
        $this->app->singleton(AccessEntriesByHourReport::class);
        $this->app->singleton(AccessRecordListReport::class);
        $this->app->singleton(AccessRefusalsReport::class);
        $this->app->singleton(AccountingExportReport::class);
        $this->app->singleton(AdminRolesReport::class);
        $this->app->singleton(AgeBandChangesReport::class);
        $this->app->singleton(AgedReceivablesReport::class);
        $this->app->singleton(AgreementSignaturesExpiringReport::class);
        $this->app->singleton(AgreementSignaturesReport::class);
        $this->app->singleton(AgreementStatusReport::class);
        $this->app->singleton(AgreementsUnsignedForSessionsReport::class);
        $this->app->singleton(AuditTrailReport::class);
        $this->app->singleton(BoardSummaryReport::class);
        $this->app->singleton(BroadcastResultsReport::class);
        $this->app->singleton(CertificationGrantsReport::class);
        $this->app->singleton(CertificationHoldersReport::class);
        $this->app->singleton(CertificationHoldingListReport::class);
        $this->app->singleton(CertificationListReport::class);
        $this->app->singleton(SessionReviewCommentsReport::class);
        $this->app->singleton(SessionReviewsReport::class);
        $this->app->singleton(ProgramListReport::class);
        $this->app->singleton(ProgramsNotTaughtReport::class);
        $this->app->singleton(SessionActivityReport::class);
        $this->app->singleton(FailedJobsReport::class);
        $this->app->singleton(HouseholdsReport::class);
        $this->app->singleton(IncomeByTypeReport::class);
        $this->app->singleton(IntegrationKeyListReport::class);
        $this->app->singleton(InvoiceListReport::class);
        $this->app->singleton(JoiningFunnelReport::class);
        $this->app->singleton(JoinsAndDeparturesReport::class);
        $this->app->singleton(LapsedMembersReport::class);
        $this->app->singleton(ListFilters::class);
        $this->app->singleton(ListSizesReport::class);
        $this->app->singleton(ManagedSessionListReport::class);
        $this->app->singleton(MemberCounts::class);
        $this->app->singleton(MembersByAgeBandReport::class);
        $this->app->singleton(MembersNotSeenReport::class);
        $this->app->singleton(MembershipLengthReport::class);
        $this->app->singleton(MembershipListReport::class);
        $this->app->singleton(NoSensitiveValues::class);
        $this->app->singleton(NonmembersWhoJoinedReport::class);
        $this->app->singleton(PaymentListReport::class);
        $this->app->singleton(PaymentsCollectedMetric::class);
        $this->app->singleton(PeopleListReport::class);
        $this->app->singleton(PluginFaultsReport::class);
        $this->app->singleton(RecurringItemListReport::class);
        $this->app->singleton(RefundsAndDisputesReport::class);
        $this->app->singleton(RenewalsExpectedReport::class);
        $this->app->singleton(ReportAgreements::class);
        $this->app->singleton(ReportEngine::class);
        $this->app->singleton(ReportExports::class);
        $this->app->singleton(ReportKeyPathResolver::class);
        $this->app->singleton(ReportNotices::class);
        $this->app->singleton(ReportRunResources::class);
        $this->app->singleton(ReportRunPathResolver::class);
        $this->app->singleton(ReportRuns::class);
        $this->app->singleton(ReportSchedulePathResolver::class);
        $this->app->singleton(ReportScheduleSends::class);
        $this->app->singleton(ReportSchedules::class);
        $this->app->singleton(ReportsReferenceHolder::class);
        $this->app->singleton(SalesTaxReport::class);
        $this->app->singleton(SavedViewResources::class);
        $this->app->singleton(SavedViewPathResolver::class);
        $this->app->singleton(SavedViews::class);
        $this->app->singleton(SecurityEventsReport::class);
        $this->app->singleton(TaskListsWaitingReport::class);
        $this->app->singleton(ToolCertifiedMembersReport::class);
        $this->app->singleton(ToolHoursReport::class);
        $this->app->singleton(ToolListReport::class);
        $this->app->singleton(ToolTimeOutOfServiceReport::class);
        $this->app->singleton(UndeliveredNotificationsReport::class);
        $this->app->singleton(ViolationsReport::class);
        $this->app->singleton(VotingRollReport::class);
        $this->app->singleton(YoungMembersWithoutGuardianReport::class);
    }

    /**
     * Declare what the part adds.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // An export and a schedule are named by their report's name.
        $reportName = fn (string $key): string => $this->app->make(ReportDefinitions::class)->find($key)?->name() ?? $key;
        $recordNames->addNamedBy(Export::class, AuditRecordNames::each(static fn (Export $export): string => $reportName($export->report_key)));
        $recordNames->addNamedBy(ReportScheduleRecord::class, AuditRecordNames::each(static fn (ReportScheduleRecord $schedule): string => $reportName($schedule->report_key)));
        $this->app->make(AuditRecordNames::class)->add(SavedViewRecord::class);
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ReportsSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Reports);
        }
        $settings->declare(RunHeavyReport::setting(), SettingGroup::Reports);
        $checks = $this->app->make(SettingChecks::class);
        foreach (ReportsSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }
        $checks->add(RunHeavyReport::SECONDS_SETTING, RunHeavyReport::settingProblem(...));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ReportNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(FilePurposes::class)->declare(new FilePurpose(ReportExports::PURPOSE, Export::class, [StoredFileType::Csv, StoredFileType::Text], ReportExports::MAX_BYTES, true));

        $definitions = $this->app->make(ReportDefinitions::class);
        $definitions->add(fn (): ReportDefinition => $this->app->make(PeopleListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(MembershipListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(VotingRollReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(JoinsAndDeparturesReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(MembershipLengthReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(LapsedMembersReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(JoiningFunnelReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(MembersNotSeenReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(HouseholdsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(MembersByAgeBandReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(YoungMembersWithoutGuardianReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(AgeBandChangesReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(InvoiceListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(PaymentListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(AuditTrailReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ToolListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(IntegrationKeyListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(RecurringItemListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(CertificationHoldingListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(AccessRecordListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ManagedSessionListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(CertificationListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ProgramListReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(AgreementStatusReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(AgreementSignaturesReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(AgreementSignaturesExpiringReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(AgreementsUnsignedForSessionsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(SessionActivityReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ProgramsNotTaughtReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(NonmembersWhoJoinedReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(SessionReviewsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(SessionReviewCommentsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(CertificationHoldersReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(CertificationGrantsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ToolCertifiedMembersReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(BoardSummaryReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(TaskListsWaitingReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(AccessEntriesByHourReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(AccessRefusalsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ToolTimeOutOfServiceReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ToolHoursReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(SecurityEventsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(AdminRolesReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(BroadcastResultsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(UndeliveredNotificationsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(ListSizesReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(PluginFaultsReport::class));
        $definitions->add(fn (): ReportDefinition => $this->app->make(FailedJobsReport::class));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('reportKey', fn (): PathRecordResolver => $this->app->make(ReportKeyPathResolver::class));
        $paths->register('reportRunId', fn (): PathRecordResolver => $this->app->make(ReportRunPathResolver::class));
        $paths->register('savedViewId', fn (): PathRecordResolver => $this->app->make(SavedViewPathResolver::class));
        $paths->register('reportScheduleId', fn (): PathRecordResolver => $this->app->make(ReportSchedulePathResolver::class));
        $paths->registerResource('savedViewId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'savedViewId', SavedViewRecord::class, ListSavedViews::class, fn (SavedViewRecord $view, Caller $caller): SavedView => $this->app->make(SavedViewResources::class)->one($view, $caller)));
        $paths->registerResource('reportScheduleId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'reportScheduleId', ReportScheduleRecord::class, ListReportSchedules::class, fn (ReportScheduleRecord $schedule): ReportSchedule => ReportSchedule::of($schedule, $this->app->make(ReportSchedules::class)->namesOf($schedule))));
        $this->app->make(PathParameterSchemas::class)->declare('reportKey', 'The report\'s key.', pattern: ReportKeyPathResolver::KEY_PATTERN, maxLength: ReportKeyPathResolver::KEY_MAX_LENGTH);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ReportsReferenceHolder::class));

        // The board's notices name the report an export or a schedule is of (D127).
        $names = $this->app->make(RecordNames::class);
        $names->add('exportId', fn (string $id): ?string => $this->app->make(ReportExports::class)->reportNameOf($id));
        $names->add('reportScheduleId', fn (string $id): ?string => $this->app->make(ReportSchedules::class)->reportNameOf($id));

        // A heavy run whose job failed for good, killed where no catch sees it, is failed and its person told.
        Event::listen(JobFailed::class, function (JobFailed $event): void {
            $command = $event->job->payload()['data']['command'] ?? null;
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [RunHeavyReport::class]]) : null;
            if (! $job instanceof RunHeavyReport) {
                return;
            }
            $runs = $this->app->make(ReportRuns::class);
            $run = $runs->find($job->runId);
            if ($run !== null) {
                $runs->fail($run);
                $this->app->make(Dispatcher::class)->dispatch(new TellReportRun($job->runId));
            }
        });

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(SendReportSchedules::class)->hourly();
            $schedule->job(PurgeReportRuns::class)->daily();
        });
    }
}
