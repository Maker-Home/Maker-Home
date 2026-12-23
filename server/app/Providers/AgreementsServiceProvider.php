<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\AccessAgreements;
use App\Contracts\Activity\ActivitySource;
use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Memberships\StatusCondition;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Activity\ActivityType;
use App\Enums\People\PersonInclude;
use App\Enums\SettingGroup;
use App\Jobs\Agreements\AnnounceExpiringSignatures;
use App\Jobs\Agreements\AnnounceSignAgain;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Models\Files\StoredFile;
use App\Services\Activity\ActivitySources;
use App\Services\Agreements\AgreementActivitySource;
use App\Services\Agreements\AgreementAnnouncementsTable;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementHolds;
use App\Services\Agreements\AgreementNotices;
use App\Services\Agreements\AgreementReferenceHolder;
use App\Services\Agreements\AgreementSignaturePathResolver;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\AgreementStatusCondition;
use App\Services\Agreements\AskedAgreements;
use App\Services\Agreements\ExpiringSignatureMoments;
use App\Services\Agreements\GuardianNotOnRecordColumn;
use App\Services\Agreements\GuardiansOfSignAgainDue;
use App\Services\Agreements\GuardiansOfSignatureExpiring;
use App\Services\Agreements\PersonAgreementsInclude;
use App\Services\Agreements\PersonUnder18OfSignAgainDue;
use App\Services\Agreements\PersonUnder18OfSignatureExpiring;
use App\Services\Agreements\PlaceAgreementsReader;
use App\Services\Agreements\SignAgainDueAsked;
use App\Services\Agreements\SignAgainMoments;
use App\Services\Agreements\SignatureExpiringAsked;
use App\Services\Agreements\SignatureRecordResource;
use App\Services\Agreements\SignatureScans;
use App\Services\Agreements\SignerOfSignAgainDue;
use App\Services\Agreements\SignerOfSignatureExpiring;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Memberships\MembershipDays;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Services\Settings\SettingsStore;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Api\PathRecords;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\DeleteGuards;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Audit\PersonRecordReferences;
use App\Support\Files\FilePurposes;
use App\Support\Memberships\StatusConditions;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

/**
 * The agreements part (AGR-1, AGR-2, AGR-3, AGR-5, AGR-7, AGR-8, CNT-7, MEM-6, MEM-12): an
 * agreement is a document that must be signed, kept with its numbered versions by the documents part; this
 * part keeps the signatures, the scan of one signed on paper, whether a person is current, and the
 * condition that holds a membership at pending until the agreements it was held to are signed.
 *
 * The registry of standing conditions is bound here, and the memberships part's standing reads it. The
 * day's check reads today and the day stored when a value is checked. The notice that asks a person to
 * sign a new version again by a day is announced hourly, so a version whose day is tomorrow is told
 * today; the notices that a signature runs out (AGR-10) go daily at 09:00 in the organization's time zone.
 */
final class AgreementsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services, what the access decision reads, and the registry of standing conditions.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(StatusConditions::class);
        $this->app->singleton(GuardianNotOnRecordColumn::class);
        $this->app->singleton(AgreementDocuments::class);
        $this->app->singleton(AgreementSignatures::class);
        $this->app->singleton(AgreementRepository::class, AgreementSignatures::class);
        $this->app->singleton(AccessAgreements::class, PlaceAgreementsReader::class);
        $this->app->singleton(AgreementActivitySource::class);
        $this->app->singleton(AgreementHolds::class);
        $this->app->singleton(AgreementSignaturePathResolver::class);
        $this->app->singleton(AgreementStatusCondition::class);
        $this->app->singleton(AskedAgreements::class);
        $this->app->singleton(GuardiansOfSignAgainDue::class);
        $this->app->singleton(GuardiansOfSignatureExpiring::class);
        $this->app->singleton(PersonAgreementsInclude::class);
        $this->app->singleton(PersonUnder18OfSignAgainDue::class);
        $this->app->singleton(PersonUnder18OfSignatureExpiring::class);
        $this->app->singleton(PlaceAgreementsReader::class);
        $this->app->singleton(SignAgainDueAsked::class);
        $this->app->singleton(SignatureExpiringAsked::class);
        $this->app->singleton(SignatureScans::class);
        $this->app->singleton(SignerOfSignAgainDue::class);
        $this->app->singleton(SignerOfSignatureExpiring::class);
        $this->app->singleton(AgreementAnnouncementsTable::class);
        $this->app->singleton(AgreementReferenceHolder::class);
        $this->app->singleton(ExpiringSignatureMoments::class);
        $this->app->singleton(SignAgainMoments::class);
        $this->app->singleton(SignatureRecordResource::class);
    }

    /**
     * Declare the settings with their checks, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addNamedBy(AgreementSignature::class, $recordNames->joining(AgreementSignature::class, 'person_id', ': ', 'document_version_id'));
        $recordNames->addThroughParent(AgreementSignatureVoid::class);
        $this->app->make(RecordIncludes::class)->add(PersonInclude::Agreements, fn (): RecordInclude => $this->app->make(PersonAgreementsInclude::class));
        $this->app->make(ActivitySources::class)->add(ActivityType::Agreement, fn (): ActivitySource => $this->app->make(AgreementActivitySource::class));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (AgreementsSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::OpsSettings);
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

        $this->app->make(StatusConditions::class)->add(fn (): StatusCondition => $this->app->make(AgreementStatusCondition::class));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('agreementSignatureId', fn (): PathRecordResolver => $this->app->make(AgreementSignaturePathResolver::class));
        $paths->registerResource(SignatureRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(SignatureRecordResource::class));

        $this->app->make(FilePurposes::class)->declare(SignatureScans::purpose());
        // A scan is the evidence of what was signed on paper, so it is never removed, as its signature is not.
        $this->app->make(DeleteGuards::class)->add(StoredFile::class, static function (Model $file): void {
            if ($file->getAttribute('purpose') === SignatureScans::PURPOSE) {
                throw new AuditPathViolation('The scan of a signature on paper is never removed (AGR-7, SEC-5).');
            }
        });
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(AgreementReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(AgreementSignature::class);
        $this->app->make(PersonRecordReferences::class)->add(AgreementSignature::class);

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (AgreementNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(SchedulableJobs::class)->register(AnnounceSignAgain::class);
        $this->app->make(SchedulableJobs::class)->register(AnnounceExpiringSignatures::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(AnnounceSignAgain::class)->name(AnnounceSignAgain::key())->hourly();
            $schedule->job(AnnounceExpiringSignatures::class)->name(AnnounceExpiringSignatures::key())->dailyAt('09:00')
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
    }
}
