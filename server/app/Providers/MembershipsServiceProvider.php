<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Memberships\MembershipImportFreshness;
use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Metrics\MetricSource;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\QueueReader;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Catalogue\SearchGroup;
use App\Jobs\Memberships\AnnounceStandingChanges;
use App\Models\Memberships\Membership;
use App\Services\Memberships\MembershipAnnouncements;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipMetrics;
use App\Services\Memberships\MembershipNotices;
use App\Services\Memberships\MembershipPathResolver;
use App\Services\Memberships\MembershipReferenceHolder;
use App\Services\Memberships\MembershipService;
use App\Services\Memberships\NoMembershipImportFreshness;
use App\Services\Memberships\PlanPathResolver;
use App\Services\Memberships\PlanSearchSource;
use App\Services\Memberships\PlanService;
use App\Services\Memberships\StandingService;
use App\Services\Metrics\MetricSources;
use App\Services\Queues\Facts\Leaving;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Api\PathRecords;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Audit\PersonRecordReferences;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Search\SearchSources;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The memberships part (docs/design.md MEM-3, MEM-6, MEM-11, MIG-14, MIG-25): plans, memberships
 * and their paid spans, standing derived for any moment, and the announcement of what the
 * dates make true, daily as the organization's day turns.
 *
 * It binds the writer and the standing by the contracts later parts call, resolves the path parameters
 * `planId` and `membershipId`, registers its holder of references to people for a merge and the notices of a
 * membership canceled and kept, adds its metrics of standing, and registers and schedules its announcing job.
 */
final class MembershipsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's contracts and services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(MembershipDays::class);
        $this->app->singleton(PlanService::class);
        $this->app->singleton(StandingService::class);
        $this->app->singleton(MembershipStandings::class, StandingService::class);
        $this->app->singleton(MembershipAnnouncements::class);
        $this->app->singletonIf(MembershipImportFreshness::class, NoMembershipImportFreshness::class);
        $this->app->singleton(MembershipService::class);
        $this->app->singleton(Memberships::class, MembershipService::class);
    }

    /**
     * Resolve the part's path parameters, register its holder, its record's person fields and its job,
     * and schedule the job.
     */
    public function boot(): void
    {
        $this->app->make(SearchSources::class)->add(SearchGroup::Plans, fn (): SearchSource => $this->app->make(PlanSearchSource::class));
        $this->app->make(MetricSources::class)->add(fn (): MetricSource => $this->app->make(MembershipMetrics::class));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('planId', fn (): PathRecordResolver => $this->app->make(PlanPathResolver::class));
        $paths->register('membershipId', fn (): PathRecordResolver => $this->app->make(MembershipPathResolver::class));

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(MembershipReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(Membership::class);
        $this->app->make(PersonRecordReferences::class)->add(Membership::class);
        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::Leaving, 'Leaving', [QueueKey::Leaving->startingRole()], fn (): QueueReader => $this->app->make(Leaving::class)));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (MembershipNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(SchedulableJobs::class)->register(AnnounceStandingChanges::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(AnnounceStandingChanges::class)->name(AnnounceStandingChanges::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
    }
}
