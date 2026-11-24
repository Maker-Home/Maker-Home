<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * A role with the global admin permission has all permissions (docs/design.md D295): its page says so,
 * offers no level for change and keeps what it carries when only its name is changed, and the list of
 * roles shows it with all extra permissions. A change of its levels the server refuses is shown in the
 * server's words. A role without it is shown and offered as before.
 */
final class RoleWithAllPermissionsTest extends AdminScreenTestCase
{
    /** Every area at manage, as the system admin role is stored. */
    private const array MANAGE = ['members' => 'manage', 'money' => 'manage', 'events' => 'manage', 'certifications' => 'manage', 'access' => 'manage', 'messages' => 'manage', 'reports' => 'manage', 'system' => 'manage'];

    public function test_the_system_admin_role_says_it_has_all_permissions_and_offers_no_level_for_change(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = $this->answerRole(['system.globalAdmin', 'members.secondFactor.reset']);

        $page = $this->get('/admin/roles/'.$roleId);

        self::assertAdminPage($page);
        $page->assertSee('This role has all permissions, including any added later, because it has the global admin permission. Its levels cannot be changed.');
        $page->assertDontSee('data-testid="roleLevels"', false)->assertDontSee('name="levels[money]" value="manage" checked', false);
        $page->assertSee('<input type="hidden" name="levels[money]" value="manage">', false);
        $page->assertSee('value="system.globalAdmin" checked', false);
        $page->assertSee('<input type="hidden" name="permissionsApart[]" value="members.secondFactor.reset">', false)->assertDontSee('value="members.secondFactor.reset" checked', false);
        $page->assertSee('value="System admin"', false);
    }

    public function test_a_person_who_may_not_change_roles_reads_that_the_system_admin_role_has_all_permissions(): void
    {
        $this->signInHolding(['system.role.view']);
        $roleId = $this->answerRole(['system.globalAdmin']);

        $page = $this->get('/admin/roles/'.$roleId);

        $page->assertSee('data-testid="roleHasAll"', false)->assertSee('This role has all permissions, including any added later, because it has the global admin permission.');
        $page->assertSee('data-testid="roleForm"', false)->assertSee('<fieldset disabled>', false)->assertDontSee('data-testid="roleLevels"', false);
    }

    public function test_a_role_without_the_global_admin_permission_offers_its_levels_as_before(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee', ['members' => 'edit'], ['members.secondFactor.reset']));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list($this->catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        $page = $this->get('/admin/roles/'.$roleId);

        $page->assertDontSee('data-testid="roleHasAll"', false)->assertSee('data-testid="roleLevels"', false);
        $page->assertSee('name="levels[members]" value="edit" checked', false)->assertSee('value="members.secondFactor.reset" checked', false);
    }

    public function test_a_refused_change_of_the_system_admin_role_s_levels_shows_the_server_s_sentence(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = $this->answerRole(['system.globalAdmin']);
        $this->api->answer('PATCH', '/api/v1/roles/'.$roleId, 422, A::refusal('roleHasAllPermissions', 'This role has all permissions, so its levels cannot be changed.'));

        $answer = $this->from('/admin/roles/'.$roleId)->patch('/admin/roles/'.$roleId, ['name' => 'System admin', 'levels' => ['money' => 'view'] + self::MANAGE, 'permissionsApart' => ['system.globalAdmin'], 'etag' => self::SAMPLE_TAG]);

        $answer->assertRedirect('/admin/roles/'.$roleId);
        $this->get('/admin/roles/'.$roleId)->assertSee('This role has all permissions, so its levels cannot be changed.');
    }

    public function test_the_list_of_roles_shows_all_extra_permissions_for_the_system_admin_role(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([
            A::role('admin', 'System admin', self::MANAGE, ['system.globalAdmin']),
            A::role('front', 'Employee', ['members' => 'edit'], ['members.secondFactor.reset', 'reports.reportRun.exportPersonalData']),
        ]));

        $page = $this->get('/admin/roles');

        $page->assertSeeInOrder(['System admin', 'Manage', 'data-label="Extra permissions">All</td>', 'Employee', 'Edit', 'data-label="Extra permissions">2</td>'], false);
    }

    /**
     * Answer the system admin role's page: the role with every area at manage and these permissions
     * apart, the catalogue with the global admin permission in it, and nobody holding the role.
     *
     * @param  list<string>  $apart  The permissions apart it carries.
     * @return string The role's id.
     */
    private function answerRole(array $apart): string
    {
        $roleId = A::id('admin');
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('admin', 'System admin', self::MANAGE, $apart));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list($this->catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        return $roleId;
    }

    /**
     * The short catalogue, with the global admin permission among those that stand apart.
     *
     * @return list<array<string, mixed>>
     */
    private function catalogue(): array
    {
        return [...A::catalogue(), A::permission('system.globalAdmin', 'system', 'apart', 'Give and change roles.')];
    }
}
