<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Authorizer;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\People\PersonRepository;
use App\Contracts\PeopleSets\PeopleSet;
use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Permissions\FieldsShownByRole;
use App\Contracts\Permissions\GrantsCache;
use App\Contracts\Permissions\KeyOperationAuthorization;
use App\Contracts\Permissions\KeyPermissions;
use App\Contracts\Permissions\LimitedAuthorization;
use App\Contracts\Permissions\ListAuthorization;
use App\Contracts\Permissions\PathPersonIds;
use App\Contracts\Permissions\PeopleAuthorization;
use App\Contracts\Permissions\ProgramFieldDecider;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\Permissions\RoleGrants;
use App\Contracts\Permissions\RoleRequirements;
use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Contracts\Permissions\StatusPermissions;
use App\Contracts\Permissions\StudentAuthorization;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\Permissions\TaughtRecords;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\SettingGroup;
use App\Jobs\Permissions\AnnounceEndedRoles;
use App\Jobs\Permissions\AnnounceStoppedSystemAdmins;
use App\Listeners\Permissions\MakeStartingRoles;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Permissions\RoleNeededCertification;
use App\Models\Permissions\RolePermission;
use App\Services\Audit\AuditRecordNames;
use App\Services\PeopleSets\CertificationHolders;
use App\Services\PeopleSets\CompletedProgram;
use App\Services\PeopleSets\Instructors;
use App\Services\PeopleSets\MembersInGoodStanding;
use App\Services\PeopleSets\MembersInGoodStandingOrGrace;
use App\Services\PeopleSets\MembersOnPlan;
use App\Services\PeopleSets\PeopleStatusReader;
use App\Services\PeopleSets\ProgramRegistrants;
use App\Services\PeopleSets\RoleHolders;
use App\Services\PeopleSets\SessionMembers;
use App\Services\PeopleSets\SessionRegistrants;
use App\Services\Permissions\CertificationSourceResources;
use App\Services\Permissions\GrantsMemo;
use App\Services\Permissions\GrantUses;
use App\Services\Permissions\KeyMakerGrantsMemo;
use App\Services\Permissions\NeededCertificationStoppedReceivers;
use App\Services\Permissions\PeopleMemo;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\PermissionKeyPathResolver;
use App\Services\Permissions\PersonMentions;
use App\Services\Permissions\PersonReads;
use App\Services\Permissions\ProgramListsMemo;
use App\Services\Permissions\RecordPermissions;
use App\Services\Permissions\RoleAnnouncements;
use App\Services\Permissions\RoleGrantPathResolver;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleNeeds;
use App\Services\Permissions\RoleNotices;
use App\Services\Permissions\RolePathResolver;
use App\Services\Permissions\RoleRecordResource;
use App\Services\Permissions\RoleSearchSource;
use App\Services\Permissions\RoleService;
use App\Services\Permissions\RolesReferenceHolder;
use App\Services\Permissions\ShellAccessReferenceHolder;
use App\Services\Permissions\StartingRoleSeeder;
use App\Services\Permissions\StudentsMemo;
use App\Support\Api\Caller;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\RecordNames;
use App\Support\People\PersonReferenceHolders;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Permissions\GrantLimitRecords;
use App\Support\Permissions\NoKeyPermissions;
use App\Support\Permissions\NoScopeSubjectResolver;
use App\Support\Permissions\RecordsUnderSubjects;
use App\Support\Permissions\ShellAccessSettings;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * The permissions part (docs/design.md section 13.3, PRM-1 to PRM-11, PRM-14, PRM-15): the one permission
 * function, the roles and who holds them, and the starting roles, made after the migrations of an
 * install have run.
 *
 * The permission function is bound for the whole server, and Laravel's gate is pointed at it: every
 * `can`, `authorize` and `@can` is answered by it, with a permission key as the ability and the record
 * as the first argument, and it always answers, so no policy and no gate definition is ever reached. A
 * check that names no record, or names something that is not one, is answered yes only for a caller who
 * holds the permission for every record. The
 * gate asks no guard for a user: the caller is the one the API layer identified on the request.
 * What a key alone was given is the integration keys part's to bind, and until it binds its own a key
 * holds nothing. Whether a role's powers are live is the second factor part's alone (SEC-21): nothing
 * here stands in for it, so without that part's binding the permission function cannot be made and
 * nothing is allowed. The part resolves the path parameters `roleId`, `roleGrantId` and
 * `permissionKey`, moves its references to a person in a merge, and declares the list of who may have a
 * shell on the server ({@see ShellAccessSettings}).
 *
 * It also holds what later parts add to: the sets of people, with the four it answers itself
 * ({@see PeopleSets}); the records a holding can be limited to, by type ({@see GrantLimitRecords});
 * and what is under a scoped token's subject ({@see RecordsUnderSubjects}). The subject of a scoped token
 * is the sign-in part's to bind, and until it does no token has one ({@see NoScopeSubjectResolver}).
 */
final class PermissionsServiceProvider extends ServiceProvider
{
    /**
     * Bind the permission function, the part's services and the stand-in for what a key was given.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(KeyMakerGrantsMemo::class);
        $this->app->singleton(GrantsMemo::class);
        $this->app->singleton(GrantsCache::class, GrantsMemo::class);
        $this->app->singleton(ProgramListsMemo::class);
        $this->app->singleton(StudentsMemo::class);
        $this->app->singleton(PeopleMemo::class);
        $this->app->singleton(GrantUses::class);
        $this->app->singleton(RoleGrantReader::class);
        $this->app->singleton(RoleGrants::class, RoleGrantReader::class);
        $this->app->singleton(RoleService::class);
        $this->app->singleton(RoleGrantService::class);
        $this->app->singleton(RoleAnnouncements::class);
        $this->app->singleton(RoleNeeds::class);
        $this->app->singleton(RoleRequirements::class, RoleNeeds::class);
        $this->app->singleton(SystemAdmins::class, RoleGrantService::class);
        $this->app->singleton(PermissionFunction::class);
        $this->app->singleton(Authorizer::class, PermissionFunction::class);
        $this->app->singleton(FieldsShownByRole::class, PermissionFunction::class);
        $this->app->singleton(BatchVisibility::class, PermissionFunction::class);
        $this->app->singleton(PeopleAuthorization::class, PermissionFunction::class);
        $this->app->singleton(KeyOperationAuthorization::class, PermissionFunction::class);
        $this->app->singleton(PathPersonIds::class, PermissionFunction::class);
        $this->app->singleton(RecordAuthorization::class, PermissionFunction::class);
        $this->app->singleton(LimitedAuthorization::class, PermissionFunction::class);
        $this->app->singleton(ListAuthorization::class, PermissionFunction::class);
        $this->app->singleton(StatusPermissions::class, PermissionFunction::class);
        $this->app->singleton(TaughtRecords::class, PermissionFunction::class);
        $this->app->singleton(ProgramFieldDecider::class, PermissionFunction::class);
        $this->app->singleton(StudentAuthorization::class, PermissionFunction::class);
        // Bound, so the answer writer, which takes it where it may, is given it and asks it of a person read whole.
        $this->app->singleton(PersonReads::class);
        $this->app->singletonIf(KeyPermissions::class, NoKeyPermissions::class);
        $this->app->singletonIf(ScopeSubjectResolver::class, NoScopeSubjectResolver::class);
        $this->app->singleton(RecordsUnderSubjects::class);
        $this->app->singleton(GrantLimitRecords::class);
        $this->app->singleton(PeopleSets::class);
        // The gate answers from the caller the API layer identified, never from Laravel's signed-in user.
        $this->app->extend(GateContract::class, static fn (GateContract $gate): GateContract => $gate->forUser(null));
        $this->app->singleton(CertificationSourceResources::class);
        $this->app->singleton(RoleGrantPathResolver::class);
        $this->app->singleton(NeededCertificationStoppedReceivers::class);
        $this->app->singleton(NoKeyPermissions::class);
        $this->app->singleton(NoScopeSubjectResolver::class);
        $this->app->singleton(PermissionKeyPathResolver::class);
        $this->app->singleton(PersonMentions::class);
        $this->app->singleton(RecordPermissions::class);
        $this->app->singleton(RolePathResolver::class);
        $this->app->singleton(RoleSearchSource::class);
        $this->app->singleton(RolesReferenceHolder::class);
        $this->app->singleton(ShellAccessReferenceHolder::class);
        $this->app->singleton(StartingRoleSeeder::class);
        $this->app->singleton(CertificationHolders::class);
        $this->app->singleton(CompletedProgram::class);
        $this->app->singleton(ProgramRegistrants::class);
        $this->app->singleton(SessionMembers::class);
        $this->app->singleton(SessionRegistrants::class);
        $this->app->singleton(Instructors::class);
        $this->app->singleton(MembersInGoodStanding::class);
        $this->app->singleton(MembersInGoodStandingOrGrace::class);
        $this->app->singleton(MembersOnPlan::class);
        $this->app->singleton(RoleHolders::class);
        $this->app->singleton(PeopleStatusReader::class);
        $this->app->singleton(RoleRecordResource::class);
    }

    /**
     * Point the gate at the permission function, resolve the part's path parameters and register the role's
     * answer a write's If-Match is compared with, register the part's holder of references to people, make the starting roles after every run of migrations, forget the people the permission function keeps when a person is saved, forget what the makers of keys hold at the end of every request and job and on every change it was read from, and
     * register and schedule the job that announces the holdings that reached their end.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(RoleNeededCertification::class);
        $this->app->make(AuditRecordNames::class)->add(Role::class);
        $this->app->make(AuditRecordNames::class)->addThroughParent(RolePermission::class, RoleGrant::class);
        $this->app->make(SearchSources::class)->add(SearchGroup::Roles, fn (): SearchSource => $this->app->make(RoleSearchSource::class));

        // A notice to the board names a role by its name, with its id beside it (D127).
        $this->app->make(RecordNames::class)->add('roleId', fn (string $id): ?string => $this->app->make(RoleService::class)->find($id)?->name);
        Gate::before(function (mixed $user, string $ability, array $arguments = []): bool {
            $permission = Permission::tryFrom($ability);
            if ($permission === null) {
                return false;
            }
            try {
                $caller = Caller::of($this->app->make(Request::class));
            } catch (\LogicException) {
                $caller = Caller::nobody();
            }
            $authorizer = $this->app->make(Authorizer::class);
            $record = $arguments[0] ?? null;

            // With no record to ask about, only a yes for every record will do: a relationship reaches nothing.
            return is_object($record) ? $authorizer->checkRecord($caller, $permission, $record) === true : $authorizer->checkAllRecords($caller, $permission) === true;
        });

        $paths = $this->app->make(PathRecords::class);
        $paths->register('roleId', fn (): PathRecordResolver => $this->app->make(RolePathResolver::class));
        $paths->registerResource(RoleRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(RoleRecordResource::class));
        $paths->register('roleGrantId', fn (): PathRecordResolver => $this->app->make(RoleGrantPathResolver::class));
        $paths->register('permissionKey', fn (): PathRecordResolver => $this->app->make(PermissionKeyPathResolver::class));
        $this->app->make(PathParameterSchemas::class)->declare('permissionKey', 'A permission key from the catalogue.', enum: Permission::class);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(RolesReferenceHolder::class));
        $sets = $this->app->make(PeopleSets::class);
        $sets->add(PeopleSetKey::GoodStanding, fn (): PeopleSet => $this->app->make(MembersInGoodStanding::class));
        $sets->add(PeopleSetKey::GoodStandingOrGrace, fn (): PeopleSet => $this->app->make(MembersInGoodStandingOrGrace::class));
        $sets->add(PeopleSetKey::SessionMembers, fn (): PeopleSet => $this->app->make(SessionMembers::class));
        $sets->add(PeopleSetKey::OnPlan, fn (): PeopleSet => $this->app->make(MembersOnPlan::class));
        $sets->add(PeopleSetKey::RoleHolders, fn (): PeopleSet => $this->app->make(RoleHolders::class));
        $sets->add(PeopleSetKey::CertificationHolders, fn (): PeopleSet => $this->app->make(CertificationHolders::class));
        $sets->add(PeopleSetKey::SessionRegistrants, fn (): PeopleSet => $this->app->make(SessionRegistrants::class));
        $sets->add(PeopleSetKey::Instructors, fn (): PeopleSet => $this->app->make(Instructors::class));
        $sets->add(PeopleSetKey::CompletedProgram, fn (): PeopleSet => $this->app->make(CompletedProgram::class));
        $sets->add(PeopleSetKey::ProgramRegistrants, fn (): PeopleSet => $this->app->make(ProgramRegistrants::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ShellAccessReferenceHolder::class));

        foreach (ShellAccessSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::SysSettings);
        }
        $this->app->make(SettingChecks::class)->add(ShellAccessSettings::PERSON_IDS, ShellAccessSettings::personIdsCheck(fn (string $personId): bool => $this->app->make(PersonRepository::class)->find($personId) !== null));

        Event::listen([MigrationsEnded::class, NoPendingMigrations::class], MakeStartingRoles::class);
        // A person saved or deleted in this process is read afresh by the next question the permission function is asked.
        Event::listen(['eloquent.saved: '.Person::class, 'eloquent.deleted: '.Person::class], function (): void {
            $this->app->make(PeopleMemo::class)->forget();
        });
        // What the makers of keys hold is kept by the key, not by a caller that dies with the request or the
        // job, so it is emptied when either ends, and when anything it was read from changes or is rolled back.
        $keyMakers = $this->app->make(KeyMakerGrantsMemo::class);
        $forgetKeyMakers = static function () use ($keyMakers): void {
            $keyMakers->forget();
        };
        Event::listen([
            'eloquent.saved: '.Person::class, 'eloquent.deleted: '.Person::class,
            'eloquent.saved: '.IntegrationKey::class, 'eloquent.deleted: '.IntegrationKey::class,
            'eloquent.saved: '.Suspension::class, 'eloquent.deleted: '.Suspension::class,
            TransactionRolledBack::class, JobAttempted::class,
        ], $forgetKeyMakers);
        $this->app->terminating($forgetKeyMakers);
        $this->app->make(SchedulableJobs::class)->register(AnnounceEndedRoles::class);
        $this->app->make(SchedulableJobs::class)->register(AnnounceStoppedSystemAdmins::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(AnnounceEndedRoles::class)->name(AnnounceEndedRoles::key())->daily();
            $schedule->job(AnnounceStoppedSystemAdmins::class)->name(AnnounceStoppedSystemAdmins::key())->daily();
        });
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (RoleNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
