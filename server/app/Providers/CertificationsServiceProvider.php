<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\Certifications\CertificationGrants;
use App\Contracts\Certifications\ClassCertifications;
use App\Contracts\Certifications\HeldCertifications;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Permissions\HeldCertificationSources;
use App\Contracts\Search\SearchSource;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\People\PersonInclude;
use App\Http\Controllers\Api\Certifications\ReadCertification;
use App\Http\Controllers\Api\Certifications\ReadCertificationHolding;
use App\Http\Resources\Certifications\Certification as CertificationAnswer;
use App\Http\Resources\Certifications\CertificationHolding as HoldingAnswer;
use App\Jobs\Certifications\AnnounceCertificationMoments;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Services\Activity\ActivitySources;
use App\Services\Certifications\CertificationActivitySource;
use App\Services\Certifications\CertificationAnswers;
use App\Services\Certifications\CertificationNotices;
use App\Services\Certifications\CertificationPathResolver;
use App\Services\Certifications\CertificationReferenceHolder;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CertificationSources;
use App\Services\Certifications\CertificationsSearchSource;
use App\Services\Certifications\ClassGrants;
use App\Services\Certifications\CourseChannelRemovalColumn;
use App\Services\Certifications\HandGrants;
use App\Services\Certifications\HeldCertificationReader;
use App\Services\Certifications\IdentityCheckColumn;
use App\Services\Certifications\PermissionsColumns;
use App\Services\Certifications\PersonCertificationHoldingsInclude;
use App\Services\Courses\Courses;
use App\Services\Includes\RecordIncludes;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Api\Caller;
use App\Support\Api\LockedRowAnswer;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\RecordNames;
use App\Support\People\PersonReferenceHolders;
use App\Support\Permissions\HoldingLimitRecords;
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
 * {@see CertificationGrants}, as a course keeps its instructors (CERT-11). It resolves the path
 * parameters `certificationId` and `certificationHoldingId`; answers which records a holding may be limited to as a course, since a limit to a course is what reaches the certifications a
 * course grants or refreshes; registers its holder of references to people, so a merge moves a person's
 * holdings; adds the include `certificationHoldings` to a person's read; gives the certification lines of a person's activity; declares the notices of a grant, a
 * revocation, renewal opening, the end coming soon and the end passed; and schedules the daily job that
 * announces those three moments, at nine in the morning in the organization's time zone. It answers what
 * a class's attendance asks of certifications ({@see ClassCertifications}) with {@see ClassGrants}. Its
 * operations are in `routes/api/certifications.php`.
 */
final class CertificationsServiceProvider extends ServiceProvider
{
    /**
     * Answer another part that keeps a list of a certification's holders, such as a course's instructors,
     * what a class's attendance asks of certifications, what another part reads of the certifications a
     * person holds, and what the holdings that count give as a source of permissions; and keep one answer
     * of whether a certification says it requires an identity check yet, and of whether it keeps what it
     * carries yet, for the process.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(CertificationGrants::class, HandGrants::class);
        $this->app->singleton(ClassCertifications::class, ClassGrants::class);
        $this->app->singleton(HeldCertifications::class, HeldCertificationReader::class);
        // Made at its first use, not when artisan lists its commands: the permissions part's holdings take it, and
        // the organization's today it reads needs the settings, which a machine with no master key yet cannot read.
        $this->app->singleton(CertificationSources::class, static fn (Application $app): CertificationSources => (new \ReflectionClass(CertificationSources::class))
            ->newLazyGhost(static function (CertificationSources $sources) use ($app): void {
                $app->call([$sources, '__construct']);
            }));
        $this->app->singleton(HeldCertificationSources::class, CertificationSources::class);
        $this->app->singleton(IdentityCheckColumn::class);
        $this->app->singleton(CourseChannelRemovalColumn::class);
        $this->app->singleton(PermissionsColumns::class);
    }

    /**
     * Add the path parameters with their records' answers, the name a refusal gives a certification, the limit's records, the holder, the activity source, the search source and the notices.
     */
    public function boot(): void
    {
        $paths = $this->app->make(PathRecords::class);
        foreach (['certificationId', 'certificationHoldingId'] as $parameter) {
            $paths->register($parameter, fn (): PathRecordResolver => $this->app->make(CertificationPathResolver::class, ['parameter' => $parameter]));
        }
        $paths->registerAnswer('certificationId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'certificationId', Certification::class, ReadCertification::class, fn (Certification $certification, Caller $caller): CertificationAnswer => $this->app->make(CertificationAnswers::class)->certification($certification, $caller, true)));
        $paths->registerAnswer('certificationHoldingId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'certificationHoldingId', CertificationHolding::class, ReadCertificationHolding::class, fn (CertificationHolding $holding, Caller $caller): HoldingAnswer => $this->app->make(CertificationAnswers::class)->holding($holding, $caller)));
        $this->app->make(RecordNames::class)->add('certificationId', fn (string $id): ?string => $this->app->make(Certifications::class)->record($id)?->name);
        $this->app->make(HoldingLimitRecords::class)->add(HoldingLimitType::Course, fn (string $id): bool => $this->app->make(Courses::class)->record($id) !== null);
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(CertificationReferenceHolder::class));
        $this->app->make(RecordIncludes::class)->add(PersonInclude::CertificationHoldings, fn (): RecordInclude => $this->app->make(PersonCertificationHoldingsInclude::class));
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
    }
}
