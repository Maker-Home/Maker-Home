<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\AccessImports;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Integrations\PluginPageSource;
use App\Contracts\Memberships\MembershipImportFreshness;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Imports\ImportRunInclude;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ImportType;
use App\Enums\SettingGroup;
use App\Jobs\Imports\AskImportedMembers;
use App\Jobs\Imports\MirrorImport;
use App\Jobs\Imports\PurgeImportRuns;
use App\Jobs\Imports\StartDueImportRuns;
use App\Models\Imports\ImportedDocument;
use App\Models\Imports\ImportedMembershipRecord;
use App\Models\Imports\ImportedPaymentDetail;
use App\Models\Imports\ImportLink;
use App\Services\Areas\Areas;
use App\Services\Audit\AuditRecordNames;
use App\Services\Categories\Categories;
use App\Services\Certifications\Certifications;
use App\Services\Imports\EventImportSources;
use App\Services\Imports\HandLinks;
use App\Services\Imports\ImportComparison;
use App\Services\Imports\ImportedAccessCards;
use App\Services\Imports\ImportedAccessPeople;
use App\Services\Imports\ImportedCategories;
use App\Services\Imports\ImportedCertifications;
use App\Services\Imports\ImportedChatAccounts;
use App\Services\Imports\ImportedDetailsCharge;
use App\Services\Imports\ImportedDocuments;
use App\Services\Imports\ImportedLegacySubscriptions;
use App\Services\Imports\ImportedMemberNoticesTable;
use App\Services\Imports\ImportedMembersAsked;
use App\Services\Imports\ImportedMembershipFreshness;
use App\Services\Imports\ImportedMembershipRecords;
use App\Services\Imports\ImportedMembersNotices;
use App\Services\Imports\ImportedOrientation;
use App\Services\Imports\ImportedPaymentDetails;
use App\Services\Imports\ImportedProgramDescriptions;
use App\Services\Imports\ImportedProgramReviews;
use App\Services\Imports\ImportedRecordsBrought;
use App\Services\Imports\ImportedRegistrations;
use App\Services\Imports\ImportedSignatures;
use App\Services\Imports\ImportedTerms;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportLinkColumns;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRecordsMadeNotices;
use App\Services\Imports\ImportRunComparisonInclude;
use App\Services\Imports\ImportRunPathResolver;
use App\Services\Imports\ImportRuns;
use App\Services\Imports\ImportSourcePage;
use App\Services\Imports\ImportsReferenceHolder;
use App\Services\Imports\InstructorCertificationAreas;
use App\Services\Imports\MembershipImport;
use App\Services\Imports\MoneyImport;
use App\Services\Imports\PeopleImport;
use App\Services\Imports\PlanImport;
use App\Services\Imports\ProgramImport;
use App\Services\Imports\SessionImport;
use App\Services\Imports\UnlinkedEventPrograms;
use App\Services\Includes\RecordIncludes;
use App\Services\Integrations\PluginDependents;
use App\Services\Integrations\PluginPageSources;
use App\Services\Memberships\PlanService;
use App\Support\Api\PathRecords;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ProgramNameMatch;
use App\Support\Imports\ReadPause;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The imports part: runs of an import from any import source, their links, their comparison, the built-in
 * job that starts the run that is due for each source, and the mirror as a job a person schedules (MIG-2,
 * MIG-3, MIG-6, MIG-22, MIG-24, MIG-29).
 *
 * It binds the people part's answer to whether an import source is in charge of a person's details, in place
 * of its stand-in, and answers the access decision whether a person came from the import; declares the
 * import's settings, with the checks that refuse a plan map entry that names no plan here and a run's time
 * limit or keep days out of bounds; resolves the path parameter `importRunId`; registers its holder of
 * references to people for a merge; adds what an import source's page shows of its runs; schedules the daily
 * purge of old runs; declares the notices that ask each member brought by the import for the agreements not
 * on file and for their ID check, with the checks of their two settings, registers and schedules daily the
 * job that sends them, and declares the notice that tells the Membership role what a run made from its
 * source. Jobs are scheduled by people or by the system, and both stand (OPS-12): the built-in job is
 * scheduled every minute and starts, for each import source in use, the run that is due under the schedule's
 * settings, an incremental run every few minutes and a full run every few days, and the mirror, a full run
 * of one source, is registered as a schedulable job a person schedules as and how often they choose; the two
 * never run at once, since the built-in job starts nothing while a run of the source waits or runs, a
 * mirror's run among them under the run lock, and a mirror's start is refused while the job's run waits or
 * runs.
 */
final class ImportsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services once, and the answers other parts read of the import.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ContactDetailsOwnership::class, ImportedDetailsCharge::class);
        $this->app->singleton(MembershipImportFreshness::class, ImportedMembershipFreshness::class);
        $this->app->singleton(AccessImports::class, ImportedAccessPeople::class);
        $this->app->singleton(ImportLinkColumns::class);
        $this->app->singleton(ProgramImport::class);
        $this->app->singleton(ProgramNameMatch::class);
        $this->app->singleton(HandLinks::class);
        $this->app->singleton(ImportLinks::class);
        $this->app->singleton(ImportRecordsMadeNotices::class);
        $this->app->singleton(ImportRunPathResolver::class);
        $this->app->singleton(ImportRuns::class);
        $this->app->singleton(ImportRunComparisonInclude::class);
        $this->app->singleton(ImportSourcePage::class);
        $this->app->singleton(ImportedAccessCards::class);
        $this->app->singleton(ImportedAccessPeople::class);
        $this->app->singleton(ImportedCertifications::class);
        $this->app->singleton(ImportedChatAccounts::class);
        $this->app->singleton(ImportedProgramDescriptions::class);
        $this->app->singleton(EventImportSources::class);
        $this->app->singleton(UnlinkedEventPrograms::class);
        $this->app->singleton(ImportedProgramReviews::class);
        $this->app->singleton(ImportedDetailsCharge::class);
        $this->app->singleton(ImportedCategories::class);
        $this->app->singleton(ImportedLegacySubscriptions::class);
        $this->app->singleton(ImportedMembershipFreshness::class);
        $this->app->singleton(ImportedOrientation::class);
        $this->app->singleton(ImportedPaymentDetails::class);
        $this->app->singleton(ImportedRecordsBrought::class);
        $this->app->singleton(ImportedRegistrations::class);
        $this->app->singleton(ImportedSignatures::class);
        $this->app->singleton(ImportedTerms::class);
        $this->app->singleton(PeopleImport::class);
        $this->app->singleton(PlanImport::class);
        $this->app->singleton(ImportedDocuments::class);
        $this->app->singleton(ImportedMemberNoticesTable::class);
        $this->app->singleton(ImportedMembershipRecords::class);
        $this->app->singleton(ImportComparison::class);
        $this->app->singleton(ImportedMembersAsked::class);
        $this->app->singleton(ImportsReferenceHolder::class);
        $this->app->singleton(MembershipImport::class);
        $this->app->singleton(MoneyImport::class);
        $this->app->singleton(ReadPause::class);
        $this->app->singleton(SessionImport::class);
        $this->app->singleton(InstructorCertificationAreas::class);
        $this->app->singleton(ImportEngine::class);
    }

    /**
     * Declare the settings with their checks, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        // A run's comparison with its source, an include of its read (API-25).
        $this->app->make(RecordIncludes::class)->add(ImportRunInclude::Comparison, fn (): RecordInclude => $this->app->make(ImportRunComparisonInclude::class));
        $this->nameInTheTrail();
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ImportSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(ImportSettings::RUN_SECONDS, static fn (string|int|bool|array $value): ?string => is_int($value) && $value >= ImportSettings::LEAST_RUN_SECONDS && $value <= ImportSettings::MOST_RUN_SECONDS
            ? null
            : 'This setting is a whole number of seconds from '.ImportSettings::LEAST_RUN_SECONDS.' to '.ImportSettings::MOST_RUN_SECONDS.'.');
        $checks->add(ImportSettings::KEEP_DAYS, SettingChecks::atLeast(1));
        $checks->add(ImportSettings::REMINDER_DAYS, SettingChecks::between(ImportSettings::LEAST_REMINDER_DAYS, ImportSettings::MOST_REMINDER_DAYS));
        $checks->add(ImportSettings::REMINDER_COUNT, SettingChecks::between(ImportSettings::LEAST_REMINDER_COUNT, ImportSettings::MOST_REMINDER_COUNT));
        $checks->add(ImportSettings::INCREMENTAL_RUN_MINUTES, SettingChecks::between(ImportSettings::LEAST_INCREMENTAL_RUN_MINUTES, ImportSettings::MOST_INCREMENTAL_RUN_MINUTES));
        $checks->add(ImportSettings::FULL_RUN_DAYS, SettingChecks::between(ImportSettings::LEAST_FULL_RUN_DAYS, ImportSettings::MOST_FULL_RUN_DAYS));
        $checks->add(ImportSettings::PLAN_MAP, fn (string|int|bool|array $value): ?string => ImportSettings::planMapProblem($value, fn (string $planId): bool => $this->app->make(PlanService::class)->find($planId) !== null));
        $checks->add(ImportSettings::CERTIFICATION_MAP, fn (string|int|bool|array $value): ?string => ImportSettings::certificationMapProblem($value, fn (string $certificationId): bool => $this->app->make(Certifications::class)->record($certificationId) !== null));
        $checks->add(ImportSettings::EVENT_TAGS, static fn (string|int|bool|array $value): ?string => ImportSettings::eventTagsProblem($value));
        $checks->add(ImportSettings::EVENT_TITLES, static fn (string|int|bool|array $value): ?string => ImportSettings::eventTitlesProblem($value));
        $checks->add(ImportSettings::PROGRAM_CERTIFICATION_MAP, fn (string|int|bool|array $value): ?string => ImportSettings::programCertificationMapProblem($value, fn (string $certificationId): bool => $this->app->make(Certifications::class)->record($certificationId) !== null));
        $checks->add(ImportSettings::CATEGORY_AREA_MAP, fn (string|int|bool|array $value): ?string => ImportSettings::categoryAreaMapProblem($value, function (string $areaId): bool {
            $area = $this->app->make(Areas::class)->record($areaId);

            return $area !== null && $area->retired_at === null;
        }));
        $checks->add(ImportSettings::UNTAGGED_EVENT_CATEGORY, fn (string|int|bool|array $value): ?string => ImportSettings::untaggedCategoryProblem($value, function (string $categoryId): bool {
            $category = $this->app->make(Categories::class)->record($categoryId);

            return $category !== null && $category->retired_at === null;
        }));

        $this->app->make(PathRecords::class)->register('importRunId', fn (): PathRecordResolver => $this->app->make(ImportRunPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ImportsReferenceHolder::class));
        $this->app->make(SchedulableJobs::class)->register(MirrorImport::class);
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...ImportedMembersNotices::entries(), ...ImportRecordsMadeNotices::entries()] as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(SchedulableJobs::class)->register(AskImportedMembers::class);
        $this->app->make(SchedulableJobs::class)->register(StartDueImportRuns::class);
        // A source with a run under way is still at work (INT-15).
        $this->app->make(PluginDependents::class)->add(fn (InstalledPlugin $plugin): ?string => $plugin->recordId !== null && $this->app->make(ImportRuns::class)->underWay($plugin->recordId)
            ? 'It has import runs waiting or running; disable it once they are settled.'
            : null);
        // An import source's page says how its runs stand, and holds them (INT-6).
        $this->app->make(PluginPageSources::class)->add(Capability::ImportSourceInterface, fn (): PluginPageSource => $this->app->make(ImportSourcePage::class));
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeImportRuns::class)->daily();
            $schedule->job(AskImportedMembers::class)->name(AskImportedMembers::key())->daily();
            $schedule->job(StartDueImportRuns::class)->name(StartDueImportRuns::key())->everyMinute();
        });
    }

    /**
     * Name the import's records in the audit trail (AUD-7), in the import's own words: a document
     * and a membership's record by the source's id for them, a link by the source's id and the record it leads
     * to, and a payment's details through the payment.
     */
    private function nameInTheTrail(): void
    {
        $names = $this->app->make(AuditRecordNames::class);
        $names->addNamedBy(ImportedDocument::class, static function (array $documents): array {
            /** @var list<ImportedDocument> $documents */
            $named = [];
            foreach ($documents as $document) {
                $named[$document->public_id] = ($document->type === ImportType::Payments ? 'Source payment ' : 'Source invoice ').$document->source_reference;
            }

            return $named;
        });
        $names->addNamedBy(ImportedMembershipRecord::class, static function (array $records): array {
            /** @var list<ImportedMembershipRecord> $records */
            $named = [];
            foreach ($records as $record) {
                $named[$record->public_id] = 'Source membership '.$record->source_reference;
            }

            return $named;
        });
        $names->addNamedBy(ImportLink::class, static function (array $links) use ($names): array {
            /** @var list<ImportLink> $links */
            $keys = [];
            foreach ($links as $link) {
                $key = $link->getAttribute($link->type->column());
                if (is_int($key)) {
                    $keys[$link->type->column()][] = $key;
                }
            }
            $local = [];
            foreach ($keys as $column => $rowKeys) {
                $local[$column] = $names->namesByColumn(ImportLink::class, $column, $rowKeys);
            }
            $named = [];
            foreach ($links as $link) {
                $column = $link->type->column();
                $key = $link->getAttribute($column);
                $to = is_int($key) ? ($local[$column][$key] ?? null) : null;
                $named[$link->public_id] = 'Source '.$link->type->value.' '.$link->source_reference.($to === null ? '' : ' to '.$to);
            }

            return $named;
        });
        $names->addThroughParent(ImportedPaymentDetail::class);
    }
}
