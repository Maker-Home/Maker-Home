<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\AccessImports;
use App\Contracts\Integrations\PluginPageSource;
use App\Contracts\Memberships\MembershipImportFreshness;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Integrations\Capability;
use App\Jobs\Imports\AskImportedMembers;
use App\Jobs\Imports\MirrorImport;
use App\Jobs\Imports\PurgeImportRuns;
use App\Services\Certifications\Certifications;
use App\Services\Imports\ImportedAccessPeople;
use App\Services\Imports\ImportedDetailsCharge;
use App\Services\Imports\ImportedMembershipFreshness;
use App\Services\Imports\ImportedMembersNotices;
use App\Services\Imports\ImportRunPathResolver;
use App\Services\Imports\ImportRuns;
use App\Services\Imports\ImportSourcePage;
use App\Services\Imports\ImportsReferenceHolder;
use App\Services\Integrations\PluginDependents;
use App\Services\Integrations\PluginPageSources;
use App\Services\Memberships\PlanService;
use App\Support\Api\PathRecords;
use App\Support\Imports\ImportSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The imports part (docs/design.md MIG-2, MIG-3, MIG-6, MIG-22, MIG-29): runs of an import from any
 * import source, their links, their comparison, and the mirror as a job a person schedules.
 *
 * It binds the people part's answer to whether an import source is in charge of a person's details, in
 * place of its stand-in, and answers the access decision whether a person came from the import (MIG-24).
 * It declares its settings, with the checks that refuse a plan map entry that
 * names no plan here and a run's time limit or keep days out of bounds, resolves the path parameter `importRunId`, registers
 * its holder of references to people for a merge, registers the mirror as a schedulable job, adds what an
 * import source's page shows of its runs, and
 * schedules the daily purge of old runs (R88). It declares the notices that ask each member brought by
 * the import for the agreements not on file and for their ID check, with the checks of their two settings, and
 * registers and schedules daily the job that sends them (MIG-24). It schedules no mirror itself: which source is mirrored,
 * and how often, is a person's choice (OPS-12).
 */
final class ImportsServiceProvider extends ServiceProvider
{
    /**
     * Bind whether an import source is in charge of a person's details, when a membership was last
     * brought, and whether a person came from the import, as access reads it.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ContactDetailsCharge::class, ImportedDetailsCharge::class);
        $this->app->singleton(MembershipImportFreshness::class, ImportedMembershipFreshness::class);
        $this->app->singleton(AccessImports::class, ImportedAccessPeople::class);
    }

    /**
     * Declare the settings and the notices, resolve `importRunId`, register the holder and the jobs, and
     * schedule the purge and the asking.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ImportSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(ImportSettings::RUN_SECONDS, static fn (string|int|bool|array $value): ?string => is_int($value) && $value >= ImportSettings::LEAST_RUN_SECONDS && $value <= ImportSettings::MOST_RUN_SECONDS
            ? null
            : 'This setting is a whole number of seconds from '.ImportSettings::LEAST_RUN_SECONDS.' to '.ImportSettings::MOST_RUN_SECONDS.'.');
        $checks->add(ImportSettings::KEEP_DAYS, SettingChecks::atLeast(1));
        $checks->add(ImportSettings::REMINDER_DAYS, SettingChecks::between(ImportSettings::LEAST_REMINDER_DAYS, ImportSettings::MOST_REMINDER_DAYS));
        $checks->add(ImportSettings::REMINDER_COUNT, SettingChecks::between(ImportSettings::LEAST_REMINDER_COUNT, ImportSettings::MOST_REMINDER_COUNT));
        $checks->add(ImportSettings::PLAN_MAP, fn (string|int|bool|array $value): ?string => ImportSettings::planMapProblem($value, fn (string $planId): bool => $this->app->make(PlanService::class)->find($planId) !== null));
        $checks->add(ImportSettings::CERTIFICATION_MAP, fn (string|int|bool|array $value): ?string => ImportSettings::certificationMapProblem($value, fn (string $certificationId): bool => $this->app->make(Certifications::class)->record($certificationId) !== null));

        $this->app->make(PathRecords::class)->register('importRunId', fn (): PathRecordResolver => $this->app->make(ImportRunPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ImportsReferenceHolder::class));
        $this->app->make(SchedulableJobs::class)->register(MirrorImport::class);
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ImportedMembersNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(SchedulableJobs::class)->register(AskImportedMembers::class);
        // A source with a run under way is still at work (INT-15).
        $this->app->make(PluginDependents::class)->add(fn (InstalledPlugin $plugin): ?string => $plugin->recordId !== null && $this->app->make(ImportRuns::class)->underWay($plugin->recordId)
            ? 'It has import runs waiting or running; disable it once they are settled.'
            : null);
        // An import source's page says how its runs stand, and holds them (R575).
        $this->app->make(PluginPageSources::class)->add(Capability::ImportSourceInterface, fn (): PluginPageSource => $this->app->make(ImportSourcePage::class));
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeImportRuns::class)->daily();
            $schedule->job(AskImportedMembers::class)->name(AskImportedMembers::key())->daily();
        });
    }
}
