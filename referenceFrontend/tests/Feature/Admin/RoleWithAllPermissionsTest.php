<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PermissionsFormAssertions;

/**
 * A role with All permissions, the global admin permission, has every permission (docs/design.md D295):
 * its page, which is its form, draws All permissions ticked and every card's cells and ticks ticked and disabled, and sends
 * All permissions as it is; the list of roles shows it with the badge All. A change the server refuses
 * is shown in the server's words.
 */
final class RoleWithAllPermissionsTest extends AdminScreenTestCase
{
    use PermissionsFormAssertions;

    public function test_the_system_admin_role_draws_all_permissions_ticked_and_every_other_box_ticked_and_disabled(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = $this->answerRole(['system.globalAdmin']);

        $page = $this->get('/admin/roles/'.$roleId);

        self::assertAdminPage($page);
        $boxes = self::permissionBoxes((string) $page->getContent());
        $this->assertTrue($boxes['system.globalAdmin']['checked']);
        $this->assertNull($boxes['system.globalAdmin']['withheld']);
        foreach (['members.person.view', 'events.session.publish', 'system.setting.edit'] as $key) {
            $this->assertTrue($boxes[$key]['checked'], $key);
            $this->assertNotNull($boxes[$key]['withheld'], $key);
        }
        $page->assertSee('mh-perms--all', false)->assertSee('value="System admin"', false);
    }

    public function test_the_system_admin_role_as_it_starts_keeps_its_two_marks_of_a_frontends_key_on_a_save(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = $this->answerRole(['system.globalAdmin', 'system.callerAddress.state', 'system.signIn.pass']);

        $page = $this->get('/admin/roles/'.$roleId);

        $boxes = self::permissionBoxes((string) $page->getContent());
        $sent = array_keys(array_filter($boxes, static fn (array $box): bool => $box['checked'] && $box['withheld'] === null));
        sort($sent);
        $this->assertSame(['system.callerAddress.state', 'system.globalAdmin', 'system.signIn.pass'], $sent, 'All permissions and the two marks are ticked and enabled, so the form sends all three.');
    }

    public function test_all_permissions_neither_ticks_nor_disables_a_mark_the_role_does_not_hold(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = $this->answerRole(['system.globalAdmin']);

        $boxes = self::permissionBoxes((string) $this->get('/admin/roles/'.$roleId)->getContent());

        foreach (['system.callerAddress.state', 'system.signIn.pass'] as $mark) {
            $this->assertFalse($boxes[$mark]['checked'], $mark);
            $this->assertNull($boxes[$mark]['withheld'], $mark);
        }
    }

    public function test_a_person_who_may_not_change_roles_reads_it_in_a_disabled_form(): void
    {
        $this->signInHolding(['system.role.view']);
        $roleId = $this->answerRole(['system.globalAdmin']);

        $page = $this->get('/admin/roles/'.$roleId);

        $page->assertSee('data-testid="roleForm"', false)->assertSee('<fieldset disabled class="mh-record__fields" data-testid="roleFields">', false)->assertSee('mh-perms--all', false);
    }

    public function test_a_refused_change_of_the_system_admin_role_shows_the_servers_sentence(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = $this->answerRole(['system.globalAdmin']);
        $this->api->respond('PATCH', '/api/v1/roles/'.$roleId, 422, A::refusal('roleHasAllPermissions', 'A role with all permissions may hold nothing else beside it.'));

        $response = $this->from('/admin/roles/'.$roleId)->patch('/admin/roles/'.$roleId, ['name' => 'System admin', 'drawnName' => 'System admin', 'permissions' => ['system.globalAdmin', 'members.person.view'], 'drawnPermissions' => ['system.globalAdmin'], 'etag' => self::SAMPLE_TAG, 'reviewed' => '1']);

        $response->assertRedirect('/admin/roles/'.$roleId);
        $this->assertSame(['system.globalAdmin', 'members.person.view'], $this->api->callsTo('PATCH', '/api/v1/roles/'.$roleId)[0]['body']['permissions'] ?? null);
        $this->get('/admin/roles/'.$roleId)->assertSee('A role with all permissions may hold nothing else beside it.');
    }

    public function test_the_list_of_roles_shows_the_badge_all_for_the_system_admin_role(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([
            A::role('admin', 'System admin', ['system.globalAdmin']),
            A::role('front', 'Employee', ['members.secondFactor.reset', 'reports.reportRun.exportPersonalData']),
        ]));

        $page = $this->get('/admin/roles');

        $page->assertSeeInOrder(['System admin', 'data-testid="roleAll">All</span>', 'data-label="Members">All</td>', 'Employee', 'data-label="Members">1 of 84</td>', 'data-label="Reports">1 of 8</td>'], false);
    }

    /**
     * Answer the system admin role's page: the role with these permissions, the catalogue, no other role,
     * and nobody holding it.
     *
     * @param  list<string>  $permissions  The permissions it holds.
     * @return string The role's id.
     */
    private function answerRole(array $permissions): string
    {
        $roleId = A::id('admin');
        $this->api->fallback('GET', '/api/v1/roles/'.$roleId, 200, A::role('admin', 'System admin', $permissions));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/roleGrants', 200, A::list([]));

        return $roleId;
    }
}
