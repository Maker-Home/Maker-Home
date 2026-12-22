<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\AccessPlans;
use App\Contracts\Activity\ActivitySource;
use App\Contracts\Authorizer;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\Memberships\FreeMonths;
use App\Contracts\Memberships\GraceExtensions;
use App\Contracts\Memberships\MembershipImportFreshness;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Memberships\TermPlans;
use App\Contracts\Metrics\MetricSource;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Search\SearchSource;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\SettingGroup;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Controllers\Api\Memberships\ReadPlan;
use App\Http\Resources\Memberships\Plan as PlanResource;
use App\Jobs\Memberships\AnnounceStatusChanges;
use App\Jobs\Memberships\ApplyScheduledPlanChanges;
use App\Jobs\Memberships\StartFirstTerms;
use App\Listeners\Memberships\StartFirstTermOnProgramCompleted;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipInvitation;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\Memberships\PlanArea;
use App\Models\Memberships\PlanGracePeriod;
use App\Models\Memberships\PlanHoursPeriod;
use App\Models\Payments\Charge;
use App\Services\Activity\ActivitySources;
use App\Services\Audit\AuditRecordNames;
use App\Services\Joining\MembershipJoins;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\BillerReasonColumn;
use App\Services\Memberships\ContinuousStatus;
use App\Services\Memberships\EndedMembershipColumn;
use App\Services\Memberships\FirstTermGiveBacks;
use App\Services\Memberships\FirstTermNotices;
use App\Services\Memberships\FirstTerms;
use App\Services\Memberships\FirstTermStarts;
use App\Services\Memberships\FreeMonthCounts;
use App\Services\Memberships\FreeMonthGrantPathResolver;
use App\Services\Memberships\FreeMonthGrantRecordResource;
use App\Services\Memberships\FreeMonthGrantResources;
use App\Services\Memberships\FreeMonthNotices;
use App\Services\Memberships\FreeMonthService;
use App\Services\Memberships\GraceExtensionService;
use App\Services\Memberships\GraceExtensionsTable;
use App\Services\Memberships\GraceExtensionViews;
use App\Services\Memberships\GraceExtensionWriter;
use App\Services\Memberships\MembershipAccessPlans;
use App\Services\Memberships\MembershipActivitySource;
use App\Services\Memberships\MembershipAnnouncements;
use App\Services\Memberships\MembershipCoverage;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipInvitationLinks;
use App\Services\Memberships\MembershipInvitationPathResolver;
use App\Services\Memberships\MembershipInvitationRecordResource;
use App\Services\Memberships\MembershipInvitations;
use App\Services\Memberships\MembershipListVisibility;
use App\Services\Memberships\MembershipMetrics;
use App\Services\Memberships\MembershipNotices;
use App\Services\Memberships\MembershipPathResolver;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\MembershipPlans;
use App\Services\Memberships\MembershipRecordResource;
use App\Services\Memberships\MembershipReferenceHolder;
use App\Services\Memberships\MembershipService;
use App\Services\Memberships\MembershipStatusService;
use App\Services\Memberships\NoMembershipImportFreshness;
use App\Services\Memberships\PeriodCorrections;
use App\Services\Memberships\PlanAccessLimits;
use App\Services\Memberships\PlanChangeNotices;
use App\Services\Memberships\PlanChangePaidLines;
use App\Services\Memberships\PlanChangePathResolver;
use App\Services\Memberships\PlanListVisibility;
use App\Services\Memberships\PlanPathResolver;
use App\Services\Memberships\PlanPeople;
use App\Services\Memberships\PlanPeopleNotices;
use App\Services\Memberships\PlanPeopleReader;
use App\Services\Memberships\PlanPlaces;
use App\Services\Memberships\PlanResources;
use App\Services\Memberships\PlanSearchSource;
use App\Services\Memberships\PlanService;
use App\Services\Memberships\PresentTerms;
use App\Services\Memberships\ScheduledPlanChanges;
use App\Services\Memberships\StatusCandidates;
use App\Services\Memberships\TermLineDays;
use App\Services\Metrics\MetricSources;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Services\Tasks\Details\MembersWithoutAccessYet;
use App\Support\Api\Caller;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Audit\PersonRecordReferences;
use App\Support\Hooks\HookListeners;
use App\Support\Memberships\GraceExtensionSettings;
use App\Support\Memberships\MembershipSettings;
use App\Support\Memberships\PlanPeopleSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Payments\ChargeFollowUps;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\Stubs\SinglePurposeLinkTypes;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The memberships part (docs/design.md MEM-3, MEM-6, MEM-11, MIG-14, MIG-25): plans, memberships
 * and their paid spans, standing derived for any moment, and the announcement of what the
 * dates make true, daily as the organization's day turns.
 *
 * It also keeps a plan's other people: the invitations, their link and their path parameter
 * `membershipInvitationId`, the setting of how long one waits, and the notices of an invitation, its answer
 * and a person taken off a plan.
 *
 * It binds the writer and the standing by the contracts later parts call, the plan a term is billed at
 * ({@see TermPlans}) to the plan on the day the term begins, as the changes of plan make it, and the
 * admins' extensions of a membership's grace ({@see GraceExtensions}) to its own record of them, the free
 * months of memberships ({@see FreeMonths}) to their one writer, and what a
 * person's plans grant at a moment, which the access decision reads ({@see AccessPlans}). It resolves the
 * path parameters `planId`, `membershipId`, `planChangeId` and `freeMonthGrantId`, registers its holder of references to people
 * for a merge and the notices of a membership canceled and kept, of a change of plan that failed and of free
 * months given, adds
 * its metrics of standing and its lines of a person's activity, registers the handler of a change's charge
 * line paid in full and what follows a charge of the origin `membershipChange`, and registers and schedules
 * its three daily jobs: the one that announces changes of standing, the one that applies scheduled
 * changes of plan and the one that starts the first terms that waited for a program and are due. It declares
 * the setting of the limit on the first term's start, the notice of a first term started, the listener of
 * `certification.granted` that starts a first term when its holder completes the plan's program, and the task
 * list Members without access yet (MEM-24).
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
        $this->app->singleton(MembershipStatusService::class);
        $this->app->singleton(MembershipStatuses::class, MembershipStatusService::class);
        $this->app->singleton(AccessPlans::class, MembershipAccessPlans::class);
        $this->app->singleton(MembershipAnnouncements::class);
        $this->app->singletonIf(MembershipImportFreshness::class, NoMembershipImportFreshness::class);
        $this->app->singleton(BillerReasonColumn::class);
        $this->app->singleton(MembershipService::class);
        $this->app->singleton(MembershipRepository::class, MembershipService::class);
        $this->app->singleton(MembershipPlans::class);
        $this->app->singleton(TermPlans::class, MembershipPlans::class);
        $this->app->singleton(MembershipPlanChanges::class);
        $this->app->singleton(EndedMembershipColumn::class);
        $this->app->singleton(GraceExtensionsTable::class);
        $this->app->singleton(GraceExtensionService::class);
        $this->app->singleton(GraceExtensions::class, GraceExtensionService::class);
        $this->app->singleton(GraceExtensionWriter::class);
        $this->app->singleton(FreeMonthService::class);
        $this->app->singleton(FreeMonths::class, FreeMonthService::class);
        $this->app->singleton(ContinuousStatus::class);
        $this->app->singleton(FirstTermGiveBacks::class);
        $this->app->singleton(FirstTermNotices::class);
        $this->app->singleton(FirstTermStarts::class);
        $this->app->singleton(FirstTerms::class);
        $this->app->singleton(FreeMonthCounts::class);
        $this->app->singleton(FreeMonthGrantResources::class);
        $this->app->singleton(FreeMonthGrantPathResolver::class);
        $this->app->singleton(FreeMonthNotices::class);
        $this->app->singleton(GraceExtensionViews::class);
        $this->app->singleton(MembershipAccessPlans::class);
        $this->app->singleton(MembershipActivitySource::class);
        $this->app->singleton(MembershipCoverage::class);
        $this->app->singleton(MembershipInvitationLinks::class);
        $this->app->singleton(MembershipInvitationPathResolver::class);
        $this->app->singleton(MembershipInvitations::class);
        $this->app->singleton(MembershipListVisibility::class);
        $this->app->singleton(MembershipMetrics::class);
        $this->app->singleton(MembershipNotices::class);
        $this->app->singleton(MembershipPathResolver::class);
        $this->app->singleton(MembershipReferenceHolder::class);
        $this->app->singleton(NoMembershipImportFreshness::class);
        $this->app->singleton(PeriodCorrections::class);
        $this->app->singleton(PlanAccessLimits::class);
        $this->app->singleton(PlanResources::class);
        $this->app->singleton(PlanChangeNotices::class);
        $this->app->singleton(PlanChangePaidLines::class);
        $this->app->singleton(PlanChangePathResolver::class);
        $this->app->singleton(PlanListVisibility::class);
        $this->app->singleton(PlanPathResolver::class);
        $this->app->singleton(PlanPeople::class);
        $this->app->singleton(PlanPeopleNotices::class);
        $this->app->singleton(PlanPeopleReader::class);
        $this->app->singleton(PlanPlaces::class);
        $this->app->singleton(PlanSearchSource::class);
        $this->app->singleton(PresentTerms::class);
        $this->app->singleton(ScheduledPlanChanges::class);
        $this->app->singleton(StatusCandidates::class);
        $this->app->singleton(TermLineDays::class);
        $this->app->singleton(FreeMonthGrantRecordResource::class);
        $this->app->singleton(MembershipInvitationRecordResource::class);
    }

    /**
     * Resolve the part's path parameters, register its holder, its record's person fields and its job,
     * and schedule the job.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A correction to a paid period is named by the period's membership.
        $recordNames->addNamedBy(MembershipPeriodCorrection::class, $recordNames->byWayOf(MembershipPeriodCorrection::class, 'membership_period_id', 'membership_id'));
        $recordNames->addThroughParent(FreeMonthGrant::class, GraceExtension::class, MembershipInvitation::class, MembershipPlanChange::class, PlanArea::class, PlanGracePeriod::class, PlanHoursPeriod::class);
        $this->app->make(AuditRecordNames::class)->add(Plan::class);
        // A membership is named by its person and its plan, and a paid period through its membership.
        $this->app->make(AuditRecordNames::class)->addNamedBy(Membership::class, $this->app->make(AuditRecordNames::class)->joining(Membership::class, 'person_id', ': ', 'plan_id'));
        $this->app->make(AuditRecordNames::class)->addThroughParent(MembershipPeriod::class);
        $this->app->make(SearchSources::class)->add(SearchGroup::Plans, fn (): SearchSource => $this->app->make(PlanSearchSource::class));
        $this->app->make(MetricSources::class)->add(fn (): MetricSource => $this->app->make(MembershipMetrics::class));
        $this->app->make(ActivitySources::class)->add(ActivityType::Membership, fn (): ActivitySource => $this->app->make(MembershipActivitySource::class));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('planId', fn (): PathRecordResolver => $this->app->make(PlanPathResolver::class));
        $paths->register('membershipId', fn (): PathRecordResolver => $this->app->make(MembershipPathResolver::class));
        $paths->register('planChangeId', fn (): PathRecordResolver => $this->app->make(PlanChangePathResolver::class));
        $paths->register('membershipInvitationId', fn (): PathRecordResolver => $this->app->make(MembershipInvitationPathResolver::class));
        $paths->register(FreeMonthGrantRecordResource::PARAMETER, fn (): PathRecordResolver => $this->app->make(FreeMonthGrantPathResolver::class));
        $paths->registerResource(MembershipRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(MembershipRecordResource::class));
        $paths->registerResource(MembershipInvitationRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(MembershipInvitationRecordResource::class));
        $paths->registerResource(FreeMonthGrantRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(FreeMonthGrantRecordResource::class));
        // A plan is answered as its read answers it: to a caller who may not view every plan, only one joined online.
        $paths->registerResource('planId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'planId', Plan::class, ReadPlan::class, fn (Plan $plan, Caller $caller): ?PlanResource => MembershipJoins::joinsOnline($plan) || $this->app->make(Authorizer::class)->checkOperation($caller, Permission::MembersPlanView) === true ? $this->app->make(PlanResources::class)->one($plan) : null));

        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::MembershipInvitation, fn (string $id): ?LinkSubject => $this->app->make(MembershipInvitationLinks::class)->subject($id));
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::MembershipInvitation, fn (string $id): bool => $this->app->make(MembershipInvitationLinks::class)->stands($id));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach ([...PlanPeopleSettings::declarations(), ...GraceExtensionSettings::declarations(), ...MembershipSettings::declarations()] as $declaration) {
            $settings->declare($declaration, SettingGroup::OpsSettings);
        }
        foreach (MembershipSettings::checks() as $name => $check) {
            $this->app->make(SettingChecks::class)->add($name, $check);
        }
        $this->app->make(SettingChecks::class)->add(PlanPeopleSettings::INVITATION_SECONDS, SettingChecks::atLeast(3_600));
        $this->app->make(SettingChecks::class)->add(GraceExtensionSettings::MOST_DAYS, SettingChecks::atLeast(1));

        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::PlanChangeCharge, fn (): PaidLineHandler => $this->app->make(PlanChangePaidLines::class));
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::MembershipChange, function (Charge $charge): void {
            $this->app->make(MembershipPlanChanges::class)->chargeEnded($charge);
        });

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(MembershipReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(Membership::class);
        $this->app->make(PersonRecordReferences::class)->add(Membership::class);

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...MembershipNotices::entries(), ...PlanChangeNotices::entries(), ...PlanPeopleNotices::entries(), ...FreeMonthNotices::entries(), ...FirstTermNotices::entries()] as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(SchedulableJobs::class)->register(AnnounceStatusChanges::class);
        $this->app->make(SchedulableJobs::class)->register(ApplyScheduledPlanChanges::class);
        $this->app->make(SchedulableJobs::class)->register(StartFirstTerms::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $zone = $this->app->make(ScheduledJobEvents::class)->organizationTimeZone();
            $schedule->job(AnnounceStatusChanges::class)->name(AnnounceStatusChanges::key())->daily()->timezone($zone);
            $schedule->job(ApplyScheduledPlanChanges::class)->name(ApplyScheduledPlanChanges::key())->daily()->timezone($zone);
            $schedule->job(StartFirstTerms::class)->name(StartFirstTerms::key())->daily()->timezone($zone);
        });

        // A first term that waits for a program starts when its holder completes it (MEM-24).
        $this->app->make(HookListeners::class)->listen(StartFirstTermOnProgramCompleted::HOOK, StartFirstTermOnProgramCompleted::class);
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::MembersWithoutAccessYet, 'Members without access yet', [TaskListKey::MembersWithoutAccessYet->startingRole()], fn (): TaskListReader => $this->app->make(MembersWithoutAccessYet::class)));
    }
}
