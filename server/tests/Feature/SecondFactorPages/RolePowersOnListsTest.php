<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Support\Refusal;
use Tests\Feature\SecondFactor\SecondFactorTestCase;

/**
 * A caller whose role's powers are not live is told that a second factor is needed, on a list as on one
 * record, and never that the permission is missing, so that a client knows to ask for it (docs/design.md
 * SEC-21, PRM-11): the lists of the roles tag, through the whole kernel, with the real answer to whether a
 * role's powers are live.
 */
final class RolePowersOnListsTest extends SecondFactorTestCase
{
    public function test_the_lists_of_roles_given_roles_and_permissions_ask_for_the_second_factor(): void
    {
        $admin = $this->withAuthenticator()['person'];
        $this->app->make(SystemAdmins::class)->make($admin);
        $signedIn = $this->callers->signedIn($admin, secondFactor: false);

        foreach (['/api/v1/roles', '/api/v1/givenRoles', '/api/v1/permissions', '/api/v1/people'] as $list) {
            $this->callOperation('GET', $list, headers: $signedIn['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        }
        $this->callers->proveSecondFactor($signedIn['session']);
        foreach (['/api/v1/roles', '/api/v1/givenRoles', '/api/v1/permissions', '/api/v1/people'] as $list) {
            $this->callOperation('GET', $list, headers: $signedIn['headers'])->assertStatus(200);
        }
    }

    public function test_a_member_who_holds_no_role_is_told_the_permission_is_missing_on_a_list(): void
    {
        $member = $this->withAuthenticator()['person'];
        $signedIn = $this->callers->signedIn($member);

        $this->callOperation('GET', '/api/v1/givenRoles', headers: $signedIn['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_the_every_record_question_answers_the_second_factor_for_a_role_whose_powers_are_not_live(): void
    {
        $admin = $this->withAuthenticator()['person'];
        $this->app->make(SystemAdmins::class)->make($admin);
        $answers = $this->app->make(PermissionAnswer::class);

        $lapsed = $answers->holdsForEveryRecord($this->callers->caller($admin, secondFactor: false), Permission::MembersPersonView);
        $live = $answers->holdsForEveryRecord($this->callers->caller($admin), Permission::MembersPersonView);

        $this->assertInstanceOf(Refusal::class, $lapsed);
        $this->assertSame('secondFactorNeeded', $lapsed->code->value);
        $this->assertTrue($live);
    }
}
