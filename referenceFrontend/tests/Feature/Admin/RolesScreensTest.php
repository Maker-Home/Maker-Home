<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\ApiClient\Relationship;
use App\Http\Controllers\Admin\Roles\ListRoleGrants;
use App\Http\Controllers\Admin\Roles\ShowPersonRoles;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PermissionsFormAssertions;
use Tests\Support\InPlace;

/**
 * The admin screens for roles (docs/design.md PRM-3, PRM-7, PRM-8): what each page shows of what the API
 * answers, what each form sends, each refusal in the API's words, and the pages not offered to a person
 * the API says may not view the roles.
 */
final class RolesScreensTest extends AdminScreenTestCase
{
    /**
     * The roles the bar of Who has which role offers as its Role filter, none unless a test answers them.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
    }

    use PermissionsFormAssertions;

    /** The version tag of a role and of a holding as the contract's samples give them, which a form drawn from them sends back. */
    private const string TAG = '"rbe701ba0d5e06b83a2dac5f435fad6dd"';

    /** The version tag of the setting of who has a shell, as {@see shellSetting()} gives it. */
    private const string SHELL_TAG = '"ra363032e4fa3c6e7a9b89e45c94d80c4"';

    public function test_the_roles_are_listed_with_a_count_for_each_area_and_paged_by_the_apis_cursor(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([
            A::role('front', 'Employee', ['members.person.view', 'members.personList.view', 'events.session.view']),
            A::role('admin', 'System admin', ['system.globalAdmin']),
        ], 'theNextPage'));

        $page = $this->get('/admin/roles?cursor=thisPage');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Roles');
        $page->assertSeeInOrder(['Employee', 'Members', '2 of ', 'Events', '1 of ', 'System admin', 'data-testid="roleAll"'], false);
        $page->assertSee('data-testid="roleCount-system" data-label="System">All<', false)->assertSee('data-label="Members">2 of 84<', false);
        $page->assertSee('href="http://localhost/admin/roles?cursor=theNextPage"', false);
        $this->assertSame('thisPage', $this->api->callsTo('GET', '/api/v1/roles')[0]['query']['cursor']);
    }

    public function test_a_person_the_api_says_may_not_view_roles_is_not_offered_them_and_is_shown_the_refusal(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', '/api/v1/roles', 403, A::refusal('permissionMissing', 'You may not see the roles.'));

        $page = $this->get('/admin/roles');

        self::assertAdminPage($page, 403);
        self::assertMenuDisables($page, 'Roles');
        $page->assertSee('You may not see the roles.')->assertDontSee('A developer\'s message the page never shows.');
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list([]));
        self::assertMenuDisables($this->get('/admin')->assertOk(), 'Roles');
    }

    public function test_the_new_role_form_offers_every_permission_a_role_can_be_given_by_its_words_with_the_roles_that_hold_it(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->scriptCatalogue([A::role('front', 'Employee', ['members.person.view'])]);

        $page = $this->get('/admin/roles/new');

        self::assertAdminPage($page);
        self::assertEveryBoxIsAPermissionByItsWords((string) $page->getContent(), self::givableKeys());
        $page->assertDontSee('name="levels', false)->assertDontSee('value="members.person.mine.view"', false);
        $page->assertSee('data-testid="rolePermissions-members-person-viewAside"><span class="badge bg-secondary-lt" data-testid="roleChip">Employee</span>', false);
        $page->assertSee('data-mh-perms-advanced', false);
        $this->assertSame((string) count(PermissionKey::cases()), $this->api->callsTo('GET', '/api/v1/permissions')[0]['query']['limit'], 'One page holds the catalogue.');
    }

    public function test_making_a_role_asks_for_a_reauthentication_and_then_sends_exactly_the_single_permissions_ticked(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $input = ['name' => 'Helpers', 'permissions' => ['members.person.view', 'events.session.publish']];

        $response = $this->sendThroughReauthentication('POST', '/api/v1/roles', 201, A::role('helpers', 'Helpers'), '/admin/roles/new', 'POST', '/admin/roles', $input, 'createRole', []);

        $response->assertRedirect('/admin/roles/'.A::id('helpers'))->assertSessionMissing(AdminFeedback::DONE);
        $sent = $this->api->callsTo('POST', '/api/v1/roles')[1]['body'];
        $this->assertSame(['name' => 'Helpers', 'permissions' => $input['permissions']], $sent);
    }

    public function test_a_role_the_api_refuses_comes_back_to_its_form_with_the_field_marked_and_what_was_ticked(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->respond('POST', '/api/v1/roles', 403, A::refusal('permissionMissing', 'You can\'t give a permission you don\'t hold.', ['permissions' => 'A permission you don\'t hold.']));
        $this->scriptCatalogue();

        $response = $this->from('/admin/roles/new')->post('/admin/roles', ['name' => 'Helpers', 'permissions' => ['events.session.publish']]);

        $response->assertRedirect('/admin/roles/new');
        $page = $this->get('/admin/roles/new');
        $page->assertSee('You can&#039;t give a permission you don&#039;t hold.', false)->assertSee('A permission you don&#039;t hold.', false);
        $boxes = self::permissionBoxes((string) $page->getContent());
        $this->assertTrue($boxes['events.session.publish']['checked']);
        $this->assertFalse($boxes['events.session.cancel']['checked']);
    }

    public function test_a_roles_holders_card_shows_its_first_rows_and_total_and_see_all_leads_to_who_has_which_role_kept_to_the_role(): void
    {
        $this->signInHolding(['system.role.view']);
        $roleId = A::id('front');
        $this->api->respond('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee', []));
        $this->scriptCatalogue([A::role('front', 'Employee', [])]);
        $this->api->respond('GET', '/api/v1/roleGrants', 200, [...A::list([A::roleGrant('holding', 'sam', 'Sample Holder', 'front', 'Employee')], 'moreHolders'), 'totalSize' => 23]);

        $page = $this->get('/admin/roles/'.$roleId.'?cursor=elsewhere')->assertOk();

        $this->assertSame(['roleId' => $roleId, 'limit' => '10', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/roleGrants')[0]['query'], 'The card reads its first rows, whatever the address says.');
        $page->assertSee('<a class="mh-card__more" href="http://localhost/admin/roles/holdings?roleId='.$roleId.'">See all', false);
        $page->assertSee('data-testid="listTotal">23 total<', false)->assertDontSee('Pages of who has the role');
    }

    public function test_who_has_which_role_draws_role_and_status_on_its_bar_and_sends_each(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee', []), A::role('board', 'Board member', [])]));
        $this->api->fallback('GET', '/api/v1/roleGrants', 200, A::list([]));

        $page = (string) $this->get('/admin/roles/holdings?roleId='.A::id('front').'&status=stopped&stoppedCursor=two')->assertOk()->getContent();

        $this->assertSame(['roleId' => A::id('front'), 'status' => 'stopped', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/roleGrants')[0]['query']);
        $this->assertStringContainsString('>Role: Employee<', $page);
        $this->assertStringContainsString('>Status: Stopped<', $page);
        $this->assertStringContainsString('value="'.A::id('board').'"', $page, 'Every role is offered.');
        $this->assertStringContainsString('Nobody in this list.', $page);
        $this->get('/admin/roles/holdings?status=lost&stoppedCursor=two')->assertStatus(303)->assertRedirect('http://localhost/admin/roles/holdings?stoppedCursor=two');
    }

    public function test_a_role_the_api_does_not_find_is_not_found(): void
    {
        $this->signInHolding(['system.role.view']);
        $roleId = A::id('elsewhere');
        $this->api->respond('GET', '/api/v1/roles/'.$roleId, 404, A::refusal('notFound', 'There is no such role.'));

        self::assertAdminPage($this->get('/admin/roles/'.$roleId)->assertSee('There is no such role.'), 404);
    }

    public function test_retiring_a_role_someone_holds_shows_the_apis_refusal(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->respond('DELETE', '/api/v1/roles/'.$roleId, 409, A::refusal('roleStillHeld', 'Someone still holds this role. End each holding first.'));
        $this->api->respond('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee'));
        $this->scriptCatalogue();
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([]));

        $response = $this->from('/admin/roles/'.$roleId)->delete('/admin/roles/'.$roleId, ['etag' => self::TAG]);

        $this->assertBackWithRefusal($response, '/admin/roles/'.$roleId, 'Someone still holds this role. End each holding first.');
    }

    public function test_retiring_a_role_someone_holds_after_a_reauthentication_goes_back_to_the_role_with_the_apis_refusal(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');

        $response = $this->sendThroughReauthentication('DELETE', '/api/v1/roles/'.$roleId, 409, A::refusal('roleStillHeld', 'Someone still holds this role. End each holding first.'), '/admin/roles/'.$roleId, 'DELETE', '/admin/roles/'.$roleId, ['etag' => self::TAG], 'retireRole', ['roleId' => $roleId]);

        $response->assertRedirect('/admin/roles/'.$roleId)->assertSessionHas(AdminFeedback::REFUSAL);
    }

    public function test_retiring_a_role_goes_on_to_the_roles(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('front');
        $this->api->respond('DELETE', '/api/v1/roles/'.$roleId, 204);

        $this->delete('/admin/roles/'.$roleId, ['etag' => self::TAG])->assertRedirect('/admin/roles')->assertSessionMissing(AdminFeedback::DONE);
    }

    public function test_the_catalogue_shows_every_permission_read_only_with_a_link_to_who_holds_it(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->respond('GET', '/api/v1/permissions/members.secondFactor.reset/holders', 200, A::list([
            ['etag' => '"rc11219d1e4384e3a499a38336d53a0ec"', 'person' => A::personSummary('sam', 'Sample Holder'), 'roles' => [A::roleSummary('admin', 'System admin')], 'certifications' => [], 'limitedTo' => []],
        ]));

        $catalogue = $this->get('/admin/roles/permissions');

        self::assertAdminPage($catalogue);
        $this->assertSame([], self::permissionBoxes((string) $catalogue->getContent()));
        $catalogue->assertSee('mh-perms__mark--neutral', false)->assertSee('data-testid="catalogueAdvanced"', false);
        $catalogue->assertSeeInOrder([A::permission('members.secondFactor.reset')['words'], 'members.secondFactor.reset', 'href="http://localhost/admin/roles/permissions/members.secondFactor.reset" data-testid="whoHasIt">Who has it</a>'], false);
        $holders = $this->get('/admin/roles/permissions/members.secondFactor.reset');
        self::assertAdminPage($holders);
        $holders->assertSee('Sample Holder')->assertSee('System admin');
        $holders->assertSee('<title>Who has this permission · ', false)->assertDontSee('members.secondFactor.reset</', false);
    }

    public function test_the_report_lists_every_holding_with_its_end_and_last_use(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([
            A::roleGrant('first', 'sam', 'Sample Holder', 'front', 'Employee', endsAt: '2030-03-01T00:00:00Z'),
            A::roleGrant('second', 'alex', 'Another Holder', 'admin', 'System admin'),
        ]));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Sample Holder', 'Employee', '1 Mar 2030, 00:00 UTC', 'Not used yet', 'Another Holder', 'System admin', 'No end date', 'Not used yet']);
    }

    public function test_a_person_is_found_by_the_apis_search(): void
    {
        $this->signInHolding(['system.role.view', 'members.person.identify', 'members.personList.view']);
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('sam', 'Sample Holder')]));

        $page = $this->get('/admin/roles/people?search=Sample');

        self::assertAdminPage($page);
        $page->assertSee('href="http://localhost/admin/roles/people/'.A::id('sam').'"', false);
        $this->assertSame('Sample', $this->api->callsTo('GET', '/api/v1/people')[0]['query']['search']);
    }

    public function test_a_person_shows_their_roles_and_what_they_may_do_and_a_person_who_may_not_change_roles_is_shown_each_change_disabled(): void
    {
        $personId = A::id('sam');
        $script = function () use ($personId): void {
            $this->api->respond('GET', '/api/v1/people/'.$personId, 200, ['etag' => '"r76235e7582c7771e81cd76a05f8d6d8d"', ...A::person('sam', 'Sample Holder'), 'roles' => [A::roleGrant('holding', 'sam', 'Sample Holder', 'front', 'Employee', endsAt: '2030-03-01T18:30:00Z')]]);
            $this->api->respond('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list([
                A::personPermission('members.personList.view'),
                ['grantedInGoodStanding' => true, 'roles' => []] + A::personPermission('members.person.view'),
                ['roles' => [], 'limitedTo' => [['type' => 'area', 'recordId' => A::id('wood')]]] + A::personPermission('access.area.edit'),
            ]));
            $this->scriptCatalogue();
        };
        $this->signInHolding(['system.role.view']);
        $script();

        $page = $this->get('/admin/roles/people/'.$personId);

        self::assertAdminPage($page);
        $page->assertSee('Sample Holder&#039;s roles', false);
        $page->assertSee('<div class="text-secondary" data-testid="roleEnds">Ends 1 Mar 2030, 18:30 UTC</div>', false);
        $this->assertSame([], self::permissionBoxes((string) $page->getContent()));
        $page->assertSee('data-testid="personHeld-members-personList-viewAside">From System admin<', false);
        $page->assertSee('data-testid="personHeld-members-person-viewAside">Member<', false);
        $page->assertSee('data-testid="personHeld-access-area-editAside">In one area<', false);
        $page->assertSee('mh-perms__mark--some', false)->assertDontSee('data-testid="personHeldAdvanced"', false);
        foreach (['grantRole', 'changeRoleGrant', 'endRole'] as $testid) {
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
        $input = ['roleId' => A::id('front'), 'endsAt' => '2030-06-01T18:00', 'limit' => ''];

        $response = $this->sendThroughReauthentication('POST', '/api/v1/people/'.$personId.'/roleGrants', 201, A::roleGrant('holding', 'sam', 'Sample Holder', 'front', 'Employee'), '/admin/roles/people/'.$personId, 'POST', '/admin/roles/people/'.$personId, $input, 'grantRole', ['personId' => $personId]);

        $response->assertRedirect('/admin/roles/people/'.$personId)->assertSessionMissing(AdminFeedback::DONE);
        $this->assertSame(['roleId' => A::id('front'), 'endsAt' => '2030-06-01T22:00:00Z'], $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/roleGrants')[1]['body']);
    }

    public function test_giving_ones_own_role_shows_the_apis_refusal(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/roleGrants', 422, A::refusal('ownRoles', 'You cannot change your own roles.'));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee')]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, A::person('signedIn', 'Signed In'));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([]));

        $response = $this->from('/admin/roles/people/'.$this->personId)->post('/admin/roles/people/'.$this->personId, ['roleId' => A::id('front'), 'endsAt' => '', 'limit' => '']);

        $this->assertBackWithRefusal($response, '/admin/roles/people/'.$this->personId.'/give', 'You cannot change your own roles.');
        $this->assertSame(['roleId' => A::id('front')], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/roleGrants')[0]['body']);
    }

    public function test_an_end_that_is_not_a_moment_is_marked_before_the_api_is_asked(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $personId = A::id('sam');

        $response = $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => 'next week', 'limit' => '']);

        $response->assertStatus(303)->assertRedirect('/admin/roles/people/'.$personId.'/give')->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$personId.'/roleGrants'));
    }

    public function test_changing_and_ending_a_holding_name_it_and_ask_for_a_reauthentication_each(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $personId = A::id('sam');
        $roleGrantId = A::id('holding');
        $path = '/api/v1/people/'.$personId.'/roleGrants/'.$roleGrantId;

        $changed = $this->sendThroughReauthentication('PATCH', $path, 200, A::roleGrant('holding', 'sam', 'Sample Holder', 'front', 'Employee'), '/admin/roles/people/'.$personId, 'PATCH', '/admin/roles/people/'.$personId.'/'.$roleGrantId, ['endsAt' => '', 'etag' => self::TAG], 'changeRoleGrant', ['personId' => $personId, 'roleGrantId' => $roleGrantId]);

        $changed->assertRedirect('/admin/roles/people/'.$personId)->assertSessionHas(AdminFeedback::DONE, 'Role saved');
        $this->assertSame(['endsAt' => null], $this->api->callsTo('PATCH', $path)[1]['body']);

        $this->api->respond('DELETE', $path, 409, A::refusal('lastSystemAdmin', 'The last system admin cannot be removed.'));
        $this->from('/admin/roles/people/'.$personId)->delete('/admin/roles/people/'.$personId.'/'.$roleGrantId)
            ->assertRedirect('/admin/roles/people/'.$personId)->assertSessionHas(AdminFeedback::REFUSAL);
    }

    public function test_people_found_to_give_a_role_are_told_apart_by_their_email(): void
    {
        $this->signInHolding(['system.role.view', 'members.person.identify', 'members.personList.view']);
        $this->api->respond('GET', '/api/v1/people', 200, A::list([
            ['id' => A::id('first'), 'etag' => '"r440836e3ba9a933a31b25907bdbccb9b"', 'displayName' => 'Sample Holder', 'email' => 'first@example.org'],
            ['id' => A::id('second'), 'etag' => '"ra8aed7832bb16832c05630116719ff4c"', 'displayName' => 'Sample Holder', 'email' => 'second@example.org'],
        ]));

        $page = $this->get('/admin/roles/people?search=Sample');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Sample Holder', 'first@example.org', 'Sample Holder', 'second@example.org']);
        $page->assertSee('role="combobox"', false)->assertSee('maxlength="100"', false);
    }

    public function test_a_search_the_api_refuses_is_answered_with_the_status_of_its_refusal(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/people', 403, A::refusal('permissionMissing', 'You may not list people.'));

        $page = $this->get('/admin/roles/people?search=Sample');

        self::assertAdminPage($page, 403);
        $page->assertSee('You may not list people.')->assertSee('name="search"', false);
    }

    public function test_a_role_with_all_permissions_sends_it_and_its_cards_read_all_ticked_and_disabled(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $roleId = A::id('admin');
        $this->api->respond('GET', '/api/v1/roles/'.$roleId, 200, A::role('admin', 'System admin', ['system.globalAdmin']));
        $this->scriptCatalogue();
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([]));

        $page = $this->get('/admin/roles/'.$roleId);

        $boxes = self::permissionBoxes((string) $page->getContent());
        $this->assertTrue($boxes['system.globalAdmin']['checked']);
        $this->assertNull($boxes['system.globalAdmin']['withheld']);
        $this->assertTrue($boxes['members.person.view']['checked']);
        $this->assertSame('', $boxes['members.person.view']['withheld']);
        $page->assertSee('mh-perms--all', false)->assertSee('maxlength="100"', false);
    }

    public function test_a_refused_end_on_the_give_form_comes_back_to_the_forms_own_page_marked_with_what_was_chosen(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $personId = A::id('sam');
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/roleGrants', 400, A::refusal('invalidArgument', 'The role could not be given.', ['endsAt' => 'The end must be in the future.']));

        $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => '2020-01-01T10:00', 'limit' => ''])
            ->assertStatus(303)->assertRedirect('/admin/roles/people/'.$personId.'/give');

        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee')]));
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('sam', 'Sample Holder'));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([]));
        $html = (string) $this->get('/admin/roles/people/'.$personId.'/give')->getContent();

        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="giveEndsAt" name="endsAt" value="2020-01-01T10:00"/', $html);
        $this->assertStringContainsString('id="giveEndsAt-error">The end must be in the future.', $html);
        $this->assertStringContainsString('<option value="'.A::id('front').'" selected>Employee</option>', $html);
        $this->assertMatchesRegularExpression('#<div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1">\s*<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="invalidArgument">#', $html);
    }

    public function test_the_new_role_form_is_sent_by_its_own_button(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->scriptCatalogue();

        $this->get('/admin/roles/new')->assertSee('<button type="submit" class="btn btn-primary">Create the role</button>', false)->assertDontSee('confirmRoleChange', false);
    }

    public function test_a_holding_answered_without_its_person_whole_is_shown_as_the_unexpected_refusal_on_every_roles_page(): void
    {
        $roleId = A::id('front');
        $personId = A::id('sam');
        $broken = ['etag' => '"r370bfaae5351cfab39203fc55911aa89"', ...A::roleGrant('first', 'sam', 'Sample Holder', 'front', 'Employee'), 'person' => []];

        $this->signInHolding(['system.role.view']);
        $this->api->respondOutsideTheContract('GET', '/api/v1/roleGrants', 200, A::list([$broken]));
        $page = $this->get('/admin/roles/holdings');
        self::assertAdminPage($page, 502);
        $page->assertSee('data-code="unexpected"', false)->assertSee('The member system gave an answer this page cannot read.');

        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee'));
        $this->scriptCatalogue();
        $this->api->respondOutsideTheContract('GET', '/api/v1/roleGrants', 200, A::list([$broken]));
        self::assertAdminPage($this->get('/admin/roles/'.$roleId), 502);

        $this->signInHolding(['system.role.view']);
        $this->api->respondOutsideTheContract('GET', '/api/v1/permissions/members.secondFactor.reset/holders', 200, A::list([['etag' => '"rcd79f1af33fe776b9d91181c227d3345"', 'roles' => [A::roleSummary('front', 'Employee')]]]));
        self::assertAdminPage($this->get('/admin/roles/permissions/members.secondFactor.reset'), 502);

        $this->signInHolding(['system.role.view']);
        $this->api->respondOutsideTheContract('GET', '/api/v1/people/'.$personId, 200, ['etag' => '"r76235e7582c7771e81cd76a05f8d6d8d"', ...A::person('sam', 'Sample Holder'), 'roles' => [$broken]]);
        self::assertAdminPage($this->get('/admin/roles/people/'.$personId), 502);
    }

    public function test_the_report_shows_who_has_a_shell_beside_every_system_admin_and_those_listed_who_are_not_one_now(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view', 'system.setting.delete', 'system.setting.edit']);
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('sam'), A::id('gone')]));
        $this->api->respond('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([
            ['etag' => '"rc11219d1e4384e3a499a38336d53a0ec"', 'person' => A::personSummary('sam', 'Sample Holder'), 'roles' => [A::roleSummary('admin', 'System admin')], 'certifications' => [], 'limitedTo' => []],
            ['etag' => '"r87db82ed1a57ef5aad3ebb7b11c0ae3c"', 'person' => A::personSummary('alex', 'Another Holder'), 'roles' => [A::roleSummary('admin', 'System admin')], 'certifications' => [], 'limitedTo' => []],
        ]));

        $this->api->respond('GET', '/api/v1/people/'.A::id('gone').'/permissions', 200, A::list([A::personPermission('system.role.view')]));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $this->assertStringContainsString('<input type="hidden" name="shellAccess[]" value="'.A::id('sam').'"', $html, 'Each person listed is a pill that sends them.');
        $this->assertStringContainsString('name="shellAccessListed[]" value="'.A::id('sam').'"', $html);
        $this->assertStringContainsString('name="shellAccessListed[]" value="'.A::id('gone').'"', $html);
        $this->assertStringNotContainsString('name="shellAccessListed[]" value="'.A::id('alex').'"', $html);
        $this->assertStringNotContainsString('name="shellAccess[]" value="'.A::id('alex').'"', $html, 'A system admin not listed is added through the search, not drawn.');
        $page->assertSeeInOrder(['Sample Holder', 'No longer a system admin', A::id('gone')]);
        $page->assertSee('+ Add a system admin');
        $page->assertSee('Save')->assertSee('action="http://localhost/admin/roles/shell-access"', false);
        $this->assertSame('200', $this->api->callsTo('GET', '/api/v1/permissions/system.globalAdmin/holders')[0]['query']['limit']);
    }

    public function test_the_shell_card_reads_every_page_of_holders_and_never_calls_a_person_it_may_not_see_no_longer_an_admin(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view', 'system.setting.delete', 'system.setting.edit']);
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('second'), A::id('hidden'), A::id('gone')]));
        $this->api->respond('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([['etag' => '"rb40a305994ee80a0eab54576f134527f"', 'person' => A::personSummary('first', 'First Holder'), 'roles' => [], 'certifications' => [], 'limitedTo' => []]], 'pageTwo'));
        $this->api->respond('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([['etag' => '"r1171bd101080fc784c41b86d550f50f1"', 'person' => A::personSummary('second', 'Second Holder'), 'roles' => [], 'certifications' => [], 'limitedTo' => []]]));
        $this->api->respond('GET', '/api/v1/people/'.A::id('hidden').'/permissions', 404, A::refusal('notFound', 'There is no such person.'));
        $this->api->respond('GET', '/api/v1/people/'.A::id('gone').'/permissions', 200, A::list([A::personPermission('system.role.view')], 'more'));
        $this->api->respond('GET', '/api/v1/people/'.A::id('gone').'/permissions', 200, A::list([]));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $holderCalls = $this->api->callsTo('GET', '/api/v1/permissions/system.globalAdmin/holders');
        $this->assertCount(2, $holderCalls);
        $this->assertSame('pageTwo', $holderCalls[1]['query']['cursor'] ?? null);
        $this->assertCount(2, $this->api->callsTo('GET', '/api/v1/people/'.A::id('gone').'/permissions'), 'Every page of what the person holds is read.');
        $this->assertStringContainsString('<input type="hidden" name="shellAccess[]" value="'.A::id('second').'"', (string) $page->getContent());
        $page->assertSeeInOrder(['Second Holder', 'No longer a system admin', A::id('gone'), 'Not shown to you', 'A person you may not see, id '.A::id('hidden'), 'Ask someone who can before you remove anyone.']);
        $page->assertDontSee('href="http://localhost/admin/people/'.A::id('hidden').'"', false);
    }

    public function test_a_person_on_the_shell_list_who_still_holds_the_global_admin_permission_is_never_shown_as_no_longer_one(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view']);
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('still')]));
        $this->api->respond('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.A::id('still').'/permissions', 200, A::list([A::personPermission('system.globalAdmin')]));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $page->assertDontSee('No longer a system admin')->assertSee('Not shown to you');
    }

    public function test_the_report_lists_the_keys_that_outlived_their_maker_and_no_webhook(): void
    {
        $this->signInHolding(['system.role.view', 'system.integrationKey.view', 'system.webhookSubscription.view']);
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/integrationKeys', 200, A::list([['outlivesMaker' => true] + A::integrationKey('orphan', 'Orphaned script')]));

        $page = $this->get('/admin/roles/holdings?outlivingKeysCursor=second');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Keys whose maker can no longer back them', 'Orphaned script']);
        $page->assertSee('href="http://localhost/admin/keys/'.A::id('orphan').'"', false);
        [$outliving] = $this->api->callsTo('GET', '/api/v1/integrationKeys');
        $this->assertSame(['revoked' => 'false', 'outlivesMaker' => 'true', 'cursor' => 'second'], array_intersect_key($outliving['query'], ['revoked' => 1, 'outlivesMaker' => 1, 'cursor' => 1]));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/webhookSubscriptions'), 'No outgoing webhook is listed here.');
    }

    public function test_the_keys_lists_are_not_offered_to_a_person_who_may_not_read_them(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([A::roleGrant('first', 'sam', 'Sample Holder', 'front', 'Employee')]));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $page->assertDontSee('Keys whose maker can no longer back them');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/integrationKeys'));
    }

    public function test_a_refused_keys_list_stands_alone(): void
    {
        $this->signInHolding(['system.role.view', 'system.integrationKey.view']);
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([A::roleGrant('first', 'sam', 'Sample Holder', 'front', 'Employee')]));
        $this->api->respond('GET', '/api/v1/integrationKeys', 403, A::refusal('permissionMissing', 'You may not see the API keys.'));

        $refused = $this->get('/admin/roles/holdings');

        $refused->assertSeeInOrder(['Sample Holder', 'Keys whose maker can no longer back them', 'You may not see the API keys.']);
    }

    public function test_the_shell_list_is_not_offered_to_a_person_who_may_not_read_the_settings(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([]));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $page->assertDontSee('data-testid="shellAccess"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/settings/shellAccessPersonIds'));
    }

    public function test_a_person_who_may_read_but_not_change_the_settings_sees_the_shell_list_and_its_save_disabled(): void
    {
        $script = function (): void {
            $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([]));
            $this->api->respond('GET', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([]));
            $this->api->respond('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([['etag' => '"rc11219d1e4384e3a499a38336d53a0ec"', 'person' => A::personSummary('sam', 'Sample Holder'), 'roles' => [], 'certifications' => [], 'limitedTo' => []]]));
        };
        $this->signInHolding(['system.role.view', 'system.setting.view']);
        $script();

        $page = $this->get('/admin/roles/holdings');

        $page->assertSee('data-testid="shellAccess"', false);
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
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([A::roleGrant('first', 'sam', 'Sample Holder', 'front', 'Employee')]));
        $this->api->respond('GET', '/api/v1/settings/shellAccessPersonIds', 404, A::refusal('notFound', 'There is no such setting.'));

        $page = $this->get('/admin/roles/holdings');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Sample Holder', 'Who has command-line access to the server', 'There is no such setting.']);
    }

    public function test_saving_who_has_a_shell_sends_the_changed_ticks_as_a_patch_through_a_reauthentication(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view', 'system.setting.delete', 'system.setting.edit']);
        $input = ['shellAccess' => [A::id('sam'), A::id('alex'), A::id('sam')], 'shellAccessListed' => [A::id('sam'), A::id('gone')], 'etag' => self::SHELL_TAG];

        $response = $this->sendThroughReauthentication('PATCH', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('sam'), A::id('alex')]), '/admin/roles/holdings', 'PUT', '/admin/roles/shell-access', $input, 'changeSetting', ['settingKey' => 'shellAccessPersonIds']);

        $response->assertRedirect('/admin/roles/holdings')->assertSessionHas(AdminFeedback::DONE, 'Server access saved');
        $this->assertEquals(['patch' => (object) [A::id('alex') => true, A::id('gone') => null]], $this->api->callsTo('PATCH', '/api/v1/settings/shellAccessPersonIds')[1]['body']);
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/shellAccessPersonIds'));
    }

    public function test_giving_changing_the_end_of_and_ending_a_role_act_in_place_redrawing_the_roles_held_and_the_permissions(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $personId = A::id('sam');
        $roleGrantId = A::id('holding');
        $path = '/api/v1/people/'.$personId.'/roleGrants';
        $page = 'http://localhost/admin/roles/people/'.$personId;
        $holding = A::roleGrant('holding', 'sam', 'Sample Holder', 'front', 'Employee', endsAt: '2030-03-01T18:30:00Z');
        $this->api->respond('POST', $path, 201, $holding);
        $this->scriptHeld($personId, [$holding], [A::personPermission('members.personList.view')]);
        $this->api->respond('PATCH', $path.'/'.$roleGrantId, 200, A::roleGrant('holding', 'sam', 'Sample Holder', 'front', 'Employee'));
        $this->scriptHeld($personId, [A::roleGrant('holding', 'sam', 'Sample Holder', 'front', 'Employee')], [A::personPermission('members.personList.view')]);
        $this->api->respond('DELETE', $path.'/'.$roleGrantId, 204);
        $this->scriptHeld($personId, [], []);

        $this->call('POST', '/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => '', 'limit' => ''], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->asANewRequest();
        $given = (string) $this->get($page, InPlace::read(ShowPersonRoles::HELD))->assertOk()->getContent();
        $this->call('PATCH', '/admin/roles/people/'.$personId.'/'.$roleGrantId, ['endsAt' => '', 'etag' => self::TAG], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->asANewRequest();
        $changed = (string) $this->get($page, InPlace::read(ShowPersonRoles::HELD))->assertOk()->getContent();
        $this->call('DELETE', '/admin/roles/people/'.$personId.'/'.$roleGrantId, [], [], [], InPlace::pressed(ShowPersonRoles::HELD, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->asANewRequest();
        $ended = (string) $this->get($page, InPlace::read(ShowPersonRoles::HELD))->assertOk()->getContent();

        $parts = InPlace::parts($given, ShowPersonRoles::HELD);
        $this->assertStringContainsString('Employee', $parts['rolesHeld']);
        $this->assertStringContainsString('data-mh-target="'.ShowPersonRoles::HELD.'"', $parts['rolesHeld'], 'Change and End it name the same parts.');
        $this->assertStringContainsString('From System admin', $parts['mayList']);
        $this->assertStringNotContainsString('data-testid="done"', $given);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Role saved</div>', $changed);
        $this->assertStringContainsString('No roles.', InPlace::part($ended, 'rolesHeld'));
        $this->assertStringContainsString('No role gives them any permission.', InPlace::part($ended, 'mayList'));
        $this->assertStringNotContainsString('data-testid="done"', $ended);
        $this->assertCount(1, $this->api->callsTo('POST', $path), 'The role is given once.');
        $this->assertCount(1, $this->api->callsTo('PATCH', $path.'/'.$roleGrantId), 'Its end is changed once.');
        $this->assertCount(1, $this->api->callsTo('DELETE', $path.'/'.$roleGrantId), 'It is ended once.');
    }

    public function test_the_roles_held_redrawn_for_an_admin_who_may_not_change_roles_draw_each_change_disabled(): void
    {
        $this->signInHolding(['system.role.view']);
        $personId = A::id('sam');
        $this->scriptHeld($personId, [A::roleGrant('holding', 'sam', 'Sample Holder', 'front', 'Employee')], []);

        $html = (string) $this->get('/admin/roles/people/'.$personId, InPlace::read(ShowPersonRoles::HELD))->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($html, 'rolesHeld'), 'endRole');
        InPlace::assertDisabledIn(InPlace::part($html, 'rolesHeld'), 'changeRoleGrant');
    }

    public function test_with_script_off_the_shell_lines_add_saves_nothing_and_opens_the_search_of_the_system_admins(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view', 'system.setting.edit']);

        $this->put('/admin/roles/shell-access', ['mhPills' => 'add shellAccess admins', 'shellAccess' => [A::id('sam')], 'shellAccessListed' => [A::id('sam')], 'etag' => self::SHELL_TAG])
            ->assertRedirect('/admin/picks/global-admins?for=shellAccess');

        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/settings/shellAccessPersonIds'));
    }

    public function test_saving_who_has_a_shell_acts_in_place_redrawing_its_card(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view', 'system.setting.delete', 'system.setting.edit']);
        $this->api->respond('PATCH', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('sam')]));
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('sam')]));
        $this->api->respond('GET', '/api/v1/permissions/system.globalAdmin/holders', 200, A::list([
            ['etag' => '"rc11219d1e4384e3a499a38336d53a0ec"', 'person' => A::personSummary('sam', 'Sample Holder'), 'roles' => [A::roleSummary('admin', 'System admin')], 'certifications' => [], 'limitedTo' => []],
        ]));
        $page = 'http://localhost/admin/roles/holdings';

        $this->call('PUT', '/admin/roles/shell-access', ['shellAccess' => [A::id('sam')], 'shellAccessListed' => [], 'etag' => self::SHELL_TAG], [], [], InPlace::pressed(ListRoleGrants::SHELL, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ListRoleGrants::SHELL))->assertOk()->getContent();
        $card = InPlace::part($html, ListRoleGrants::SHELL);

        $this->assertStringContainsString('<input type="hidden" name="shellAccess[]" value="'.A::id('sam').'"', $card);
        $this->assertStringContainsString('data-mh-target="'.ListRoleGrants::SHELL.'"', $card);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Server access saved</div>', $html);
    }

    public function test_two_admins_saving_one_after_the_other_from_one_drawn_list_each_keep_their_change(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.delete', 'system.setting.edit']);
        $drawn = [A::id('sam'), A::id('gone')];
        $this->api->respond('PATCH', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('sam')]));
        $this->api->respond('PATCH', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([A::id('sam'), A::id('alex')]));

        $this->put('/admin/roles/shell-access', ['shellAccess' => [A::id('sam')], 'shellAccessListed' => $drawn, 'etag' => self::SHELL_TAG])->assertRedirect('/admin/roles/holdings');
        $this->put('/admin/roles/shell-access', ['shellAccess' => [A::id('sam'), A::id('gone'), A::id('alex')], 'shellAccessListed' => $drawn, 'etag' => self::SHELL_TAG])->assertRedirect('/admin/roles/holdings');

        [$first, $second] = $this->api->callsTo('PATCH', '/api/v1/settings/shellAccessPersonIds');
        $this->assertEquals(['patch' => (object) [A::id('gone') => null]], $first['body']);
        $this->assertEquals(['patch' => (object) [A::id('alex') => true]], $second['body'], 'The later save does not put back the one the first took off.');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/shellAccessPersonIds'));
    }

    public function test_unticking_everyone_takes_each_listed_person_off(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.delete', 'system.setting.edit']);
        $this->api->respond('PATCH', '/api/v1/settings/shellAccessPersonIds', 200, self::shellSetting([]));

        $this->put('/admin/roles/shell-access', ['shellAccessListed' => [A::id('sam')], 'etag' => self::SHELL_TAG])->assertRedirect('/admin/roles/holdings');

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
        return ['key' => 'ageBandDefaultLines', 'etag' => '"r5f3d1c6a2b9e8f7d4c3b2a1908f7e6d5"', 'secret' => false, 'isSet' => $lines !== [], 'type' => 'structured', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => $lines, 'updatedAt' => $lines === [] ? null : A::MOMENT, 'default' => []];
    }

    /**
     * The setting that lists who has a shell, as readSetting and changeSetting answer it.
     *
     * @param  list<string>  $ids  The people it names.
     * @return array<string, mixed>
     */
    private static function shellSetting(array $ids): array
    {
        return ['key' => 'shellAccessPersonIds', 'etag' => '"ra363032e4fa3c6e7a9b89e45c94d80c4"', 'secret' => false, 'isSet' => $ids !== [], 'type' => 'structured', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => true, 'value' => (object) array_fill_keys($ids, true), 'updatedAt' => A::MOMENT, 'default' => new \stdClass];
    }

    public function test_the_age_bands_are_shown_with_the_permissions_a_relationship_under_18_gives(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view']);
        $catalogue = [
            ['relationshipsUnder18' => ['guardian']] + A::permission('members.person.mine.view'),
            ['relationshipsUnder18' => ['child', 'householdUnder18']] + A::permission('messages.message.mine.view'),
            A::permission('members.person.view'),
        ];
        $this->api->respond('GET', '/api/v1/permissions', 200, A::list($catalogue));
        $this->api->respond('GET', '/api/v1/settings/ageBands', 200, ['key' => 'ageBands', 'etag' => '"rdc4b743c65abadc80205e495bb7bcca7"', 'secret' => false, 'isSet' => true, 'type' => 'structured', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => [0, 13, 16, 17, 18], 'updatedAt' => A::MOMENT, 'default' => [0, 18]]);
        $this->api->respond('GET', '/api/v1/settings/ageBandDefaultLines', 200, self::defaultLines([(object) ['fromAge' => 0, 'line' => 'notAtAll'], (object) ['fromAge' => 16, 'line' => 'withGuardian']]));

        $page = $this->get('/admin/roles/age-bands');

        self::assertAdminPage($page);
        $start = 'New devices, areas and programs start at: ';
        $page->assertSeeInOrder(['Under 13', $start.'Not at all', '13 to 15', $start.'Alone', '16', $start.'With a guardian', '17', $start.'Alone', '18 and over', $start.'Alone']);
        $page->assertSee('href="http://localhost/admin/settings/ageBandDefaultLines"', false);
        $page->assertSeeInOrder(['members.person.mine.view', Relationship::Guardian->title(), 'messages.message.mine.view', Relationship::Child->title(), Relationship::HouseholdUnder18->title()]);
        $page->assertDontSee('<code class="d-block text-secondary small">members.person.view</code>', false);
        $page->assertSee('href="http://localhost/admin/settings/ageBands"', false)->assertDontSee('type="checkbox"', false)->assertDontSee('type="number"', false);
    }

    public function test_the_age_bands_list_what_a_guardian_holds_under_18_as_the_catalogue_gives_it(): void
    {
        $this->signInHolding(['system.role.view']);
        $catalogue = A::catalogue();
        $guardian = array_values(array_filter($catalogue, static fn (array $permission): bool => in_array('guardian', $permission['relationshipsUnder18'] ?? [], true)));
        $this->assertNotSame([], $guardian, 'The contract\'s catalogue marks what a guardian holds only under 18.');
        $this->api->respond('GET', '/api/v1/permissions', 200, A::list($catalogue));
        $this->api->respond('GET', '/api/v1/settings/ageBands', 403, A::refusal('permissionMissing', 'You may not read the settings.'));
        $this->api->respond('GET', '/api/v1/settings/ageBandDefaultLines', 403, A::refusal('permissionMissing', 'You may not read the settings.'));

        $page = $this->get('/admin/roles/age-bands')->assertOk();

        $page->assertSeeInOrder([(string) $guardian[0]['key'], Relationship::Guardian->title()]);
    }

    public function test_a_refused_read_of_the_bands_is_shown_in_their_card_and_the_permissions_stand(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/permissions', 200, A::list([['relationshipsUnder18' => ['guardian']] + A::permission('members.person.mine.view')]));
        $this->api->respond('GET', '/api/v1/settings/ageBands', 403, A::refusal('permissionMissing', 'You may not read the settings.'));
        $this->api->respond('GET', '/api/v1/settings/ageBandDefaultLines', 403, A::refusal('permissionMissing', 'You may not read the settings.'));

        $page = $this->get('/admin/roles/age-bands');

        self::assertAdminPage($page);
        $page->assertSee('You may not read the settings.')->assertSee('members.person.mine.view')->assertDontSee('href="http://localhost/admin/settings/ageBands"', false)->assertDontSee('href="http://localhost/admin/settings/ageBandDefaultLines"', false);
        self::assertControlDisabled($page, 'editAgeGroups');
        self::assertControlDisabled($page, 'editDefaultLines');
        self::assertMenuOffers($page, 'Roles');
        $this->assertControlsDisabledNotLeftOut('/admin/roles/age-bands', [PermissionKey::SystemRoleView], function (): void {
            $this->scriptCatalogue();
            $this->api->respond('GET', '/api/v1/settings/ageBands', 200, ['key' => 'ageBands', 'etag' => '"rdc4b743c65abadc80205e495bb7bcca7"', 'secret' => false, 'isSet' => true, 'type' => 'structured', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => [0, 18], 'updatedAt' => A::MOMENT, 'default' => [0, 18]]);
            $this->api->respond('GET', '/api/v1/settings/ageBandDefaultLines', 200, self::defaultLines([]));
        });
    }

    public function test_a_refused_read_of_the_default_lines_is_shown_in_the_bands_card_and_the_bands_stand(): void
    {
        $this->signInHolding(['system.role.view', 'system.setting.view']);
        $this->scriptCatalogue();
        $this->api->respond('GET', '/api/v1/settings/ageBands', 200, ['key' => 'ageBands', 'etag' => '"rdc4b743c65abadc80205e495bb7bcca7"', 'secret' => false, 'isSet' => true, 'type' => 'structured', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => [0, 18], 'updatedAt' => A::MOMENT, 'default' => [0, 18]]);
        $this->api->respond('GET', '/api/v1/settings/ageBandDefaultLines', 403, A::refusal('permissionMissing', 'You may not read this setting.'));

        $page = $this->get('/admin/roles/age-bands');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['You may not read this setting.', 'Under 18', '18 and over'])->assertDontSee('New devices, areas and programs start at:');
    }

    public function test_the_age_bands_are_not_shown_to_a_person_the_api_says_may_not_read_the_catalogue(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', '/api/v1/permissions', 403, A::refusal('permissionMissing', 'You may not see the roles.'));

        self::assertAdminPage($this->get('/admin/roles/age-bands')->assertSee('You may not see the roles.'), 403);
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
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, ['etag' => '"r76235e7582c7771e81cd76a05f8d6d8d"', ...A::person('sam', 'Sample Holder'), 'roles' => $held]);
        $this->api->respond('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list($permissions));
        $this->scriptCatalogue();
    }

    /**
     * Script the catalogue of permissions and the roles a role's form reads, each answered as often as asked.
     *
     * @param  list<array<string, mixed>>  $roles  The roles, each with its permissions.
     */
    private function scriptCatalogue(array $roles = []): void
    {
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list($roles));
    }
}
