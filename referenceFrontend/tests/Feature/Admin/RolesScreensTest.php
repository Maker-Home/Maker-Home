<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminAnswers;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin screens for roles (docs/design.md PRM-3, PRM-7, PRM-8): what each page shows of what the API
 * answers, what each form sends, each refusal in the API's words, and the pages not offered to a person
 * the API says may not view the roles.
 */
final class RolesScreensTest extends AdminScreenTestCase
{
    public function test_the_roles_are_listed_with_their_levels_and_paged_by_the_apis_cursor(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Front desk', ['members' => 'work', 'money' => 'view'], ['members.secondFactor.reset'])], 'theNextPage'));

        $page = $this->get('/admin/roles?cursor=thisPage');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Roles');
        $page->assertSee('Front desk')->assertSeeInOrder(['Front desk', 'Work', 'View', 'None']);
        $page->assertSee('href="http://localhost/admin/roles?cursor=theNextPage"', false);
        $this->assertSame('thisPage', $this->api->callsTo('GET', '/api/v1/roles')[0]['query']['cursor']);
    }

    public function test_a_person_the_api_says_may_not_view_roles_is_not_offered_them_and_is_shown_the_refusal(): void
    {
        $this->signInHolding(['members.signIn.own']);
        $this->api->answer('GET', '/api/v1/roles', 403, A::refusal('permissionMissing', 'You may not see the roles.'));

        $page = $this->get('/admin/roles');

        self::assertAdminPage($page, 403);
        self::assertMenuLacks($page, 'Roles');
        $page->assertSee('You may not see the roles.')->assertDontSee('A developer\'s message the page never shows.');
        self::assertMenuLacks($this->get('/admin'), 'Roles');
    }

    public function test_the_new_role_form_offers_a_level_in_each_area_and_the_permissions_that_stand_apart(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $page = $this->get('/admin/roles/new');

        self::assertAdminPage($page);
        foreach (['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'] as $area) {
            $page->assertSee('name="levels['.$area.']"', false);
        }
        $page->assertSee('value="members.secondFactor.reset"', false)->assertSee('Reset another person&#039;s second factor.', false);
        $page->assertDontSee('value="system.role.view"', false);
        $this->assertSame('200', $this->api->callsTo('GET', '/api/v1/permissions')[0]['query']['limit']);
    }

    public function test_making_a_role_asks_for_a_fresh_proof_and_then_sends_the_role_as_typed(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $input = [
            'name' => 'Helpers',
            'levels' => ['members' => 'view', 'money' => 'none', 'events' => 'work', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'view', 'system' => 'none'],
            'permissionsApart' => ['members.secondFactor.reset'],
        ];

        $answer = $this->sendThroughFreshProof('POST', '/api/v1/roles', 201, A::role('helpers', 'Helpers'), '/admin/roles/new', 'POST', '/admin/roles', $input, 'createRole', []);

        $answer->assertRedirect('/admin/roles/'.A::id('helpers'))->assertSessionHas(AdminAnswers::DONE, 'The role was made.');
        $sent = $this->api->callsTo('POST', '/api/v1/roles')[1]['body'];
        $this->assertSame(['name' => 'Helpers', 'levels' => $input['levels'], 'permissionsApart' => ['members.secondFactor.reset']], $sent);
    }

    public function test_a_role_the_api_refuses_comes_back_to_its_form_with_the_field_marked(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('POST', '/api/v1/roles', 400, A::refusal('malformed', 'The role could not be made.', ['name' => 'A role needs a name.']));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $levels = array_fill_keys(['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'], 'none');

        $answer = $this->from('/admin/roles/new')->post('/admin/roles', ['name' => '', 'levels' => $levels]);

        $this->assertBackWithRefusal($answer, '/admin/roles/new', 'A role needs a name.', 'roleName');
    }

    public function test_a_level_that_is_not_one_of_the_four_is_refused_before_the_api_is_asked(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);

        $answer = $this->from('/admin/roles/new')->post('/admin/roles', ['name' => 'Helpers', 'levels' => ['members' => 'everything']]);

        $answer->assertRedirect('/admin/roles/new')->assertSessionHas(AdminAnswers::REFUSAL);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/roles'));
    }

    public function test_a_role_shows_its_form_and_who_holds_it(): void
    {
        $this->signInHolding(['system.role.view']);
        $roleId = A::id('front');
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Front desk', ['members' => 'work'], ['members.secondFactor.reset']));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([A::givenRole('holding', 'sam', 'Sample Holder', 'front', 'Front desk', lastUsedAt: '2030-01-10T12:00:00Z')]));

        $page = $this->get('/admin/roles/'.$roleId);

        self::assertAdminPage($page);
        $page->assertSee('value="Front desk"', false)->assertSee('value="members.secondFactor.reset" checked', false);
        $page->assertSee('Sample Holder')->assertSee('10 Jan 2030, 12:00 UTC');
        $this->assertSame($roleId, $this->api->callsTo('GET', '/api/v1/givenRoles')[0]['query']['roleId']);
    }

    public function test_a_role_the_api_does_not_find_is_not_found(): void
    {
        $this->signInHolding(['system.role.view']);
        $roleId = A::id('elsewhere');
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 404, A::refusal('notFound', 'There is no such role.'));

        self::assertAdminPage($this->get('/admin/roles/'.$roleId)->assertSee('There is no such role.'), 404);
    }

    public function test_changing_a_role_asks_for_a_proof_for_that_role_and_sends_all_it_says(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $levels = array_fill_keys(['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'], 'view');
        $input = ['name' => 'Front of house', 'levels' => $levels];

        $answer = $this->sendThroughFreshProof('PATCH', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Front of house'), '/admin/roles/'.$roleId, 'PATCH', '/admin/roles/'.$roleId, $input, 'changeRole', ['roleId' => $roleId]);

        $answer->assertRedirect('/admin/roles/'.$roleId)->assertSessionHas(AdminAnswers::DONE, 'The role was changed.');
        $this->assertSame(['name' => 'Front of house', 'levels' => $levels, 'permissionsApart' => []], $this->api->callsTo('PATCH', '/api/v1/roles/'.$roleId)[1]['body']);
    }

    public function test_retiring_a_role_someone_holds_shows_the_apis_refusal(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->answer('DELETE', '/api/v1/roles/'.$roleId, 409, A::refusal('roleStillHeld', 'Someone still holds this role. End each holding first.'));
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Front desk'));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        $answer = $this->from('/admin/roles/'.$roleId)->delete('/admin/roles/'.$roleId);

        $this->assertBackWithRefusal($answer, '/admin/roles/'.$roleId, 'Someone still holds this role. End each holding first.');
    }

    public function test_retiring_a_role_someone_holds_after_a_fresh_proof_goes_back_to_the_role_with_the_apis_refusal(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');

        $answer = $this->sendThroughFreshProof('DELETE', '/api/v1/roles/'.$roleId, 409, A::refusal('roleStillHeld', 'Someone still holds this role. End each holding first.'), '/admin/roles/'.$roleId, 'DELETE', '/admin/roles/'.$roleId, [], 'retireRole', ['roleId' => $roleId]);

        $answer->assertRedirect('/admin/roles/'.$roleId)->assertSessionHas(AdminAnswers::REFUSAL);
    }

    public function test_retiring_a_role_goes_on_to_the_roles(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->answer('DELETE', '/api/v1/roles/'.$roleId, 204);

        $this->delete('/admin/roles/'.$roleId)->assertRedirect('/admin/roles')->assertSessionHas(AdminAnswers::DONE, 'The role was retired.');
    }

    public function test_the_catalogue_shows_each_permission_and_links_to_who_holds_it(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/permissions/members.secondFactor.reset/holders', 200, A::list([
            ['person' => A::personSummary('sam', 'Sample Holder'), 'roles' => [A::roleSummary('admin', 'System admin')]],
        ]));

        $catalogue = $this->get('/admin/roles/permissions');

        self::assertAdminPage($catalogue);
        $catalogue->assertSee('Stands apart')->assertSee('A person only')->assertSee('Reads personal data');
        $catalogue->assertSee('href="http://localhost/admin/roles/permissions/members.secondFactor.reset"', false);
        $holders = $this->get('/admin/roles/permissions/members.secondFactor.reset');
        self::assertAdminPage($holders);
        $holders->assertSee('Sample Holder')->assertSee('System admin');
    }

    public function test_the_report_lists_every_holding_with_its_end_and_last_use(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([
            A::givenRole('first', 'sam', 'Sample Holder', 'front', 'Front desk', endsAt: '2030-03-01T00:00:00Z'),
            A::givenRole('second', 'alex', 'Another Holder', 'admin', 'System admin'),
        ]));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Sample Holder', 'Front desk', '1 Mar 2030, 00:00 UTC', 'Never', 'Another Holder', 'System admin', 'When ended', 'Never']);
    }

    public function test_a_person_is_found_by_the_apis_search(): void
    {
        $this->signInHolding(['system.role.view', 'members.person.list']);
        $this->api->answer('GET', '/api/v1/people', 200, A::list([A::person('sam', 'Sample Holder')]));

        $page = $this->get('/admin/roles/people?search=Sample');

        self::assertAdminPage($page);
        $page->assertSee('href="http://localhost/admin/roles/people/'.A::id('sam').'"', false);
        $this->assertSame('Sample', $this->api->callsTo('GET', '/api/v1/people')[0]['query']['search']);
    }

    public function test_a_person_shows_their_roles_what_they_may_do_and_the_give_form(): void
    {
        $this->signInHolding(['system.role.view']);
        $personId = A::id('sam');
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/givenRoles', 200, A::list([A::givenRole('holding', 'sam', 'Sample Holder', 'front', 'Front desk', endsAt: '2030-03-01T18:30:00Z')]));
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list([A::personPermission('members.person.list')]));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Front desk'), A::role('admin', 'System admin')]));
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('sam', 'Sample Holder'));

        $page = $this->get('/admin/roles/people/'.$personId);

        self::assertAdminPage($page);
        $page->assertSee('Sample Holder&#039;s roles', false)->assertSee('value="2030-03-01T18:30"', false);
        $page->assertSee('members.person.list')->assertSee('<option value="'.A::id('admin').'"', false);
    }

    public function test_giving_a_role_reads_its_end_in_the_organizations_zone_and_asks_for_a_proof(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin'], 'America/New_York');
        $personId = A::id('sam');
        $input = ['roleId' => A::id('front'), 'endsAt' => '2030-06-01T18:00'];

        $answer = $this->sendThroughFreshProof('POST', '/api/v1/people/'.$personId.'/givenRoles', 201, A::givenRole('holding', 'sam', 'Sample Holder', 'front', 'Front desk'), '/admin/roles/people/'.$personId, 'POST', '/admin/roles/people/'.$personId, $input, 'giveRole', ['personId' => $personId]);

        $answer->assertRedirect('/admin/roles/people/'.$personId)->assertSessionHas(AdminAnswers::DONE, 'The role was given.');
        $this->assertSame(['roleId' => A::id('front'), 'endsAt' => '2030-06-01T22:00:00Z'], $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/givenRoles')[1]['body']);
    }

    public function test_giving_ones_own_role_shows_the_apis_refusal(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/givenRoles', 422, A::refusal('ownRoles', 'You cannot change your own roles.'));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/givenRoles', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Front desk')]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, A::person('signedIn', 'Signed In'));

        $answer = $this->from('/admin/roles/people/'.$this->personId)->post('/admin/roles/people/'.$this->personId, ['roleId' => A::id('front'), 'endsAt' => '']);

        $this->assertBackWithRefusal($answer, '/admin/roles/people/'.$this->personId, 'You cannot change your own roles.');
        $this->assertSame(['roleId' => A::id('front')], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/givenRoles')[0]['body']);
    }

    public function test_an_end_that_is_not_a_moment_is_marked_before_the_api_is_asked(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $personId = A::id('sam');

        $answer = $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => 'next week']);

        $answer->assertRedirect('/admin/roles/people/'.$personId)->assertSessionHas(AdminAnswers::REFUSAL);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/givenRoles'));
    }

    public function test_changing_and_ending_a_holding_name_it_and_ask_for_a_proof_each(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $personId = A::id('sam');
        $givenRoleId = A::id('holding');
        $path = '/api/v1/people/'.$personId.'/givenRoles/'.$givenRoleId;

        $changed = $this->sendThroughFreshProof('PATCH', $path, 200, A::givenRole('holding', 'sam', 'Sample Holder', 'front', 'Front desk'), '/admin/roles/people/'.$personId, 'PATCH', '/admin/roles/people/'.$personId.'/'.$givenRoleId, ['endsAt' => ''], 'changeGivenRole', ['personId' => $personId, 'givenRoleId' => $givenRoleId]);

        $changed->assertRedirect('/admin/roles/people/'.$personId)->assertSessionHas(AdminAnswers::DONE, 'The end of the role was changed.');
        $this->assertSame(['endsAt' => null], $this->api->callsTo('PATCH', $path)[1]['body']);

        $this->api->answer('DELETE', $path, 409, A::refusal('lastSystemAdmin', 'The last system admin cannot be removed.'));
        $this->from('/admin/roles/people/'.$personId)->delete('/admin/roles/people/'.$personId.'/'.$givenRoleId)
            ->assertRedirect('/admin/roles/people/'.$personId)->assertSessionHas(AdminAnswers::REFUSAL);
    }
}
