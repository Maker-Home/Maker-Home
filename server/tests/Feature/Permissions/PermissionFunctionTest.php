<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Authorizer;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Permissions\KeyPermissions;
use App\Contracts\Permissions\RolePowers;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Models\People\Household;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\GrantsMemo;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\Permissions\FixedKeyPermissions;
use Tests\Support\Permissions\GrantedToRoles;
use Tests\Support\Permissions\SharedOwnRecord;
use Tests\Support\Permissions\SwitchedRolePowers;

/**
 * The one permission function (docs/design.md PRM-1, PRM-4, PRM-11, PRM-14, PRM-15, SEC-10, SEC-21,
 * AGE-7): what roles give, what each relationship of this phase reaches, what age takes away, what a
 * narrower credential takes away, and that Laravel's gate asks it and nothing else.
 */
final class PermissionFunctionTest extends PermissionsTestCase
{
    private Authorizer $authorizer;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->authorizer = $this->app->make(Authorizer::class);
    }

    public function test_the_permission_function_is_the_one_bound_for_the_server(): void
    {
        $this->assertInstanceOf(PermissionFunction::class, $this->authorizer);
    }

    public function test_nothing_is_allowed_by_default(): void
    {
        $caller = $this->callerOf($this->person());

        $this->assertRefused('permissionMissing', $this->authorizer->checkOperation($caller, Permission::MembersPersonListView));
        $this->assertRefused('permissionMissing', $this->authorizer->checkOperation(Caller::nobody(), Permission::MembersPersonListView));
        $this->assertNotTrue($this->authorizer->checkRecord($caller, Permission::MembersPersonView, $this->person()));
    }

    public function test_a_role_gives_its_permissions_and_several_roles_give_all_of_theirs(): void
    {
        $person = $this->person();
        $this->grantRoleTo($person, $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]));
        $this->grantRoleTo($person, $this->role([...self::everyPermissionOf([Area::System]), Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]));
        $caller = $this->callerOf($person);

        $this->assertTrue($this->authorizer->checkOperation($caller, Permission::MembersPersonListView));
        $this->assertRefused('permissionMissing', $this->authorizer->checkOperation($caller, Permission::MembersPersonCreate));
        $this->assertTrue($this->authorizer->checkOperation($caller, Permission::SystemScheduledJobCreate));
        $this->assertTrue($this->authorizer->checkOperation($caller, Permission::SystemJobView));
        $this->assertTrue($this->authorizer->checkOperation($caller, Permission::MembersPersonSuspend));
        $this->assertRefused('permissionMissing', $this->authorizer->checkOperation($caller, Permission::SystemGlobalAdmin));
        $this->assertTrue($this->authorizer->checkRecord($caller, Permission::MembersPersonView, $this->person()));
    }

    public function test_an_ended_holding_and_a_retired_role_give_nothing(): void
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $person = $this->person();
        $role = $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]);
        $grant = $this->grantRoleTo($person, $role, $now->addHour());

        $this->assertTrue($this->authorizer->checkOperation($this->callerOf($person), Permission::MembersPersonListView));
        $this->travelTo($now->addHour());
        $this->assertRefused('permissionMissing', $this->authorizer->checkOperation($this->callerOf($person), Permission::MembersPersonListView));
        $this->travelBack();

        $other = $this->person();
        $otherRole = $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]);
        $otherGrant = $this->grantRoleTo($other, $otherRole);
        $otherCaller = $this->callerOf($other);
        $this->assertTrue($this->authorizer->checkOperation($otherCaller, Permission::MembersPersonListView));
        DB::beginTransaction();
        try {
            // A holding that still counts, of a role retired under it: the services never leave one, so
            // the row is written as it would stand if one slipped through, to prove the role gives nothing.
            $this->asSomeone(function () use ($otherRole, $now): void {
                $otherRole->retired_at = $now->utc();
                $otherRole->save();
            });
            $this->app->make(GrantsMemo::class)->forget();

            $this->assertNull($otherGrant->fresh()?->ends_at);
            $this->assertRefused('permissionMissing', $this->authorizer->checkOperation($otherCaller, Permission::MembersPersonListView));
        } finally {
            DB::rollBack();
            $this->app->make(GrantsMemo::class)->forget();
        }
        $this->assertNotNull($grant->fresh());
    }

    public function test_a_role_retired_while_a_give_waited_gives_nothing_to_the_person(): void
    {
        $actor = $this->limitedAdmin();
        $person = $this->person();
        $role = $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]);
        $this->crossing(function () use ($role, $actor): void {
            $this->assertTrue($this->app->make(RoleService::class)->retire($role, ActedBy::person($actor)));
        });

        $given = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::person($actor)));
        $this->assertInstanceOf(Refusal::class, $given);
        $this->assertSame('unknownReference', $given->code->value);
        $this->assertRefused('permissionMissing', $this->authorizer->checkOperation($this->callerOf($person), Permission::MembersPersonListView));
    }

    public function test_own_reaches_the_person_themselves_and_their_records_and_no_one_else(): void
    {
        $person = $this->person();
        $grant = $this->grantRoleTo($person, $this->role());
        $caller = $this->callerOf($person);

        $this->assertTrue($this->authorizer->checkOperation($caller, Permission::SystemRoleView, Permission::SystemRoleMineView));
        $this->assertTrue($this->authorizer->checkRecord($caller, [Permission::SystemRoleView, Permission::SystemRoleMineView], $person));
        $this->assertTrue($this->authorizer->checkRecord($caller, [Permission::SystemRoleView, Permission::SystemRoleMineView], $grant));
        $this->assertNotTrue($this->authorizer->checkRecord($caller, [Permission::SystemRoleView, Permission::SystemRoleMineView], $this->person()));
        $this->assertNotTrue($this->authorizer->checkRecord($caller, [Permission::SystemRoleView, Permission::SystemRoleMineView], $this->grantRoleTo($this->person(), $this->role())));
        $this->assertNotTrue($this->authorizer->checkRecord($caller, Permission::MembersDateOfBirthEdit, $person), 'A permission no relationship gives is not given by being one\'s own.');
        $this->assertSame([VisibilityClass::Profile, VisibilityClass::Account, VisibilityClass::Private, VisibilityClass::Roles, VisibilityClass::Messages, VisibilityClass::Money], $this->authorizer->visibleClasses($caller, $person->publicId()));
    }

    public function test_the_payer_reaches_the_account_of_each_person_of_the_household_and_not_their_profile(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $caller = $this->callerOf($payer);

        $this->assertTrue($this->authorizer->checkRecord($caller, [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $adult));
        $this->assertTrue($this->authorizer->checkRecord($caller, [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $household));
        $this->assertTrue($this->authorizer->checkRecord($caller, [Permission::MembersPersonView, Permission::MembersPersonMineView], $adult));
        $this->assertNotTrue($this->authorizer->checkRecord($caller, [Permission::MembersPersonEdit, Permission::MembersPersonMineEdit], $adult));
        $this->assertNotTrue($this->authorizer->checkRecord($caller, [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $this->person()));
        $this->assertSame([VisibilityClass::Account, VisibilityClass::Money], $this->authorizer->visibleClasses($caller, $adult->publicId()));
    }

    public function test_another_adult_of_the_household_sees_the_account_and_does_nothing_on_another_record(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $caller = $this->callerOf($adult);

        $this->assertTrue($this->authorizer->checkRecord($caller, [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $payer));
        $this->assertTrue($this->authorizer->checkRecord($caller, [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $household));
        $this->assertNotTrue($this->authorizer->checkRecord($caller, [Permission::MembersPersonEdit, Permission::MembersPersonMineEdit], $payer));
        $this->assertSame([VisibilityClass::Account, VisibilityClass::Money], $this->authorizer->visibleClasses($caller, $payer->publicId()));
    }

    public function test_a_payer_alone_in_a_household_manages_it_and_another_adult_of_a_fuller_one_does_not(): void
    {
        $payer = $this->person();
        $household = $this->asSomeone(function () use ($payer): Household {
            $household = $this->app->make(HouseholdRepository::class)->create($payer);
            $this->assertInstanceOf(Household::class, $household);

            return $household;
        });
        ['household' => $fuller, 'adult' => $adult, 'payer' => $fullerPayer] = $this->asSomeone(fn (): array => $this->fixture->household());

        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($payer), [Permission::MembersMembershipPersonCreate, Permission::MembersMembershipPersonMineCreate], $household), 'The first person of a family plan is added by its payer.');
        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($fullerPayer), [Permission::MembersMembershipPersonCreate, Permission::MembersMembershipPersonMineCreate], $fuller));
        $this->assertNotTrue($this->authorizer->checkRecord($this->callerOf($adult), [Permission::MembersMembershipPersonCreate, Permission::MembersMembershipPersonMineCreate], $fuller));
        // A membership's payer reaches it as its payer, and another adult of the household does not (MEM-2).
        $family = $this->asSomeone(fn (): array => $this->app->make(MembershipFixture::class)->family());
        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($family['payer']), [Permission::MembersMembershipPersonCreate, Permission::MembersMembershipPersonMineCreate], $family['membership']));
        $this->assertNotTrue($this->authorizer->checkRecord($this->callerOf($family['adult']), [Permission::MembersMembershipPersonCreate, Permission::MembersMembershipPersonMineCreate], $family['membership']));
    }

    public function test_a_household_s_membership_is_changed_by_its_present_payer_and_only_read_by_its_other_adults(): void
    {
        ['membership' => $membership, 'household' => $household, 'payer' => $first, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->app->make(MembershipFixture::class)->family());

        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($first), [Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeMineCreate], $membership));
        $this->assertNotTrue($this->authorizer->checkRecord($this->callerOf($adult), [Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeMineCreate], $membership));
        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($adult), [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $membership));

        $this->asSomeone(fn (): bool => $this->app->make(HouseholdRepository::class)->changePayer($household, $adult) === true ?: throw new \LogicException('The payer did not change.'));

        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($adult), [Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeMineCreate], $membership), 'The new payer changes the plan.');
        $this->assertNotTrue($this->authorizer->checkRecord($this->callerOf($first), [Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeMineCreate], $membership), 'The payer it was made with no longer does.');
        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($first), [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $membership), 'And reads it as another adult of the household.');
    }

    public function test_a_young_person_on_a_household_sees_who_is_on_it_and_the_rest_of_the_account_from_18(): void
    {
        $start = CarbonImmutable::now('UTC')->startOfMonth()->addDays(14)->setTime(12, 0);
        $this->travelTo($start);
        $payer = $this->person(45);
        $young = $this->person(17);
        $household = $this->asSomeone(function () use ($payer, $young): Household {
            $households = $this->app->make(HouseholdRepository::class);
            $household = $households->create($payer);
            $this->assertInstanceOf(Household::class, $household);
            $this->assertTrue($households->add($household, $young));

            return $household;
        });

        $this->assertNotTrue($this->authorizer->checkRecord($this->callerOf($young), [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $payer));
        $this->assertSame([], $this->authorizer->visibleClasses($this->callerOf($young), $payer->publicId()), 'A person under 18 on the account sees who is on it (D187).');
        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($young), [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $household), 'They read the household, which names who is on it and who pays.');
        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($young), [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $young), 'Their own record is their own.');

        $this->travelTo($start->startOfDay()->addYear());
        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($young), [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $household));
        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($young), [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $payer));
        $this->assertSame([VisibilityClass::Account, VisibilityClass::Money], $this->authorizer->visibleClasses($this->callerOf($young), $payer->publicId()));
    }

    public function test_a_guardian_keeps_a_child_s_details_and_sees_no_account_and_the_reach_ends_on_the_eighteenth_birthday(): void
    {
        $start = CarbonImmutable::now('UTC')->startOfMonth()->addDays(14)->setTime(12, 0);
        $this->travelTo($start);
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor(17));
        $eighteenth = $start->startOfDay()->addYear();

        $this->travelTo($eighteenth->subSecond());
        $caller = $this->callerOf($guardian);
        $this->assertTrue($this->authorizer->checkRecord($caller, [Permission::MembersPersonEdit, Permission::MembersPersonMineEdit], $minor));
        $this->assertTrue($this->authorizer->checkRecord($caller, [Permission::MembersPersonView, Permission::MembersPersonMineView], $minor));
        $this->assertNotTrue($this->authorizer->checkRecord($caller, [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $minor));
        $this->assertSame([VisibilityClass::Profile], $this->authorizer->visibleClasses($caller, $minor->publicId()));
        $this->assertNotTrue($this->authorizer->checkRecord($this->callerOf($minor), [Permission::MembersPersonEdit, Permission::MembersPersonMineEdit], $guardian));

        $this->travelTo($eighteenth);
        $caller = $this->callerOf($guardian);
        $this->assertNotTrue($this->authorizer->checkRecord($caller, [Permission::MembersPersonEdit, Permission::MembersPersonMineEdit], $minor));
        $this->assertNotTrue($this->authorizer->checkRecord($caller, [Permission::MembersPersonView, Permission::MembersPersonMineView], $minor));
        $this->assertSame([], $this->authorizer->visibleClasses($caller, $minor->publicId()));
    }

    public function test_the_classes_of_many_people_read_at_once_are_those_asked_one_by_one(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $young] = $this->asSomeone(fn (): array => $this->fixture->household());
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor(12));
        $stranger = $this->person();
        $many = $this->app->make(BatchVisibility::class);

        foreach ([$payer, $adult, $young, $guardian, $minor, $stranger] as $asking) {
            $caller = $this->callerOf($asking);
            $people = [$payer, $adult, $young, $guardian, $minor, $stranger];
            $oneByOne = [];
            foreach ($people as $person) {
                $oneByOne[$person->public_id] = $this->authorizer->visibleClasses($caller, $person->publicId());
            }

            $this->assertSame($oneByOne, $many->listVisibleClasses($caller, $people), $asking->public_id);
        }
        $this->assertSame([], $many->listVisibleClasses($this->callerOf($payer), []));
    }

    public function test_a_guardian_does_not_reach_the_household_their_child_is_in(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor(12));
        $payer = $this->person(40);
        $household = $this->asSomeone(function () use ($payer, $minor): Household {
            $households = $this->app->make(HouseholdRepository::class);
            $household = $households->create($payer);
            $this->assertInstanceOf(Household::class, $household);
            $this->assertTrue($households->add($household, $minor));

            return $household;
        });
        $caller = $this->callerOf($guardian);

        $this->assertTrue($this->authorizer->checkRecord($caller, [Permission::MembersPersonView, Permission::MembersPersonMineView], $minor));
        $this->assertNotTrue($this->authorizer->checkRecord($caller, [Permission::MembersPersonView, Permission::MembersPersonMineView], $household));
        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($payer), [Permission::MembersPersonView, Permission::MembersPersonMineView], $household));
    }

    public function test_a_payer_s_personal_token_reaches_every_person_of_the_household_as_the_payer_does(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        $personal = $this->personalTokenCallerOf($payer);
        $full = $this->callerOf($payer);
        $stranger = $this->person();

        $this->assertTrue($this->authorizer->checkRecord($personal, [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $adult));
        $this->assertTrue($this->authorizer->checkRecord($personal, [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $household));
        $this->assertTrue($this->authorizer->checkRecord($personal, [Permission::MembersMembershipView, Permission::MembersMembershipMineView], $payer));
        foreach ([$payer, $adult, $minor] as $person) {
            $this->assertSame($this->authorizer->checkRecord($full, [Permission::MembersPersonView, Permission::MembersPersonMineView], $person), $this->authorizer->checkRecord($personal, [Permission::MembersPersonView, Permission::MembersPersonMineView], $person));
            $this->assertSame($this->authorizer->visibleClasses($full, $person->publicId()), $this->authorizer->visibleClasses($personal, $person->publicId()));
        }
        $this->assertNotTrue($this->authorizer->checkRecord($personal, [Permission::MembersPersonView, Permission::MembersPersonMineView], $stranger), 'Nobody off the account.');
        $this->assertSame([], $this->authorizer->visibleClasses($personal, $stranger->publicId()));
    }

    public function test_an_admins_personal_token_holds_what_the_admin_holds(): void
    {
        $admin = $this->admin();
        $full = $this->callerOf($admin);
        $personal = $this->personalTokenCallerOf($admin);
        $other = $this->person();

        foreach ([$full, $personal] as $caller) {
            $this->assertTrue($this->authorizer->checkOperation($caller, Permission::MembersPersonListView));
            $this->assertTrue($this->authorizer->checkRecord($caller, Permission::MembersPersonView, $other));
            $this->assertTrue($this->authorizer->checkRecord($caller, Permission::MembersPersonView, $admin));
        }
        $this->assertSame($this->authorizer->visibleClasses($full, $other->publicId()), $this->authorizer->visibleClasses($personal, $other->publicId()));
    }

    public function test_a_key_alone_holds_what_it_was_given_of_what_a_role_gives_and_nothing_else(): void
    {
        $keyId = $this->ids->next();
        $this->swap(KeyPermissions::class, new FixedKeyPermissions([$keyId->value => [Permission::SystemBlockedAddressView, Permission::SystemSecurityEventView, Permission::SystemBlockedAddressCreate, Permission::SystemBlockedAddressDelete, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsEventRegistrationMineCreate]]));
        $authorizer = $this->makeAuthorizer();
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId);
        $person = $this->person();

        $this->assertTrue($authorizer->checkOperation($key, Permission::SystemBlockedAddressView));
        $this->assertTrue($authorizer->checkOperation($key, Permission::SystemBlockedAddressCreate), 'No permission is for a person only.');
        $this->assertRefused('permissionMissing', $authorizer->checkOperation($key, Permission::EventsEventRegistrationMineCreate), 'No role gives it, so no key holds it.');
        $this->assertRefused('permissionMissing', $authorizer->checkOperation($key, Permission::SystemJobView));
        $this->assertRefused('permissionMissing', $authorizer->checkOperation(new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->ids->next()), Permission::SystemBlockedAddressView));
        $this->assertTrue($authorizer->checkRecord($key, Permission::MembersPersonView, $person));
        $this->assertContains(VisibilityClass::Profile, $authorizer->visibleClasses($key, $person->publicId()));

        $beside = new Caller(CredentialType::Token, $person->publicId(), $this->ids->next(), [TokenScope::Everything], $keyId);
        $this->assertRefused('permissionMissing', $authorizer->checkOperation($beside, Permission::SystemBlockedAddressView), 'A key beside a token calls for the person.');
    }

    public function test_a_role_whose_powers_are_not_live_gives_nothing_and_asks_for_the_second_factor(): void
    {
        $powers = new SwitchedRolePowers;
        $this->swap(RolePowers::class, $powers);
        $authorizer = $this->makeAuthorizer();
        $person = $this->person();
        $this->grantRoleTo($person, $this->role([...self::everyPermissionOf([Area::Members]), Permission::SystemRoleView]));
        $other = $this->person();

        $powers->live = false;
        $caller = $this->callerOf($person);
        $this->assertRefused('secondFactorNeeded', $authorizer->checkOperation($caller, Permission::MembersPersonListView));
        $this->assertTrue($authorizer->checkOperation($caller, Permission::MembersPersonView, Permission::MembersPersonMineView), 'One\'s own record needs no role.');
        $this->assertNotTrue($authorizer->checkRecord($caller, [Permission::MembersPersonView, Permission::MembersPersonMineView], $other));
        $this->assertTrue($authorizer->checkRecord($caller, [Permission::MembersPersonView, Permission::MembersPersonMineView], $person));
        $this->assertRefused('permissionMissing', $authorizer->checkOperation($caller, Permission::SystemGlobalAdmin));

        $powers->live = true;
        $this->assertTrue($authorizer->checkOperation($caller, Permission::MembersPersonListView));
        $this->assertTrue($authorizer->checkRecord($caller, Permission::MembersPersonView, $other));
    }

    public function test_a_record_given_to_roles_is_reached_by_holding_one_of_them(): void
    {
        $person = $this->person();
        $role = $this->role();
        $this->grantRoleTo($person, $role);
        $caller = $this->callerOf($person);

        $this->assertTrue($this->authorizer->checkOperation($caller, Permission::SystemTaskMineView));
        $this->assertRefused('permissionMissing', $this->authorizer->checkOperation($this->callerOf($this->person()), Permission::SystemTaskMineView));
        $this->assertTrue($this->authorizer->checkRecord($caller, Permission::SystemTaskMineView, new GrantedToRoles([$role->id])));
        $this->assertNotTrue($this->authorizer->checkRecord($caller, Permission::SystemTaskMineView, new GrantedToRoles([$this->role()->id])));
        $this->assertTrue($this->authorizer->checkRecord($this->personalTokenCallerOf($person), Permission::SystemTaskMineView, new GrantedToRoles([$role->id])), 'A personal token of a person with a factor set up holds the role as they do.');
    }

    public function test_a_shared_record_is_refused_as_missing_a_permission_only_to_one_who_holds_what_it_is_shared_with_for_every_record(): void
    {
        $maker = $this->person();
        $record = new SharedOwnRecord($maker->id, Permission::SystemRoleView);
        $byOwn = $this->person();
        $this->grantRoleTo($byOwn, $this->role());
        $everyone = $this->person();
        $this->grantRoleTo($everyone, $this->role([Permission::SystemRoleView]));

        $this->assertTrue($this->authorizer->checkOperation($this->callerOf($byOwn), Permission::SystemRoleView, Permission::SystemRoleMineView), 'Their own role is reached through own.');
        $this->assertRefused('permissionMissing', $this->authorizer->checkRecord($this->callerOf($byOwn), Permission::ReportsSavedViewMineView, $record), 'Holding it through a relationship alone tells nothing of a record shared with its holders.');
        $this->assertRefused('permissionMissing', $this->authorizer->checkRecord($this->callerOf($everyone), Permission::ReportsSavedViewMineView, $record));
        $this->assertTrue($this->authorizer->checkRecord($this->callerOf($maker), Permission::ReportsSavedViewMineView, $record));
        $this->assertRefused('permissionMissing', $this->authorizer->checkRecord($this->callerOf($everyone), Permission::ReportsSavedViewMineView, new SharedOwnRecord($maker->id, null)));
    }

    public function test_a_change_of_role_takes_effect_on_the_next_request(): void
    {
        $person = $this->person();
        $caller = $this->callerOf($person);
        $this->assertRefused('permissionMissing', $this->authorizer->checkOperation($caller, Permission::MembersPersonListView));

        $this->grantRoleTo($person, $this->role([Permission::MembersPersonView, Permission::MembersPersonListView]));

        $this->assertTrue($this->authorizer->checkOperation($caller, Permission::MembersPersonListView));
    }

    public function test_laravel_s_gate_asks_the_permission_function_and_always_answers(): void
    {
        $admin = $this->admin();
        $member = $this->person();
        $request = Request::create('/');
        $this->callerOf($admin)->keepOn($request);
        $this->swap('request', $request);

        $this->assertTrue(Gate::allows(Permission::MembersPersonListView->value));
        $this->assertTrue(Gate::allows(Permission::MembersPersonView->value, [$member]));
        $this->assertFalse(Gate::allows('members.person.unknown'));

        $memberRequest = Request::create('/');
        $this->callerOf($member)->keepOn($memberRequest);
        $this->swap('request', $memberRequest);
        $this->assertFalse(Gate::allows(Permission::MembersPersonListView->value));
        $this->assertTrue(Gate::allows(Permission::MembersPersonMineView->value, [$member]));
        $this->assertFalse(Gate::allows(Permission::MembersPersonMineView->value, [$admin]));

        $this->assertFalse(Gate::allows(Permission::MembersPersonMineView->value), 'With no record, a relationship reaches nothing.');
        $this->assertFalse(Gate::allows(Permission::MembersPersonMineView->value, [null]));
        $this->assertFalse(Gate::allows(Permission::MembersPersonMineView->value, [$member->public_id]), 'An id is not a record.');

        $this->swap('request', $request);
        $this->assertTrue(Gate::allows(Permission::MembersPersonView->value), 'A role gives it for every record.');
        $this->assertTrue(Gate::allows(Permission::MembersPersonView->value, [$member->public_id]));

        $this->swap('request', Request::create('/'));
        $this->assertFalse(Gate::allows(Permission::MembersPersonMineView->value, [$member]), 'A request nobody identified is nobody.');
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  string  $code  The code expected.
     * @param  true|Refusal  $result  The answer.
     * @param  string  $message  What the assertion is about.
     */
    private function assertRefused(string $code, true|Refusal $result, string $message = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $result, $message);
        $this->assertSame($code, $result->code->value, $message);
    }

    /**
     * The permission function made again, so it takes the contracts the test bound.
     */
    private function makeAuthorizer(): Authorizer
    {
        $this->app->forgetInstance(Authorizer::class);
        $this->app->forgetInstance(PermissionFunction::class);

        return $this->app->make(Authorizer::class);
    }
}
