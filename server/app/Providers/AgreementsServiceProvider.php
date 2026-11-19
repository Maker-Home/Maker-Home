<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\Agreements\Agreements;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Memberships\StandingCondition;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Activity\ActivityType;
use App\Enums\People\PersonInclude;
use App\Jobs\Agreements\AnnounceSignAgain;
use App\Models\Agreements\AgreementSignature;
use App\Services\Activity\ActivitySources;
use App\Services\Agreements\AgreementActivitySource;
use App\Services\Agreements\AgreementBook;
use App\Services\Agreements\AgreementNotices;
use App\Services\Agreements\AgreementPathResolver;
use App\Services\Agreements\AgreementReferenceHolder;
use App\Services\Agreements\AgreementSignaturePathResolver;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\AgreementStandingCondition;
use App\Services\Agreements\AgreementVersionPathResolver;
use App\Services\Agreements\GuardianNotOnRecordColumn;
use App\Services\Agreements\PersonAgreementsInclude;
use App\Services\Agreements\SignAgainByColumn;
use App\Services\Agreements\SignatureScans;
use App\Services\Includes\RecordIncludes;
use App\Services\Memberships\MembershipDays;
use App\Services\Settings\SettingsStore;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Api\PathRecords;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Audit\PersonRecordReferences;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Files\FilePurposes;
use App\Support\Memberships\StandingConditions;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The agreements part (docs/design.md AGR-1, AGR-2, AGR-3, AGR-5, AGR-7, AGR-8, MEM-6, MEM-12): agreements
 * and their numbered versions, signatures, the scan of one signed on paper, whether a person is current,
 * and the condition that holds a membership at pending until the agreements it was held to are signed.
 *
 * It binds what other parts call by {@see Agreements}, and the registry of standing conditions, which the
 * memberships part's standing reads and to which this part adds its own condition. It declares its
 * setting with its check, which reads today and the day stored when a value is checked, resolves and
 * declares the path parameters `agreementKey` and `agreementVersionNumber`, resolves
 * `agreementSignatureId`, declares the file purpose of a scan, registers its holder of references to
 * people for a merge, and names the signature as a record of a person's fields in the trail. It declares
 * the notice that asks a person to sign a new version again by a day, and schedules the hourly job that
 * announces it, so a version whose day is tomorrow is told today.
 */
final class AgreementsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services and the registry of standing conditions.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(StandingConditions::class);
        $this->app->singleton(SignAgainByColumn::class);
        $this->app->singleton(GuardianNotOnRecordColumn::class);
        $this->app->singleton(AgreementBook::class);
        $this->app->singleton(AgreementSignatures::class);
        $this->app->singleton(Agreements::class, AgreementSignatures::class);
    }

    /**
     * Add the activity source, declare the setting, register the condition, the path parameters, the holder and the record's
     * person fields, declare the notice and schedule its job.
     */
    public function boot(): void
    {
        $this->app->make(RecordIncludes::class)->add(PersonInclude::Agreements, fn (): RecordInclude => $this->app->make(PersonAgreementsInclude::class));
        $this->app->make(ActivitySources::class)->add(ActivityType::Agreement, fn (): ActivitySource => $this->app->make(AgreementActivitySource::class));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (AgreementsSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        $today = fn (): string => $this->app->make(MembershipDays::class)->today();
        $stored = function () use ($settings): string {
            $declaration = $settings->find(AgreementsSettings::HOLD_MEMBERSHIPS_FROM) ?? throw new \LogicException('The part declared its setting above.');
            $value = $this->app->make(SettingsStore::class)->view($declaration)->value;

            return is_string($value) ? $value : '';
        };
        foreach (AgreementsSettings::checks($today, $stored) as $name => $check) {
            $checks->add($name, $check);
        }

        $this->app->make(StandingConditions::class)->add(fn (): StandingCondition => $this->app->make(AgreementStandingCondition::class));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('agreementKey', fn (): PathRecordResolver => $this->app->make(AgreementPathResolver::class));
        $paths->register('agreementVersionNumber', fn (): PathRecordResolver => $this->app->make(AgreementVersionPathResolver::class));
        $paths->register('agreementSignatureId', fn (): PathRecordResolver => $this->app->make(AgreementSignaturePathResolver::class));
        $schemas = $this->app->make(PathParameterSchemas::class);
        $schemas->declare('agreementKey', 'The agreement\'s key.', pattern: AgreementPathResolver::KEY_PATTERN, maxLength: AgreementPathResolver::KEY_MAX_LENGTH);
        $schemas->declare('agreementVersionNumber', 'The number of a version of the agreement, from 1.', pattern: AgreementVersionPathResolver::NUMBER_PATTERN);

        $this->app->make(FilePurposes::class)->declare(SignatureScans::purpose());
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(AgreementReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(AgreementSignature::class);
        $this->app->make(PersonRecordReferences::class)->add(AgreementSignature::class);

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (AgreementNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(SchedulableJobs::class)->register(AnnounceSignAgain::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(AnnounceSignAgain::class)->name(AnnounceSignAgain::key())->hourly();
        });
    }
}
