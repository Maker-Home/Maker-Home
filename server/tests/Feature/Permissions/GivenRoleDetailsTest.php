<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\HeldCertificationSources;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Permissions\UnmetNeedReason;
use App\Http\Requests\Roles\ListGivenRolesRequest;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleNeeds;
use App\Support\ActedBy;
use App\Support\Permissions\UnmetNeed;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\Permissions\DeletedBetweenReads;

/**
 * What a role held says of who gave it, of its stop day and of what it lacks (docs/design.md PRM-4, PRM-7,
 * PRM-8, CERT-8, SEC-10): who gave it is named to a caller who may see that person's name and to nobody
 * else, and never where a key or the command line gave it; the certifications its stop day is for are
 * named, both where two are due on one day; and each unmet need says why it is unmet. The clock is
 * stopped at the start of each test.
 */
final class GivenRoleDetailsTest extends RoleNeedsTestCase
{
    /**
     * The form requests the operations of this test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [ListGivenRolesRequest::class];
    }

    public function test_who_gave_a_role_is_named_to_a_caller_who_may_see_their_name_and_to_nobody_else(): void
    {
        [$giver, $giverAs] = $this->signedIn([Permission::SystemGlobalAdmin]);
        ['guardian' => $guardian, 'minor' => $holder] = $this->people->guardianAndMinor(15);
        // A role that shows its holder nobody's name.
        $role = $this->roleNeeding([Permission::EventsEventCategoryCreate, Permission::EventsEventCategoryDelete, Permission::EventsEventCategoryEdit], []);
        $grant = $this->giveAs($holder, $role, ActedBy::person($giver));
        $named = ['id' => $giver->public_id, 'name' => $giver->display_name];

        $this->assertSame($named, ApiTestCase::withoutTags($this->givenRole($holder, $grant, $giverAs)['givenBy']), 'A system admin.');
        [, $lesser] = $this->signedIn([Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->assertSame($named, ApiTestCase::withoutTags($this->givenRole($holder, $grant, $lesser)['givenBy']), 'An admin who may see roles and names.');
        $this->assertSame($named, ApiTestCase::withoutTags($this->givenRole($holder, $grant, $this->callers->withPersonalToken($giver)['headers'])['givenBy']), 'A personal token, as its person.');
        $key = $this->key([Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->assertSame($named, ApiTestCase::withoutTags($this->givenRole($holder, $grant, KeysAlone::headers($key))['givenBy']), 'An integration key that may see names.');

        $own = $this->givenRole($holder, $grant, $this->callers->signedIn($holder)['headers']);
        $this->assertSame([null, null], [$own['givenBy'], $own['givenByPersonId']], 'The holder may not see the name of the admin who gave it.');
        [, $rolesOnly] = $this->signedIn([Permission::SystemRoleView]);
        $this->callOperation('GET', '/api/v1/givenRoles?roleId='.$role->public_id, headers: $rolesOnly)->assertStatus(200)->assertJsonPath('items', []);
        $this->callOperation('GET', '/api/v1/people/'.$holder->public_id, headers: $this->callers->signedIn($guardian)['headers'])->assertStatus(200)->assertJsonMissingPath('roles');
        $other = $this->callOperation('GET', '/api/v1/people/'.$holder->public_id, headers: $this->callers->signedIn($this->people->person())['headers'])->assertStatus(403);
        $this->assertStringNotContainsString($giver->display_name, (string) $other->getContent());
        $this->callOperation('GET', '/api/v1/givenRoles?roleId='.$role->public_id)->assertStatus(401);
    }

    public function test_a_role_a_key_or_the_command_line_gave_names_nobody(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $role = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], []);
        $byKey = $this->people->person();
        $made = $this->key([Permission::SystemGlobalAdmin]);
        $this->callOperation('POST', '/api/v1/people/'.$byKey->public_id.'/givenRoles', ['roleId' => $role->public_id], KeysAlone::headers($made))->assertStatus(201)->assertJsonPath('givenBy', null);
        $byCommandLine = $this->people->person();
        $this->giveAs($byCommandLine, $role, ActedBy::system());

        foreach ($this->holdingsOf($role, $as) as $holding) {
            $this->assertSame([null, null], [$holding['givenBy'], $holding['givenByPersonId']]);
        }
        $this->assertCount(2, $this->holdingsOf($role, $as));
    }

    public function test_the_stop_day_names_the_certification_due_on_it_both_where_two_are_due_that_day_and_none_where_none_is(): void
    {
        $start = now()->toImmutable();
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $holder = $this->people->person();
        $soonest = $this->expiring();
        $later = $this->expiring();
        $sameDay = $this->expiring();
        $lasting = $this->carrying([]);
        $one = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$soonest, $later]);
        $two = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$soonest, $sameDay, $later]);
        $none = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$lasting]);
        foreach ([$one, $two, $none] as $role) {
            $this->giveRole($holder, $role);
        }
        $this->grantTo($holder, $soonest);
        $this->grantTo($holder, $sameDay);
        $this->grantTo($holder, $lasting);
        $this->travelTo($start->addDays(3));
        $this->grantTo($holder, $later);
        $this->travelTo($start->addDays(self::VALIDITY_DAYS - 2));
        $stops = $start->addDays(self::VALIDITY_DAYS)->format('Y-m-d');
        $named = static fn (Certification ...$certifications): array => array_map(static fn (Certification $certification): array => ['certificationId' => $certification->public_id, 'name' => $certification->name], $certifications);

        $first = $this->holdingsOf($one, $as)[$holder->public_id];
        $this->assertSame([$stops, $named($soonest)], [$first['stopsOn'], $first['stopsOnCertifications']], 'The one due first, not the one due later.');
        $both = $this->holdingsOf($two, $as)[$holder->public_id];
        $this->assertSame([$stops, $named($soonest, $sameDay)], [$both['stopsOn'], $both['stopsOnCertifications']], 'Two due on the same day, in the order they were made.');
        $nothing = $this->holdingsOf($none, $as)[$holder->public_id];
        $this->assertSame([null, []], [$nothing['stopsOn'], $nothing['stopsOnCertifications']]);
    }

    public function test_each_unmet_need_says_why_it_is_unmet(): void
    {
        $start = now()->toImmutable();
        // A personal token, so the call outlasts the days the test moves on.
        [, $as] = $this->withPersonalToken([Permission::SystemGlobalAdmin]);
        $holder = $this->people->person();
        $lapsed = $this->expiring();
        $expired = $this->expiring();
        $revoked = $this->expiring();
        $neverHeld = $this->expiring();
        $deleted = $this->expiring();
        $role = $this->roleNeeding([Permission::MembersPersonIdentify, Permission::MembersPersonListView], [$lapsed, $expired, $revoked, $neverHeld, $deleted]);
        $this->giveRole($holder, $role);
        $this->grantTo($holder, $lapsed);
        $this->travelTo($start->addDays(self::RENEWABLE_DAYS));
        $this->grantTo($holder, $expired);
        $this->travelTo($start->addDays(self::VALIDITY_DAYS + self::RENEWABLE_DAYS + 2));
        $this->revoke($this->grantTo($holder, $revoked));
        $this->grantTo($holder, $deleted);
        DB::transaction(static function () use ($deleted): void {
            $deleted->retired_at = now()->toImmutable();
            $deleted->save();
        });

        $reasons = [];
        foreach ($this->holdingsOf($role, $as, '&status=stopped')[$holder->public_id]['unmetNeeds'] as $need) {
            $reasons[$need['certificationId']] = $need['reason'];
        }
        $this->assertSame([
            $lapsed->public_id => 'lapsed',
            $expired->public_id => 'expired',
            $revoked->public_id => 'revoked',
            $neverHeld->public_id => 'neverHeld',
            $deleted->public_id => 'deleted',
        ], $reasons, 'A deleted certification is deleted, though its holding is current.');
    }

    public function test_a_key_that_may_not_see_people_is_given_no_giver_and_a_narrowed_token_the_giver_its_person_sees(): void
    {
        [$giver] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $role = $this->roleNeeding([Permission::EventsEventCategoryCreate, Permission::EventsEventCategoryDelete, Permission::EventsEventCategoryEdit], []);
        $this->giveAs($this->people->person(), $role, ActedBy::person($giver));
        [$admin] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $named = ['id' => $giver->public_id, 'name' => $giver->display_name];

        $byKey = $this->callOperation('GET', '/api/v1/givenRoles?roleId='.$role->public_id, headers: KeysAlone::headers($this->key([Permission::SystemRoleView])))->assertStatus(200);
        foreach ((array) $byKey->json('items') as $item) {
            $this->assertIsArray($item);
            $this->assertSame([null, null], [$item['givenBy'] ?? null, $item['givenByPersonId'] ?? null], 'A key that sees roles and not people names no giver.');
        }
        // A person's name is of the members fields, which a token its person narrowed keeps (API-18).
        foreach (['the whole token' => [TokenScope::Everything], 'a token narrowed to the system area' => [TokenScope::SystemRead, TokenScope::RolePowers]] as $who => $scopes) {
            $holdings = $this->holdingsOf($role, $this->callers->withPersonalToken($admin, $scopes)['headers']);
            $this->assertSame($named, ApiTestCase::withoutTags(array_values($holdings)[0]['givenBy']), $who);
        }
    }

    public function test_naming_the_givers_of_a_list_of_holdings_asks_nothing_more_than_whether_each_may_be_named(): void
    {
        [$viewer, $as] = $this->signedIn([Permission::SystemRoleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $counts = [];
        foreach ([1, 3] as $givers) {
            $role = $this->roleNeeding([Permission::EventsEventCategoryCreate, Permission::EventsEventCategoryDelete, Permission::EventsEventCategoryEdit], []);
            $who = [];
            for ($i = 0; $i < $givers; $i++) {
                $who[] = $this->signedIn([Permission::SystemGlobalAdmin])[0];
            }
            for ($i = 0; $i < 3; $i++) {
                $this->giveAs($this->people->person(), $role, ActedBy::person($who[$i % $givers]));
            }
            $path = '/api/v1/givenRoles?roleId='.$role->public_id;
            $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonCount(3, 'items');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $named = array_column(array_column((array) $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->json('items'), 'givenBy'), 'id');
            $counts[$givers] = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertCount($givers, array_unique($named), 'Each giver is named.');
        }
        [$someone] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $answers = $this->app->make(PermissionAnswer::class);
        $caller = $this->callerNow($viewer);
        $answers->visibleClasses($caller, $this->people->person()->publicId());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $answers->visibleClasses($caller, $someone->publicId());
        $nameCheck = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame(2 * $nameCheck, $counts[3] - $counts[1], 'Two more givers cost only the question whether each may be named, asked once for each: the giver\'s name costs nothing more.');
    }

    public function test_a_certification_deleted_between_the_reads_and_one_deleted_and_never_held_are_unmet_as_deleted(): void
    {
        $holder = $this->people->person();
        $raced = $this->expiring();
        $neverHeld = $this->expiring();
        $role = $this->roleNeeding([Permission::EventsEventCategoryCreate, Permission::EventsEventCategoryDelete, Permission::EventsEventCategoryEdit], [$raced, $neverHeld]);
        $grant = $this->giveRole($holder, $role);
        $this->grantTo($holder, $raced);
        DB::transaction(static function () use ($neverHeld): void {
            $neverHeld->retired_at = now()->toImmutable();
            $neverHeld->save();
        });
        $this->app->instance(HeldCertificationSources::class, new DeletedBetweenReads($this->app->make(HeldCertificationSources::class), $raced));
        $this->app->forgetInstance(RoleNeeds::class);

        $unmet = $this->app->make(RoleNeeds::class)->lackingOf([$grant])[$grant->id]->unmet;
        $this->assertSame([[$raced->id, UnmetNeedReason::Deleted], [$neverHeld->id, UnmetNeedReason::Deleted]], array_map(static fn (UnmetNeed $need): array => [$need->certification->id, $need->reason], $unmet));
    }

    public function test_an_imported_holding_that_ran_out_is_unmet_as_expired(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $holder = $this->people->person();
        $imported = $this->expiring();
        $role = $this->roleNeeding([Permission::EventsEventCategoryCreate, Permission::EventsEventCategoryDelete, Permission::EventsEventCategoryEdit], [$imported]);
        $this->giveRole($holder, $role);
        $startsOn = now()->toImmutable()->subDays(self::VALIDITY_DAYS + 5)->format('Y-m-d');
        $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($holder, $imported, $startsOn));

        $this->assertSame('expired', $this->holdingsOf($role, $as, '&status=stopped')[$holder->public_id]['unmetNeeds'][0]['reason']);
    }

    /**
     * Give a person a role, by whoever is named.
     *
     * @param  Person  $person  The holder.
     * @param  Role  $role  The role.
     * @param  ActedBy  $by  Who gives it.
     */
    private function giveAs(Person $person, Role $role, ActedBy $by): RoleGrant
    {
        $grant = $this->app->make(RoleGrantService::class)->give($person, $role, null, $by);
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return $grant;
    }

    /**
     * One holding as the roles on its holder's record give it to a caller.
     *
     * @param  Person  $holder  The holder.
     * @param  RoleGrant  $grant  The holding.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, mixed>
     */
    private function givenRole(Person $holder, RoleGrant $grant, array $as): array
    {
        foreach ((array) $this->callOperation('GET', '/api/v1/people/'.$holder->public_id, headers: $as)->assertStatus(200)->json('roles') as $held) {
            $this->assertIsArray($held);
            if ($held['id'] === $grant->public_id) {
                return $held;
            }
        }
        $this->fail('The holding is on the record.');
    }

    /**
     * The holdings of a role the list gives a caller, by their holder's id.
     *
     * @param  Role  $role  The role.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $filters  More of the list's filters, each after `&`; empty for none, which lists those that count.
     * @return array<string, array<string, mixed>>
     */
    private function holdingsOf(Role $role, array $as, string $filters = ''): array
    {
        $byHolder = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/givenRoles?roleId='.$role->public_id.$filters, headers: $as)->assertStatus(200)->json('items') as $item) {
            $this->assertIsArray($item);
            $byHolder[(string) $item['person']['id']] = $item;
        }

        return $byHolder;
    }
}
