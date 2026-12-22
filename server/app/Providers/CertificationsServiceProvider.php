<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\Certifications\CertificationRepository;
use App\Contracts\Certifications\ClassCertifications;
use App\Contracts\Certifications\GrantedCertifications;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Permissions\CertificationGrantSources;
use App\Contracts\Search\SearchSource;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Certifications\CertificationInclude;
use App\Enums\People\PersonInclude;
use App\Http\Controllers\Api\Certifications\ReadCertification;
use App\Http\Controllers\Api\Certifications\ReadCertificationHolding;
use App\Http\Resources\Certifications\Certification as CertificationResource;
use App\Http\Resources\Certifications\CertificationHolding as HoldingResource;
use App\Jobs\Certifications\AnnounceCertificationMoments;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationDocument;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Certifications\CertificationPermission;
use App\Models\Requirements\Requirement;
use App\Services\Activity\ActivitySources;
use App\Services\Audit\AuditRecordNames;
use App\Services\Certifications\CarriedPermissionGrants;
use App\Services\Certifications\CertificationActivitySource;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationHoldingsInclude;
use App\Services\Certifications\CertificationLimits;
use App\Services\Certifications\CertificationList;
use App\Services\Certifications\CertificationMoments;
use App\Services\Certifications\CertificationNotices;
use App\Services\Certifications\CertificationPathResolver;
use App\Services\Certifications\CertificationPermissions;
use App\Services\Certifications\CertificationReferenceHolder;
use App\Services\Certifications\CertificationReferences;
use App\Services\Certifications\CertificationRefreshers;
use App\Services\Certifications\CertificationRequirements;
use App\Services\Certifications\CertificationResources;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CertificationSources;
use App\Services\Certifications\CertificationsSearchSource;
use App\Services\Certifications\CertificationStatuses;
use App\Services\Certifications\ClassGrants;
use App\Services\Certifications\GrantedCertificationReader;
use App\Services\Certifications\HandGrants;
use App\Services\Certifications\HolderOfCertificationHook;
use App\Services\Certifications\HolderOfCertificationMoment;
use App\Services\Certifications\OnboardingReads;
use App\Services\Certifications\PermissionsChangedToSystemAdmins;
use App\Services\Certifications\PermissionsColumns;
use App\Services\Certifications\PersonCertificationHoldingsInclude;
use App\Services\Certifications\PersonRequirementsInclude;
use App\Services\Certifications\PersonRequirementsReader;
use App\Services\Certifications\RequirementOverrides;
use App\Services\Includes\RecordIncludes;
use App\Services\Programs\Programs;
use App\Services\Requirements\Requirements;
use App\Services\Requirements\RequirementsMet;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Api\Caller;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\RecordNames;
use App\Support\People\PersonReferenceHolders;
use App\Support\Permissions\GrantLimitRecords;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Search\SearchSources;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * The certifications part (docs/design.md CERT-1, CERT-4, CERT-6, CERT-7, CERT-8, CERT-9, CERT-13,
 * PRM-5): the certifications as admins define them, who holds each, granting by hand, revoking, and where
 * each holding stands, worked out from its grants.
 *
 * It answers another part that keeps a list of one certification's holders through
 * {@see CertificationRepository}, as a program keeps its instructors (CERT-11). It resolves the path
 * parameters `certificationId` and `certificationHoldingId`; answers which records a holding may be limited to as a program, since a limit to a program is what reaches the certifications a
 * program grants or refreshes; registers its holder of references to people, so a merge moves a person's
 * holdings; adds the include `certificationHoldings` to a person's read; gives the certification lines of a person's activity; declares the notices of a grant, a
 * revocation, renewal opening, the end coming soon and the end passed; and schedules the daily job that
 * announces those three moments, at nine in the morning in the organization's time zone. It answers what
 * a session's attendance asks of certifications ({@see ClassCertifications}) with {@see ClassGrants}. Its
 * operations are in `routes/api/certifications.php`.
 */
final class CertificationsServiceProvider extends ServiceProvider
{
    /**
     * Answer another part that keeps a list of a certification's holders, such as a program's instructors,
     * what a session's attendance asks of certifications, what another part reads of the certifications a
     * person holds, and what the holdings that count give as a source of permissions; and keep one answer
     * of whether a certification says it requires an identity check yet, and of whether it keeps what it
     * carries yet, for the process.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PersonRequirementsInclude::class);
        $this->app->singleton(CertificationRepository::class, HandGrants::class);
        $this->app->singleton(ClassCertifications::class, ClassGrants::class);
        $this->app->singleton(GrantedCertifications::class, GrantedCertificationReader::class);
        // Made at its first use, not when artisan lists its commands: the permissions part's holdings take it, and
        // the organization's today it reads needs the settings, which a machine with no master key yet cannot read.
        $this->app->singleton(CertificationSources::class, static fn (Application $app): CertificationSources => (new \ReflectionClass(CertificationSources::class))
            ->newLazyGhost(static function (CertificationSources $sources) use ($app): void {
                $app->call([$sources, '__construct']);
            }));
        $this->app->singleton(CertificationGrantSources::class, CertificationSources::class);
        $this->app->singleton(PermissionsColumns::class);
        $this->app->singleton(CarriedPermissionGrants::class);
        $this->app->singleton(CertificationActivitySource::class);
        $this->app->singleton(CertificationResources::class);
        $this->app->singleton(CertificationHoldings::class);
        $this->app->singleton(CertificationLimits::class);
        $this->app->singleton(CertificationList::class);
        $this->app->singleton(CertificationMoments::class);
        $this->app->singleton(CertificationPermissions::class);
        $this->app->singleton(CertificationReferenceHolder::class);
        $this->app->singleton(CertificationReferences::class);
        $this->app->singleton(CertificationRefreshers::class);
        $this->app->singleton(CertificationRequirements::class);
        $this->app->singleton(CertificationStatuses::class);
        $this->app->singleton(Certifications::class);
        $this->app->singleton(CertificationsSearchSource::class);
        $this->app->singleton(ClassGrants::class);
        $this->app->singleton(HandGrants::class);
        $this->app->singleton(GrantedCertificationReader::class);
        $this->app->singleton(HolderOfCertificationHook::class);
        $this->app->singleton(HolderOfCertificationMoment::class);
        $this->app->singleton(OnboardingReads::class);
        $this->app->singleton(PermissionsChangedToSystemAdmins::class);
        $this->app->singleton(PersonCertificationHoldingsInclude::class);
        $this->app->singleton(CertificationHoldingsInclude::class);
        $this->app->singleton(PersonRequirementsReader::class);
        $this->app->singleton(RequirementOverrides::class);
        $this->app->singleton(Requirements::class);
        $this->app->singleton(RequirementsMet::class);
    }

    /**
     * Add the path parameters with their records' answers, the name a refusal gives a certification, the limit's records, the holder, the activity source, the search source and the notices.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(CertificationDocument::class, CertificationPermission::class);
        // A requirement is named by the certification or the area that holds it.
        $recordNames->addNamedBy(Requirement::class, $recordNames->byReference(Requirement::class, 'certification_id', 'area_id'));
        $this->app->make(AuditRecordNames::class)->add(Certification::class);
        // A holding is named by its person and its certification, and a grant through the holding it grants.
        $this->app->make(AuditRecordNames::class)->addNamedBy(CertificationHolding::class, $this->app->make(AuditRecordNames::class)->joining(CertificationHolding::class, 'person_id', ': ', 'certification_id'));
        $this->app->make(AuditRecordNames::class)->addThroughParent(CertificationGrant::class);
        $paths = $this->app->make(PathRecords::class);
        foreach (['certificationId', 'certificationHoldingId'] as $parameter) {
            $paths->register($parameter, fn (): PathRecordResolver => $this->app->make(CertificationPathResolver::class, ['parameter' => $parameter]));
        }
        $paths->registerResource('certificationId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'certificationId', Certification::class, ReadCertification::class, fn (Certification $certification, Caller $caller): CertificationResource => $this->app->make(CertificationResources::class)->certification($certification, $caller, true)));
        $paths->registerResource('certificationHoldingId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'certificationHoldingId', CertificationHolding::class, ReadCertificationHolding::class, fn (CertificationHolding $holding, Caller $caller): HoldingResource => $this->app->make(CertificationResources::class)->holding($holding, $caller)));
        $this->app->make(RecordNames::class)->add('certificationId', fn (string $id): ?string => $this->app->make(Certifications::class)->record($id)?->name);
        $this->app->make(GrantLimitRecords::class)->add(HoldingLimitType::Program, fn (string $id): bool => $this->app->make(Programs::class)->record($id) !== null);
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(CertificationReferenceHolder::class));
        $this->app->make(RecordIncludes::class)->add(PersonInclude::CertificationHoldings, fn (): RecordInclude => $this->app->make(PersonCertificationHoldingsInclude::class));
        $this->app->make(RecordIncludes::class)->add(CertificationInclude::Holdings, fn (): RecordInclude => $this->app->make(CertificationHoldingsInclude::class));
        $this->app->make(ActivitySources::class)->add(ActivityType::Certification, fn (): ActivitySource => $this->app->make(CertificationActivitySource::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Certifications, fn (): SearchSource => $this->app->make(CertificationsSearchSource::class));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (CertificationNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(SchedulableJobs::class)->register(AnnounceCertificationMoments::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(AnnounceCertificationMoments::class)->name(AnnounceCertificationMoments::key())->dailyAt('09:00')
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
        $this->app->make(RecordIncludes::class)->add(PersonInclude::Requirements, fn (): RecordInclude => $this->app->make(PersonRequirementsInclude::class));
    }
}
