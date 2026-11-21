<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Roles\ListGivenRoles;
use App\Http\Controllers\Admin\Roles\ShowPersonRoles;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin screens for roles (docs/design.md PRM-3, PRM-7, PRM-8): what each page shows of what the API
 * answers, what each form sends, each refusal in the API's words, and the pages not offered to a person
 * the API says may not view the roles.
 */
final class RolesScreensTest extends AdminScreenTestCase
{
    /** The version tag of a role and of a holding as the contract's samples give them, which a form drawn from them sends back. */
    private const string TAG = '"rbe701ba0d5e06b83a2dac5f435fad6dd"';

    /** The version tag of the setting of who has a shell, as {@see shellSetting()} gives it. */
    private const string SHELL_TAG = '"ra363032e4fa3c6e7a9b89e45c94d80c4"';

    public function test_the_roles_are_listed_with_their_levels_and_paged_by_the_apis_cursor(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee', ['members' => 'edit', 'money' => 'view'], ['members.secondFactor.reset'])], 'theNextPage'));

        $page = $this->get('/admin/roles?cursor=thisPage');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Roles');
        $page->assertSee('Employee')->assertSeeInOrder(['Employee', 'Edit', 'View', 'None']);
        $page->assertSee('href="http://localhost/admin/roles?cursor=theNextPage"', false);
        $this->assertSame('thisPage', $this->api->callsTo('GET', '/api/v1/roles')[0]['query']['cursor']);
    }

    public function test_a_person_the_api_says_may_not_view_roles_is_not_offered_them_and_is_shown_the_refusal(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/roles', 403, A::refusal('permissionMissing', 'You may not see the roles.'));

        $page = $this->get('/admin/roles');

        self::assertAdminPage($page, 403);
        self::assertMenuDisables($page, 'Roles');
        $page->assertSee('You may not see the roles.')->assertDontSee('A developer\'s message the page never shows.');
        $this->api->answer('GET', '/api/v1/queues', 200, A::list([]));
        self::assertMenuDisables($this->get('/admin')->assertOk(), 'Roles');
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

    public function test_making_a_role_asks_for_a_reauthentication_and_then_sends_the_role_as_typed(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $input = [
            'name' => 'Helpers',
            'levels' => ['members' => 'view', 'money' => 'none', 'events' => 'edit', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'view', 'system' => 'none'],
            'permissionsApart' => ['members.secondFactor.reset'],
        ];

        $answer = $this->sendThroughReauthentication('POST', '/api/v1/roles', 201, A::role('helpers', 'Helpers'), '/admin/roles/new', 'POST', '/admin/roles', $input, 'createRole', []);

        $answer->assertRedirect('/admin/roles/'.A::id('helpers'))->assertSessionHas(AdminFeedback::DONE, 'The role was created.');
        $sent = $this->api->callsTo('POST', '/api/v1/roles')[1]['body'];
        $this->assertSame(['name' => 'Helpers', 'levels' => $input['levels'], 'permissionsApart' => ['members.secondFactor.reset']], $sent);
    }

    public function test_a_role_the_api_refuses_comes_back_to_its_form_with_the_field_marked(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('POST', '/api/v1/roles', 400, A::refusal('malformed', 'The role could not be created.', ['name' => 'A role needs a name.']));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $levels = array_fill_keys(['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'], 'none');

        $answer = $this->from('/admin/roles/new')->post('/admin/roles', ['name' => '', 'levels' => $levels]);

        $this->assertBackWithRefusal($answer, '/admin/roles/new', 'A role needs a name.', 'roleName');
    }

    public function test_a_level_that_is_not_one_of_the_four_is_refused_before_the_api_is_asked(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);

        $answer = $this->from('/admin/roles/new')->post('/admin/roles', ['name' => 'Helpers', 'levels' => ['members' => 'everything']]);

        $answer->assertRedirect('/admin/roles/new')->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/roles'));
    }

    public function test_a_role_shows_its_form_and_who_holds_it(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee', ['members' => 'edit'], ['members.secondFactor.reset']));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([A::givenRole('holding', 'sam', 'Sample Holder', 'front', 'Employee', lastUsedAt: '2030-01-10T12:00:00Z')]));

        $page = $this->get('/admin/roles/'.$roleId);

        self::assertAdminPage($page);
        $page->assertSee('value="Employee"', false)->assertSee('value="members.secondFactor.reset" checked', false);
        $page->assertSee('name="levels[members]" value="edit" checked', false)->assertDontSee('<select', false);
        $page->assertSee('Sample Holder')->assertSee('10 Jan 2030, 12:00 UTC');
        $page->assertSee('data-testid="retireRole"', false)->assertSee('<summary class="btn btn-outline-danger">Delete the role</summary>', false);
        $this->assertSame($roleId, $this->api->callsTo('GET', '/api/v1/givenRoles')[0]['query']['roleId']);
    }

    public function test_the_membership_role_is_shown_with_certifications_at_edit(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('membership');
        $levels = ['members' => 'manage', 'money' => 'edit', 'events' => 'view', 'certifications' => 'edit', 'access' => 'view', 'messages' => 'edit', 'reports' => 'view', 'system' => 'none'];
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('membership', 'Membership', $levels));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        $page = $this->get('/admin/roles/'.$roleId);

        self::assertAdminPage($page);
        $page->assertSee('value="Membership"', false)->assertSee('name="levels[certifications]" value="edit" checked', false);
        $page->assertDontSee('name="levels[certifications]" value="view" checked', false);
    }

    public function test_a_role_with_a_level_the_frontend_does_not_know_is_shown_as_an_answer_the_page_cannot_read_and_offers_no_form(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->answerWithAValueAdded('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee', ['money' => 'audit']));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        $page = $this->get('/admin/roles/'.$roleId);

        self::assertAdminPage($page, 502);
        $page->assertSee('data-code="unexpected"', false)->assertSee('The member system gave an answer this page cannot read.');
        $page->assertDontSee('data-testid="roleForm"', false);
    }

    public function test_a_role_the_api_does_not_find_is_not_found(): void
    {
        $this->signInHolding(['system.role.view']);
        $roleId = A::id('elsewhere');
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 404, A::refusal('notFound', 'There is no such role.'));

        self::assertAdminPage($this->get('/admin/roles/'.$roleId)->assertSee('There is no such role.'), 404);
    }

    public function test_changing_a_role_asks_for_a_reauthentication_for_that_role_and_sends_all_it_says(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $levels = array_fill_keys(['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'], 'view');
        $input = ['name' => 'Front of house', 'levels' => $levels, 'etag' => self::TAG];

        $answer = $this->sendThroughReauthentication('PATCH', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Front of house'), '/admin/roles/'.$roleId, 'PATCH', '/admin/roles/'.$roleId, $input, 'changeRole', ['roleId' => $roleId]);

        $answer->assertRedirect('/admin/roles/'.$roleId)->assertSessionHas(AdminFeedback::DONE, 'The role was changed.');
        $this->assertSame(['name' => 'Front of house', 'levels' => $levels, 'permissionsApart' => []], $this->api->callsTo('PATCH', '/api/v1/roles/'.$roleId)[1]['body']);
    }

    public function test_a_change_sent_from_its_review_draws_the_dialog_over_the_role_since_the_review_cannot_be_opened_again(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $levels = array_fill_keys(['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'], 'view');
        $this->api->answer('PATCH', '/api/v1/roles/'.$roleId, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());

        $answer = $this->from('/admin/roles/'.$roleId.'/review')->patch('/admin/roles/'.$roleId, ['name' => 'Front of house', 'levels' => $levels, 'etag' => self::TAG]);

        $answer->assertRedirect('/admin/roles/'.$roleId);
        $this->assertSame('/admin/roles/'.$roleId, session(Reauthentications::DIALOG_KEY.'.shownAt'));
        $this->assertSame('/admin/roles/'.$roleId, session(Reauthentications::DIALOG_KEY.'.sendTo'));
    }

    public function test_retiring_a_role_someone_holds_shows_the_apis_refusal(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->answer('DELETE', '/api/v1/roles/'.$roleId, 409, A::refusal('roleStillHeld', 'Someone still holds this role. End each holding first.'));
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee'));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        $answer = $this->from('/admin/roles/'.$roleId)->delete('/admin/roles/'.$roleId, ['etag' => self::TAG]);

        $this->assertBackWithRefusal($answer, '/admin/roles/'.$roleId, 'Someone still holds this role. End each holding first.');
    }

    public function test_retiring_a_role_someone_holds_after_a_reauthentication_goes_back_to_the_role_with_the_apis_refusal(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');

        $answer = $this->sendThroughReauthentication('DELETE', '/api/v1/roles/'.$roleId, 409, A::refusal('roleStillHeld', 'Someone still holds this role. End each holding first.'), '/admin/roles/'.$roleId, 'DELETE', '/admin/roles/'.$roleId, ['etag' => self::TAG], 'retireRole', ['roleId' => $roleId]);

        $answer->assertRedirect('/admin/roles/'.$roleId)->assertSessionHas(AdminFeedback::REFUSAL);
    }

    public function test_retiring_a_role_goes_on_to_the_roles(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->answer('DELETE', '/api/v1/roles/'.$roleId, 204);

        $this->delete('/admin/roles/'.$roleId, ['etag' => self::TAG])->assertRedirect('/admin/roles')->assertSessionHas(AdminFeedback::DONE, 'The role was deleted.');
    }

    public function test_the_catalogue_shows_each_permission_and_links_to_who_holds_it(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/permissions/members.secondFactor.reset/holders', 200, A::list([
            ['etag' => '"rc11219d1e4384e3a499a38336d53a0ec"', 'person' => A::personSummary('sam', 'Sample Holder'), 'roles' => [A::roleSummary('admin', 'System admin')], 'certifications' => [], 'limitedTo' => []],
        ]));

        $catalogue = $this->get('/admin/roles/permissions');

        self::assertAdminPage($catalogue);
        $catalogue->assertSee('>Extra</span>', false)->assertDontSee('>People only</span>', false)->assertSee('Can see personal data');
        $catalogue->assertSeeInOrder(['Reset another person&#039;s second factor.', 'members.secondFactor.reset'], false);
        $catalogue->assertSee('href="http://localhost/admin/roles/permissions/members.secondFactor.reset"', false);
        $holders = $this->get('/admin/roles/permissions/members.secondFactor.reset');
        self::assertAdminPage($holders);
        $holders->assertSee('Sample Holder')->assertSee('System admin')->assertSee('Reset another person&#039;s second factor.', false);
        $holders->assertSee('<title>Who has this permission · ', false)->assertDontSee('members.secondFactor.reset</', false);
    }

    public function test_the_report_lists_every_holding_with_its_end_and_last_use(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([
            A::givenRole('first', 'sam', 'Sample Holder', 'front', 'Employee', endsAt: '2030-03-01T00:00:00Z'),
            A::givenRole('second', 'alex', 'Another Holder', 'admin', 'System admin'),
        ]));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Sample Holder', 'Employee', '1 Mar 2030, 00:00 UTC', 'Not used yet', 'Another Holder', 'System admin', 'No end date', 'Not used yet']);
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

    public function test_a_person_shows_their_roles_and_what_they_may_do_and_a_person_who_may_not_change_roles_is_shown_each_change_disabled(): void
    {
        $personId = A::id('sam');
        $script = function () use ($personId): void {
            $this->api->answer('GET', '/api/v1/people/'.$personId, 200, ['etag' => '"r76235e7582c7771e81cd76a05f8d6d8d"', ...A::person('sam', 'Sample Holder'), 'roles' => [A::givenRole('holding', 'sam', 'Sample Holder', 'front', 'Employee', endsAt: '2030-03-01T18:30:00Z')]]);
            $this->api->answer('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list([A::personPermission('members.person.list'), A::personPermission('members.unknown.thing')]));
            $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        };
        $this->signInHolding(['system.role.view']);
        $script();

        $page = $this->get('/admin/roles/people/'.$personId);

        self::assertAdminPage($page);
        $page->assertSee('Sample Holder&#039;s roles', false);
        $this->assertMatchesRegularExpression('#<fieldset class="row g-2 align-items-end" disabled>.*?name="endsAt" value="2030-03-01T18:30"#s', (string) $page->getContent(), 'The end is drawn disabled with its value.');
        $page->assertSee('List people.')->assertDontSee('members.person.list')->assertSee('members.unknown.thing', false);
        foreach (['giveRole', 'changeRoleEnd', 'endRole'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        $page->assertDontSee('data-mh-confirm-action', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/roles'), 'The form that gives a role is a page of its own.');
        $this->assertControlsDisabledNotLeftOut('/admin/roles/people/'.$personId, [PermissionKey::SystemRoleView], $script);
    }

    public function test_giving_a_role_reads_its_end_in_the_organizations_zone_and_asks_for_a_reauthentication(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin'], 'America/New_York');
        $personId = A::id('sam');
        $input = ['roleId' => A::id('front'), 'endsAt' => '2030-06-01T18:00'];

        $answer = $this->sendThroughReauthentication('POST', '/api/v1/people/'.$personId.'/givenRoles', 201, A::givenRole('holding', 'sam', 'Sample Holder', 'front', 'Employee'), '/admin/roles/people/'.$personId, 'POST', '/admin/roles/people/'.$personId, $input, 'giveRole', ['personId' => $personId]);

        $answer->assertRedirect('/admin/roles/people/'.$personId)->assertSessionHas(AdminFeedback::DONE, 'The role was given.');
        $this->assertSame(['roleId' => A::id('front'), 'endsAt' => '2030-06-01T22:00:00Z'], $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/givenRoles')[1]['body']);
    }

    public function test_giving_ones_own_role_shows_the_apis_refusal(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/givenRoles', 422, A::refusal('ownRoles', 'You cannot change your own roles.'));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee')]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, A::person('signedIn', 'Signed In'));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([]));

        $answer = $this->from('/admin/roles/people/'.$this->personId)->post('/admin/roles/people/'.$this->personId, ['roleId' => A::id('front'), 'endsAt' => '']);

        $this->assertBackWithRefusal($answer, '/admin/roles/people/'.$this->personId.'/give', 'You cannot change your own roles.');
        $this->assertSame(['roleId' => A::id('front')], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/givenRoles')[0]['body']);
    }

    public function test_an_end_that_is_not_a_moment_is_marked_before_the_api_is_asked(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $personId = A::id('sam');

        $answer = $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => 'next week']);

        $answer->assertStatus(303)->assertRedirect('/admin/roles/people/'.$personId.'/give')->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/givenRoles'));
    }

    public function test_changing_and_ending_a_holding_name_it_and_ask_for_a_reauthentication_each(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $personId = A::id('sam');
        $givenRoleId = A::id('holding');
        $path = '/api/v1/people/'.$personId.'/givenRoles/'.$givenRoleId;

        $changed = $this->sendThroughReauthentication('PATCH', $path, 200, A::givenRole('holding', 'sam', 'Sample Holder', 'front', 'Employee'), '/admin/roles/people/'.$personId, 'PATCH', '/admin/roles/people/'.$personId.'/'.$givenRoleId, ['endsAt' => '', 'etag' => self::TAG], 'changeGivenRole', ['personId' => $personId, 'givenRoleId' => $givenRoleId]);

        $changed->assertRedirect('/admin/roles/people/'.$personId)->assertSessionHas(AdminFeedback::DONE, 'The end date was saved.');
        $this->assertSame(['endsAt' => null], $this->api->callsTo('PATCH', $path)[1]['body']);

        $this->api->answer('DELETE', $path, 409, A::refusal('lastSystemAdmin', 'The last system admin cannot be removed.'));
        $this->from('/admin/roles/people/'.$personId)->delete('/admin/roles/people/'.$personId.'/'.$givenRoleId)
            ->assertRedirect('/admin/roles/people/'.$personId)->assertSessionHas(AdminFeedback::REFUSAL);
    }

    public function test_people_found_to_give_a_role_are_told_apart_by_their_email(): void
    {
        $this->signInHolding(['system.role.view', 'members.person.list']);
        $this->api->answer('GET', '/api/v1/people', 200, A::list([
            ['id' => A::id('first'), 'etag' => '"r440836e3ba9a933a31b25907bdbccb9b"', 'displayName' => 'Sample Holder', 'email' => 'first@example.org'],
            ['id' => A::id('second'), 'etag' => '"ra8aed7832bb16832c05630116719ff4c"', 'displayName' => 'Sample Holder', 'email' => 'second@example.org'],
        ]));

        $page = $this->get('/admin/roles/people?search=Sample');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Sample Holder', 'first@example.org', 'Sample Holder', 'second@example.org']);
        $page->assertSee('minlength="2" maxlength="100"', false);
    }

    public function test_a_search_the_api_refuses_is_answered_with_the_status_of_its_refusal(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/people', 403, A::refusal('permissionMissing', 'You may not list people.'));

        $page = $this->get('/admin/roles/people?search=Sample');

        self::assertAdminPage($page, 403);
        $page->assertSee('You may not list people.')->assertSee('name="search"', false);
    }

    public function test_a_refused_change_with_every_permission_apart_unticked_comes_back_unticked(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $levels = array_fill_keys(['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'], 'none');
        $this->api->answer('PATCH', '/api/v1/roles/'.$roleId, 400, A::refusal('malformed', 'The role could not be changed.', ['name' => 'A role needs a name.']));
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee', [], ['members.secondFactor.reset']));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        $answer = $this->from('/admin/roles/'.$roleId)->patch('/admin/roles/'.$roleId, ['name' => '', 'levels' => $levels, 'etag' => self::TAG]);

        $answer->assertRedirect('/admin/roles/'.$roleId);
        $sent = $this->api->callsTo('PATCH', '/api/v1/roles/'.$roleId)[0]['body'];
        $this->assertIsArray($sent);
        $this->assertSame([], $sent['permissionsApart'] ?? null);
        $page = $this->get('/admin/roles/'.$roleId);
        $page->assertSee('A role needs a name.')->assertSee('value="members.secondFactor.reset"', false)->assertDontSee('value="members.secondFactor.reset" checked', false);
    }

    public function test_a_role_on_its_first_view_shows_its_own_permissions_apart_ticked_and_the_contracts_name_limit(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee', [], ['members.secondFactor.reset']));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        $page = $this->get('/admin/roles/'.$roleId);

        $page->assertSee('value="members.secondFactor.reset" checked', false)->assertSee('maxlength="100"', false)->assertDontSee('maxlength="80"', false);
    }

    public function test_a_refused_change_of_one_holdings_end_is_marked_on_that_holding_and_on_no_other(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin'], 'America/New_York');
        $personId = A::id('sam');
        $first = A::id('first');
        $path = '/api/v1/people/'.$personId.'/givenRoles/'.$first;
        $this->api->answer('PATCH', $path, 400, A::refusal('malformed', 'The end could not be changed.', ['endsAt' => 'The end must be in the future.']));

        $answer = $this->from('/admin/roles/people/'.$personId)->patch('/admin/roles/people/'.$personId.'/'.$first, ['holding' => $first, 'endsAt' => '2020-01-01T10:00', 'etag' => self::TAG]);

        $answer->assertRedirect('/admin/roles/people/'.$personId);
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, ['etag' => '"r76235e7582c7771e81cd76a05f8d6d8d"', ...A::person('sam', 'Sample Holder'), 'roles' => [
            A::givenRole('first', 'sam', 'Sample Holder', 'front', 'Employee', endsAt: '2030-03-01T18:30:00Z'),
            A::givenRole('second', 'sam', 'Sample Holder', 'admin', 'System admin', endsAt: '2030-04-01T18:30:00Z'),
        ]]);
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/permissions', 403, A::refusal('permissionMissing', 'You may not see the roles.'));
        $html = (string) $this->get('/admin/roles/people/'.$personId)->getContent();

        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="ends-'.$first.'" name="endsAt" value="2020-01-01T10:00"/', $html);
        $this->assertStringContainsString('id="ends-'.$first.'-error">The end must be in the future.', $html);
        $this->assertMatchesRegularExpression('/class="form-control" id="ends-'.A::id('second').'" name="endsAt" value="2030-04-01T14:30"/', $html);
        $this->assertStringNotContainsString('id="ends-'.A::id('second').'-error"', $html);
        $this->assertStringContainsString('id="ends-'.$first.'-hint">Leave empty for no end date. Times are in America/New_York.', $html);
    }

    public function test_a_holdings_end_goes_with_its_tag_and_a_change_made_since_is_drawn_in_the_servers_words_with_the_holdings_as_they_stand(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin'], 'America/New_York');
        $personId = A::id('sam');
        $first = A::id('first');
        $sent = '"r1f1f1f1f1f1f1f1f1f1f1f1f1f1f1f1f"';
        $newer = '"r2e2e2e2e2e2e2e2e2e2e2e2e2e2e2e2e"';
        $path = '/api/v1/people/'.$personId.'/givenRoles/'.$first;
        $this->api->answer('PATCH', $path, 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, ['etag' => '"r76235e7582c7771e81cd76a05f8d6d8d"', ...A::person('sam', 'Sample Holder'), 'roles' => [
            [...A::givenRole('first', 'sam', 'Sample Holder', 'front', 'Employee', endsAt: '2030-05-01T18:30:00Z'), 'etag' => $newer],
            A::givenRole('second', 'sam', 'Sample Holder', 'admin', 'System admin', endsAt: '2030-04-01T18:30:00Z'),
        ]]);
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/permissions', 403, A::refusal('permissionMissing', 'You may not see the roles.'));

        $this->from('/admin/roles/people/'.$personId)->patch('/admin/roles/people/'.$personId.'/'.$first, ['holding' => $first, 'endsAt' => '', 'etag' => $sent])
            ->assertRedirect('/admin/roles/people/'.$personId);
        $html = (string) $this->get('/admin/roles/people/'.$personId)->getContent();

        $this->assertSame($sent, $this->api->callsTo('PATCH', $path)[0]['headers']['If-Match'] ?? null, 'The end goes with the tag its form was drawn with.');
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $html);
        $this->assertMatchesRegularExpression('#name="holding" value="'.$first.'">\s*<input type="hidden" name="etag" value="'.preg_quote(e($sent), '#').'">#', $html, 'The holding\'s form keeps the tag it was sent with.');
        $this->assertMatchesRegularExpression('#name="holding" value="'.A::id('second').'">\s*<input type="hidden" name="etag" value="'.preg_quote(e(self::TAG), '#').'">#', $html, 'Every other holding carries its own.');
        $this->assertMatchesRegularExpression('/class="form-control" id="ends-'.A::id('second').'" name="endsAt" value="2030-04-01T14:30"/', $html, 'The page is drawn from the holdings as they now stand.');
    }

    public function test_a_refused_end_on_the_give_form_comes_back_to_the_forms_own_page_marked_with_what_was_chosen(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $personId = A::id('sam');
        $this->api->answer('POST', '/api/v1/people/'.$personId.'/givenRoles', 400, A::refusal('malformed', 'The role could not be given.', ['endsAt' => 'The end must be in the future.']));

        $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => '2020-01-01T10:00'])
            ->assertStatus(303)->assertRedirect('/admin/roles/people/'.$personId.'/give');

        $this->api->answer('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee')]));
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, A::person('sam', 'Sample Holder'));
        $this->api->answer('GET', '/api/v1/areas', 200, A::list([]));
        $html = (string) $this->get('/admin/roles/people/'.$personId.'/give')->getContent();

        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="giveEndsAt" name="endsAt" value="2020-01-01T10:00"/', $html);
        $this->assertStringContainsString('id="giveEndsAtError">The end must be in the future.', $html);
        $this->assertStringContainsString('<option value="'.A::id('front').'" selected>Employee</option>', $html);
        $this->assertMatchesRegularExpression('#<div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1">\s*<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="malformed">#', $html);
    }

    public function test_the_role_form_is_sent_to_the_review_step_and_never_straight_to_the_save(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee'));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        $page = $this->get('/admin/roles/'.$roleId);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('/<form method="post" action="http:\/\/localhost\/admin\/roles\/'.$roleId.'\/review"[^>]*id="roleForm">/', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary" data-testid="reviewRoleChange">Review the change</button>', $html);
        $this->assertStringNotContainsString('confirmRoleChange', $html);
        $this->assertStringNotContainsString('name="_method" value="PATCH"', $html);
    }

    public function test_the_review_shows_the_stored_role_against_the_change_and_the_first_page_of_holders_whatever_the_cursor(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee', ['members' => 'edit'], ['members.secondFactor.reset']));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list([...A::catalogue(), A::permission('system.backup.run', 'system', 'apart', 'Make a backup now.')]));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([
            A::givenRole('first', 'sam', 'Sample Holder', 'front', 'Employee'),
            A::givenRole('second', 'alex', 'Another Holder', 'front', 'Employee'),
        ], 'morePeople'));
        $levels = ['members' => 'view', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'];

        $page = $this->from('/admin/roles/'.$roleId.'?cursor=lastPage')->post('/admin/roles/'.$roleId.'/review', ['name' => 'Front of house', 'levels' => $levels, 'permissionsApart' => ['system.backup.run']]);

        self::assertAdminPage($page);
        $html = (string) preg_replace('/\s+/', ' ', (string) $page->getContent());
        $this->assertStringContainsString('<th scope="row">Members</th> <td>Edit</td> <td>View <span class="badge bg-warning-lt">Changed</span></td>', $html);
        $this->assertStringContainsString('<th scope="row">Money</th> <td>None</td> <td>None </td>', $html);
        $this->assertStringContainsString('<td>Employee</td> <td>Front of house <span class="badge bg-warning-lt">Changed</span></td>', $html);
        $page->assertSeeInOrder(['Added:', 'Make a backup now.', 'Taken away:', 'Reset another person'], false);
        $page->assertSeeInOrder(['Who this affects', 'Sample Holder', 'Another Holder', 'More people have this role than are listed here'], false);
        $this->assertArrayNotHasKey('cursor', $this->api->callsTo('GET', '/api/v1/givenRoles')[0]['query'], 'The first page, whatever page the role\'s own page was on.');
        $this->assertSame($roleId, $this->api->callsTo('GET', '/api/v1/givenRoles')[0]['query']['roleId']);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/roles/'.$roleId), 'Nothing is saved at the review.');
        $this->assertMatchesRegularExpression('/<form method="post" action="http:\/\/localhost\/admin\/roles\/'.$roleId.'" class="mt-3" data-mh-page data-testid="roleChangeSend"> <input type="hidden" name="_token"[^>]*> <input type="hidden" name="_method" value="PATCH">/', $html);
        $this->assertStringContainsString('<input type="hidden" name="name" value="Front of house">', $html);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $html, 'The change goes with the tag of the role as the review read it.');
        $this->assertStringContainsString('<input type="hidden" name="levels[members]" value="view">', $html);
        $this->assertStringContainsString('<input type="hidden" name="permissionsApart[]" value="system.backup.run">', $html);
        $this->assertStringNotContainsString('name="permissionsApart[]" value="members.secondFactor.reset"', $html);
    }

    public function test_the_review_of_a_role_nobody_holds_says_the_change_reaches_nobody_and_an_unchanged_list_says_so(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee'));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));
        $levels = ['members' => 'none', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'];

        $page = $this->post('/admin/roles/'.$roleId.'/review', ['name' => 'Employee', 'levels' => $levels]);

        self::assertAdminPage($page);
        $page->assertSee('Nobody has this role, so the change affects nobody now.')->assertSee('data-testid="apartUnchanged">No change.</p>', false)->assertDontSee('data-testid="changedLevel"', false);
    }

    public function test_a_review_sent_without_a_level_for_each_area_goes_back_to_the_role_with_the_fault_and_asks_nothing(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee'));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        $this->from('/admin/roles/'.$roleId)->post('/admin/roles/'.$roleId.'/review', ['name' => 'Employee', 'levels' => ['members' => 'view']])
            ->assertRedirect('/admin/roles/'.$roleId)->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/roles/'.$roleId));
    }

    public function test_the_new_role_form_is_sent_by_its_own_button(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $this->get('/admin/roles/new')->assertSee('<button type="submit" class="btn btn-primary">Create the role</button>', false)->assertDontSee('confirmRoleChange', false);
    }

    public function test_a_holding_answered_without_its_person_whole_is_shown_as_the_unexpected_refusal_on_every_roles_page(): void
    {
        $roleId = A::id('front');
        $personId = A::id('sam');
        $broken = ['etag' => '"r370bfaae5351cfab39203fc55911aa89"', ...A::givenRole('first', 'sam', 'Sample Holder', 'front', 'Employee'), 'person' => []];

        $this->signInHolding(['system.role.view']);
        $this->api->answerOutsideTheContract('GET', '/api/v1/givenRoles', 200, A::list([$broken]));
        $page = $this->get('/admin/roles/holdings');
        self::assertAdminPage($page, 502);
        $page->assertSee('data-code="unexpected"', false)->assertSee('The member system gave an answer this page cannot read.');

        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee'));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answerOutsideTheContract('GET', '/api/v1/givenRoles', 200, A::list([$broken]));
        self::assertAdminPage($this->get('/admin/roles/'.$roleId), 502);

        $this->signInHolding(['system.role.view']);
        $this->api->answerOutsideTheContract('GET', '/api/v1/permissions/members.secondFactor.reset/holders', 200, A::list([['etag' => '"rcd79f1af33fe776b9d91181c227d3345"', 'roles' => [A::roleSummary('front', 'Employee')]]]));
        self::assertAdminPage($this->get('/admin/roles/permissions/members.secondFactor.reset'), 502);

        $this->signInHolding(['system.role.view']);
        $this->api->answerOutsideTheContract('GET', '/api/v1/people/'.$personId, 200, ['etag' => '"r76235e7582c7771e81cd76a05f8d6d8d"', ...A::person('sam', 'Sample Holder'), 'roles' => [$broken]]);
        self::assertAdminPage($this->get('/admin/roles/people/'.$personId), 502);
    }

    public function test_the_report_shows_who_has_a_shell_beside_every_system_admin_and_those_listed_who_are_not_one_now(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view', 'system.setting.manage']);
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('sam'), A::id('gone')]));
        $this->api->answer('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([
            ['etag' => '"rc11219d1e4384e3a499a38336d53a0ec"', 'person' => A::personSummary('sam', 'Sample Holder'), 'roles' => [A::roleSummary('admin', 'System admin')], 'certifications' => [], 'limitedTo' => []],
            ['etag' => '"r87db82ed1a57ef5aad3ebb7b11c0ae3c"', 'person' => A::personSummary('alex', 'Another Holder'), 'roles' => [A::roleSummary('admin', 'System admin')], 'certifications' => [], 'limitedTo' => []],
        ]));

        $this->api->answer('GET', '/api/v1/people/'.A::id('gone').'/permissions', 200, A::list([A::personPermission('system.role.view')]));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('name="shellAccess[]" value="'.A::id('sam').'" checked', $html);
        $this->assertStringContainsString('name="shellAccessListed[]" value="'.A::id('sam').'"', $html);
        $this->assertStringContainsString('name="shellAccessListed[]" value="'.A::id('gone').'"', $html);
        $this->assertStringNotContainsString('name="shellAccessListed[]" value="'.A::id('alex').'"', $html);
        $this->assertMatchesRegularExpression('/name="shellAccess\[\]" value="'.A::id('alex').'"\s*>/', $html);
        $page->assertSeeInOrder(['Sample Holder', 'Another Holder', 'Listed, but no longer a system admin', A::id('gone')]);
        $page->assertSee('Save the list')->assertSee('action="http://localhost/admin/roles/shellAccess"', false);
        $this->assertSame('200', $this->api->callsTo('GET', '/api/v1/permissions/system.globalAdmin/holders')[0]['query']['limit']);
    }

    public function test_the_shell_card_reads_every_page_of_holders_and_never_calls_a_person_it_may_not_see_no_longer_an_admin(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view', 'system.setting.manage']);
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('second'), A::id('hidden'), A::id('gone')]));
        $this->api->answer('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([['etag' => '"rb40a305994ee80a0eab54576f134527f"', 'person' => A::personSummary('first', 'First Holder'), 'roles' => [], 'certifications' => [], 'limitedTo' => []]], 'pageTwo'));
        $this->api->answer('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([['etag' => '"r1171bd101080fc784c41b86d550f50f1"', 'person' => A::personSummary('second', 'Second Holder'), 'roles' => [], 'certifications' => [], 'limitedTo' => []]]));
        $this->api->answer('GET', '/api/v1/people/'.A::id('hidden').'/permissions', 404, A::refusal('notFound', 'There is no such person.'));
        $this->api->answer('GET', '/api/v1/people/'.A::id('gone').'/permissions', 200, A::list([A::personPermission('system.role.view')], 'more'));
        $this->api->answer('GET', '/api/v1/people/'.A::id('gone').'/permissions', 200, A::list([]));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $holderCalls = $this->api->callsTo('GET', '/api/v1/permissions/system.globalAdmin/holders');
        $this->assertCount(2, $holderCalls);
        $this->assertSame('pageTwo', $holderCalls[1]['query']['cursor'] ?? null);
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/people/'.A::id('gone').'/permissions'), 'Every page of what the person holds is read.');
        $this->assertStringContainsString('name="shellAccess[]" value="'.A::id('second').'" checked', (string) $page->getContent());
        $page->assertSeeInOrder(['First Holder', 'Second Holder', 'Listed, but no longer a system admin', A::id('gone'), 'Listed, but you may not see them', 'Ask someone who can before you untick anyone.', A::id('hidden')]);
        $page->assertDontSee('href="http://localhost/admin/people/'.A::id('hidden').'"', false);
    }

    public function test_a_person_on_the_shell_list_who_still_holds_the_global_admin_permission_is_never_shown_as_no_longer_one(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view']);
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('still')]));
        $this->api->answer('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/people/'.A::id('still').'/permissions', 200, A::list([A::personPermission('system.globalAdmin')]));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $page->assertDontSee('Listed, but no longer a system admin')->assertSee('Listed, but you may not see them');
    }

    public function test_the_report_lists_the_keys_that_read_personal_data_or_outlived_their_maker_and_the_webhooks_that_carry_it(): void
    {
        $this->signInHolding(['system.role.view', 'system.integrationKey.view', 'system.webhookSubscription.view']);
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([['readsPersonalData' => true] + A::integrationKey('reader', 'Member reader', ['members.person.list'])], 'moreReading'));
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([['outlivesMaker' => true] + A::integrationKey('orphan', 'Orphaned script')]));
        $this->api->answer('GET', '/api/v1/webhookSubscriptions', 200, A::list([
            ['id' => A::id('hook'), 'etag' => '"rb0ac208a4832a20a6cd94e84089c2328"', 'address' => 'https://hooks.example.org/in', 'hooks' => ['person.updated'], 'carriesPersonalData' => true, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'lastDeliveredAt' => null],
        ]));

        $page = $this->get('/admin/roles/holdings?outlivingKeysCursor=second');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Keys that can see personal data', 'Member reader', 'Keys whose maker can no longer back them', 'Orphaned script', 'Outgoing webhooks that send personal data', 'https://hooks.example.org/in']);
        $page->assertSee('href="http://localhost/admin/keys/'.A::id('orphan').'"', false)->assertSee('href="http://localhost/admin/webhooks/'.A::id('hook').'"', false);
        $page->assertSee('readingKeysCursor=moreReading', false);
        [$reading, $outliving] = $this->api->callsTo('GET', '/api/v1/integrationKeys');
        $this->assertSame(['revoked' => 'false', 'readsPersonalData' => 'true'], array_intersect_key($reading['query'], ['revoked' => 1, 'readsPersonalData' => 1, 'outlivesMaker' => 1, 'cursor' => 1]));
        $this->assertSame(['revoked' => 'false', 'outlivesMaker' => 'true', 'cursor' => 'second'], array_intersect_key($outliving['query'], ['revoked' => 1, 'readsPersonalData' => 1, 'outlivesMaker' => 1, 'cursor' => 1]));
        $this->assertSame('true', $this->api->callsTo('GET', '/api/v1/webhookSubscriptions')[0]['query']['carriesPersonalData'] ?? null);
    }

    public function test_the_keys_and_webhooks_lists_are_not_offered_to_a_person_who_may_not_read_them_and_a_refused_one_stands_alone(): void
    {
        $this->signInHolding(['system.role.view', 'system.webhookSubscription.view']);
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([A::givenRole('first', 'sam', 'Sample Holder', 'front', 'Employee')]));
        $this->api->answer('GET', '/api/v1/webhookSubscriptions', 403, A::refusal('permissionMissing', 'You may not see the outgoing webhooks.'));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $page->assertDontSee('Keys that can see personal data')->assertDontSee('Keys whose maker can no longer back them');
        $page->assertSeeInOrder(['Sample Holder', 'Outgoing webhooks that send personal data', 'You may not see the outgoing webhooks.']);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/integrationKeys'));
    }

    public function test_the_shell_list_is_not_offered_to_a_person_who_may_not_read_the_settings(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $page->assertDontSee('data-testid="shellAccess"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/settings/shellAccessPersonIds'));
    }

    public function test_a_person_who_may_read_but_not_change_the_settings_sees_the_shell_list_and_its_save_disabled(): void
    {
        $script = function (): void {
            $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));
            $this->api->answer('GET', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([]));
            $this->api->answer('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([['etag' => '"rc11219d1e4384e3a499a38336d53a0ec"', 'person' => A::personSummary('sam', 'Sample Holder'), 'roles' => [], 'certifications' => [], 'limitedTo' => []]]));
        };
        $this->signInHolding(['system.role.view', 'system.setting.view']);
        $script();

        $page = $this->get('/admin/roles/holdings');

        $page->assertSee('data-testid="shellAccess"', false)->assertSee('Sample Holder');
        $page->assertSee('<fieldset class="card-body" disabled>', false);
        self::assertControlDisabled($page, 'saveShellAccess');
        $this->assertControlsDisabledNotLeftOut('/admin/roles/holdings', [PermissionKey::SystemRoleView, PermissionKey::SystemSettingView], function () use ($script): void {
            $script();
            $this->api->fallback('GET', '/api/v1/integrationKeys', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/webhookSubscriptions', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/certificationHoldings', 200, A::list([]));
        });
    }

    public function test_a_refused_read_of_the_shell_list_is_shown_in_its_card_and_the_report_stands(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view']);
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([A::givenRole('first', 'sam', 'Sample Holder', 'front', 'Employee')]));
        $this->api->answer('GET', '/api/v1/settings/shellAccessPersonIds', 404, A::refusal('notFound', 'There is no such setting.'));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Sample Holder', 'Who has command-line access to the server', 'There is no such setting.']);
    }

    public function test_saving_who_has_a_shell_sends_the_changed_ticks_as_a_patch_through_a_reauthentication(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view', 'system.setting.manage']);
        $input = ['shellAccess' => [A::id('sam'), A::id('alex'), A::id('sam')], 'shellAccessListed' => [A::id('sam'), A::id('gone')], 'etag' => self::SHELL_TAG];

        $answer = $this->sendThroughReauthentication('PATCH', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('sam'), A::id('alex')]), '/admin/roles/holdings', 'PUT', '/admin/roles/shellAccess', $input, 'changeSetting', ['settingKey' => 'shellAccessPersonIds']);

        $answer->assertRedirect('/admin/roles/holdings')->assertSessionHas(AdminFeedback::DONE, 'The list of who has access to the server was saved.');
        $this->assertEquals(['patch' => (object) [A::id('alex') => true, A::id('gone') => null]], $this->api->callsTo('PATCH', '/api/v1/settings/shellAccessPersonIds')[1]['body']);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/shellAccessPersonIds'));
    }

    public function test_giving_changing_the_end_of_and_ending_a_role_act_in_place_redrawing_the_roles_held_and_the_permissions(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $personId = A::id('sam');
        $givenRoleId = A::id('holding');
        $path = '/api/v1/people/'.$personId.'/givenRoles';
        $page = 'http://localhost/admin/roles/people/'.$personId;
        $holding = A::givenRole('holding', 'sam', 'Sample Holder', 'front', 'Employee', endsAt: '2030-03-01T18:30:00Z');
        $this->api->answer('POST', $path, 201, $holding);
        $this->scriptHeld($personId, [$holding], [A::personPermission('members.person.list')]);
        $this->api->answer('PATCH', $path.'/'.$givenRoleId, 200, A::givenRole('holding', 'sam', 'Sample Holder', 'front', 'Employee'));
        $this->scriptHeld($personId, [A::givenRole('holding', 'sam', 'Sample Holder', 'front', 'Employee')], [A::personPermission('members.person.list')]);
        $this->api->answer('DELETE', $path.'/'.$givenRoleId, 204);
        $this->scriptHeld($personId, [], []);

        $this->call('POST', '/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => ''], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $given = (string) $this->get($page, InPlace::read(ShowPersonRoles::HELD))->assertOk()->getContent();
        $this->call('PATCH', '/admin/roles/people/'.$personId.'/'.$givenRoleId, ['holding' => $givenRoleId, 'endsAt' => '', 'etag' => self::TAG], [], [], InPlace::pressed(ShowPersonRoles::HELD, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $changed = (string) $this->get($page, InPlace::read(ShowPersonRoles::HELD))->assertOk()->getContent();
        $this->call('DELETE', '/admin/roles/people/'.$personId.'/'.$givenRoleId, [], [], [], InPlace::pressed(ShowPersonRoles::HELD, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $ended = (string) $this->get($page, InPlace::read(ShowPersonRoles::HELD))->assertOk()->getContent();

        $parts = InPlace::parts($given, ShowPersonRoles::HELD);
        $this->assertStringContainsString('Employee', $parts['rolesHeld']);
        $this->assertStringContainsString('data-mh-target="'.ShowPersonRoles::HELD.'"', $parts['rolesHeld'], 'Change the end and End it name the same parts.');
        $this->assertStringContainsString('List people.', $parts['mayList']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The role was given.</div>', $given);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The end date was saved.</div>', $changed);
        $this->assertStringContainsString('No roles.', InPlace::part($ended, 'rolesHeld'));
        $this->assertStringContainsString('No role gives them any permission.', InPlace::part($ended, 'mayList'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The role was ended.</div>', $ended);
        $this->assertCount(1, $this->api->callsTo('POST', $path), 'The role is given once.');
        $this->assertCount(1, $this->api->callsTo('PATCH', $path.'/'.$givenRoleId), 'Its end is changed once.');
        $this->assertCount(1, $this->api->callsTo('DELETE', $path.'/'.$givenRoleId), 'It is ended once.');
    }

    public function test_the_roles_held_redrawn_for_an_admin_who_may_not_change_roles_draw_each_change_disabled(): void
    {
        $this->signInHolding(['system.role.view']);
        $personId = A::id('sam');
        $this->scriptHeld($personId, [A::givenRole('holding', 'sam', 'Sample Holder', 'front', 'Employee')], []);

        $html = (string) $this->get('/admin/roles/people/'.$personId, InPlace::read(ShowPersonRoles::HELD))->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($html, 'rolesHeld'), 'endRole');
        InPlace::assertDisabledIn(InPlace::part($html, 'rolesHeld'), 'changeRoleEnd');
    }

    public function test_saving_who_has_a_shell_acts_in_place_redrawing_its_card(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view', 'system.setting.manage']);
        $this->api->answer('PATCH', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('sam')]));
        $this->api->answer('GET', '/api/v1/givenRoles', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('sam')]));
        $this->api->answer('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([
            ['etag' => '"rc11219d1e4384e3a499a38336d53a0ec"', 'person' => A::personSummary('sam', 'Sample Holder'), 'roles' => [A::roleSummary('admin', 'System admin')], 'certifications' => [], 'limitedTo' => []],
        ]));
        $page = 'http://localhost/admin/roles/holdings';

        $this->call('PUT', '/admin/roles/shellAccess', ['shellAccess' => [A::id('sam')], 'shellAccessListed' => [], 'etag' => self::SHELL_TAG], [], [], InPlace::pressed(ListGivenRoles::SHELL, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ListGivenRoles::SHELL))->assertOk()->getContent();
        $card = InPlace::part($html, ListGivenRoles::SHELL);

        $this->assertStringContainsString('name="shellAccess[]" value="'.A::id('sam').'" checked', $card);
        $this->assertStringContainsString('data-mh-target="'.ListGivenRoles::SHELL.'"', $card);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The list of who has access to the server was saved.</div>', $html);
    }

    public function test_two_admins_saving_one_after_the_other_from_one_drawn_list_each_keep_their_change(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.manage']);
        $drawn = [A::id('sam'), A::id('gone')];
        $this->api->answer('PATCH', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('sam')]));
        $this->api->answer('PATCH', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('sam'), A::id('alex')]));

        $this->put('/admin/roles/shellAccess', ['shellAccess' => [A::id('sam')], 'shellAccessListed' => $drawn, 'etag' => self::SHELL_TAG])->assertRedirect('/admin/roles/holdings');
        $this->put('/admin/roles/shellAccess', ['shellAccess' => [A::id('sam'), A::id('gone'), A::id('alex')], 'shellAccessListed' => $drawn, 'etag' => self::SHELL_TAG])->assertRedirect('/admin/roles/holdings');

        [$first, $second] = $this->api->callsTo('PATCH', '/api/v1/settings/shellAccessPersonIds');
        $this->assertEquals(['patch' => (object) [A::id('gone') => null]], $first['body']);
        $this->assertEquals(['patch' => (object) [A::id('alex') => true]], $second['body'], 'The later save does not put back the one the first took off.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/shellAccessPersonIds'));
    }

    public function test_unticking_everyone_takes_each_listed_person_off(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.manage']);
        $this->api->answer('PATCH', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([]));

        $this->put('/admin/roles/shellAccess', ['shellAccessListed' => [A::id('sam')], 'etag' => self::SHELL_TAG])->assertRedirect('/admin/roles/holdings');

        $this->assertEquals(['patch' => (object) [A::id('sam') => null]], $this->api->callsTo('PATCH', '/api/v1/settings/shellAccessPersonIds')[0]['body']);
    }

    /**
     * The setting of each age band's default line, as readSetting answers it.
     *
     * @param  list<\stdClass>  $lines  Its value.
     * @return array<string, mixed>
     */
    private static function defaultLines(array $lines): array
    {
        return ['key' => 'ageBandDefaultLines', 'etag' => '"r5f3d1c6a2b9e8f7d4c3b2a1908f7e6d5"', 'secret' => false, 'isSet' => $lines !== [], 'type' => 'structured', 'keyed' => false, 'value' => $lines, 'updatedAt' => $lines === [] ? null : A::MOMENT, 'default' => []];
    }

    /**
     * The setting that lists who has a shell, as readSetting and changeSetting answer it.
     *
     * @param  list<string>  $ids  The people it names.
     * @return array<string, mixed>
     */
    private static function shellSetting(array $ids): array
    {
        return ['key' => 'shellAccessPersonIds', 'etag' => '"ra363032e4fa3c6e7a9b89e45c94d80c4"', 'secret' => false, 'isSet' => $ids !== [], 'type' => 'structured', 'keyed' => true, 'value' => (object) array_fill_keys($ids, true), 'updatedAt' => A::MOMENT, 'default' => new \stdClass];
    }

    public function test_the_age_bands_are_shown_with_the_permissions_a_relationship_under_18_gives(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view']);
        $catalogue = [
            ...A::catalogue(),
            ['etag' => '"r001a08315126e37745dd6feedffda0d2"', ...A::permission('members.person.view', 'members', 'view', 'Read one person\'s record.'), 'relationships' => ['own', 'payer', 'guardian'], 'relationshipsUnder18' => ['guardian']],
            ['etag' => '"r96767ecc3be369d0246418f9bf0ac827"', ...A::permission('messages.record.view', 'messages', 'view', 'Read the messages sent to a person.'), 'relationships' => ['own', 'child', 'householdUnder18'], 'relationshipsUnder18' => ['child', 'householdUnder18']],
        ];
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list($catalogue));
        $this->api->answer('GET', '/api/v1/settings/ageBands', 200, ['key' => 'ageBands', 'etag' => '"rdc4b743c65abadc80205e495bb7bcca7"', 'secret' => false, 'isSet' => true, 'type' => 'structured', 'keyed' => false, 'value' => [0, 13, 16, 17, 18], 'updatedAt' => A::MOMENT, 'default' => [0, 18]]);
        $this->api->answer('GET', '/api/v1/settings/ageBandDefaultLines', 200, self::defaultLines([(object) ['fromAge' => 0, 'line' => 'notAtAll'], (object) ['fromAge' => 16, 'line' => 'withGuardian']]));

        $page = $this->get('/admin/roles/ageBands');

        self::assertAdminPage($page);
        $start = 'New devices, areas and courses start at: ';
        $page->assertSeeInOrder(['Under 13', $start.'Not at all', '13 to 15', $start.'Alone', '16', $start.'With a guardian', '17', $start.'Alone', '18 and over', $start.'Alone']);
        $page->assertSee('href="http://localhost/admin/settings/ageBandDefaultLines"', false);
        $page->assertSeeInOrder(['members.person.view', 'A guardian, for their child under 18', 'messages.record.view', 'A child under 18, for their guardian', 'A household member under 18, or with no date of birth on record']);
        $page->assertDontSee('<code>members.person.list</code>', false);
        $page->assertSee('href="http://localhost/admin/settings/ageBands"', false)->assertDontSee('type="checkbox"', false)->assertDontSee('type="number"', false);
    }

    public function test_a_refused_read_of_the_bands_is_shown_in_their_card_and_the_permissions_stand(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list([['etag' => '"r001a08315126e37745dd6feedffda0d2"', ...A::permission('members.person.view', 'members', 'view', 'Read one person\'s record.'), 'relationships' => ['guardian'], 'relationshipsUnder18' => ['guardian']]]));
        $this->api->answer('GET', '/api/v1/settings/ageBands', 403, A::refusal('permissionMissing', 'You may not read the settings.'));
        $this->api->answer('GET', '/api/v1/settings/ageBandDefaultLines', 403, A::refusal('permissionMissing', 'You may not read the settings.'));

        $page = $this->get('/admin/roles/ageBands');

        self::assertAdminPage($page);
        $page->assertSee('You may not read the settings.')->assertSee('members.person.view')->assertDontSee('href="http://localhost/admin/settings/ageBands"', false)->assertDontSee('href="http://localhost/admin/settings/ageBandDefaultLines"', false);
        self::assertControlDisabled($page, 'editAgeGroups');
        self::assertControlDisabled($page, 'editDefaultLines');
        self::assertMenuOffers($page, 'Roles');
        $this->assertControlsDisabledNotLeftOut('/admin/roles/ageBands', [PermissionKey::SystemRoleView], function (): void {
            $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
            $this->api->answer('GET', '/api/v1/settings/ageBands', 200, ['key' => 'ageBands', 'etag' => '"rdc4b743c65abadc80205e495bb7bcca7"', 'secret' => false, 'isSet' => true, 'type' => 'structured', 'keyed' => false, 'value' => [0, 18], 'updatedAt' => A::MOMENT, 'default' => [0, 18]]);
            $this->api->answer('GET', '/api/v1/settings/ageBandDefaultLines', 200, self::defaultLines([]));
        });
    }

    public function test_a_refused_read_of_the_default_lines_is_shown_in_the_bands_card_and_the_bands_stand(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view']);
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->answer('GET', '/api/v1/settings/ageBands', 200, ['key' => 'ageBands', 'etag' => '"rdc4b743c65abadc80205e495bb7bcca7"', 'secret' => false, 'isSet' => true, 'type' => 'structured', 'keyed' => false, 'value' => [0, 18], 'updatedAt' => A::MOMENT, 'default' => [0, 18]]);
        $this->api->answer('GET', '/api/v1/settings/ageBandDefaultLines', 403, A::refusal('permissionMissing', 'You may not read this setting.'));

        $page = $this->get('/admin/roles/ageBands');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['You may not read this setting.', 'Under 18', '18 and over'])->assertDontSee('New devices, areas and courses start at:');
    }

    public function test_the_age_bands_are_not_shown_to_a_person_the_api_says_may_not_read_the_catalogue(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/permissions', 403, A::refusal('permissionMissing', 'You may not see the roles.'));

        self::assertAdminPage($this->get('/admin/roles/ageBands')->assertSee('You may not see the roles.'), 403);
    }

    /**
     * Script a person's roles page as it is read after a press: their record with the roles they hold,
     * what those roles let them do, and the catalogue.
     *
     * @param  string  $personId  The person's id.
     * @param  list<array<string, mixed>>  $held  The roles they hold.
     * @param  list<array<string, mixed>>  $permissions  What those roles let them do.
     */
    private function scriptHeld(string $personId, array $held, array $permissions): void
    {
        $this->api->answer('GET', '/api/v1/people/'.$personId, 200, ['etag' => '"r76235e7582c7771e81cd76a05f8d6d8d"', ...A::person('sam', 'Sample Holder'), 'roles' => $held]);
        $this->api->answer('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list($permissions));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
    }
}
