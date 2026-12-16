<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Roles\ShowPersonRoles;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PermissionsFormAssertions;
use Tests\Support\InPlace;

/**
 * The roles' screens in round two of the frontend's rework (docs/design.md PRM-3, PRM-4, PRM-7): New role
 * and Give a role are each a form's own page that the page they are opened from shows in a modal
 * (public/assets/modal.js), with the three answers the script tells apart by their status, refused,
 * saved and a reauthentication asked; the roles' table scrolls in its own box; the four pages about roles
 * share a strip of tabs; and every change is offered only to a person the API says may make it.
 */
final class RolesModalTest extends AdminScreenTestCase
{
    use PermissionsFormAssertions;

    /** The header the script sends. */
    private const array FROM_MODAL = [RespondToModal::HEADER => '1'];

    /** What a person who may change roles holds. */
    private const array MAY_CHANGE = ['system.role.view', 'system.globalAdmin'];

    /**
     * The element of a page the script takes into the modal.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    private static function bodyOf(TestResponse $page): string
    {
        self::assertSame(1, preg_match('#<section class="mh-modal-page[^"]*" data-mh-modal-body.*?</section>#s', (string) $page->getContent(), $found), 'The page holds the modal\'s body.');

        return $found[0] ?? '';
    }

    /**
     * The roles the give form offers and the person it names.
     *
     * @param  string  $personId  The person's id.
     */
    private function giveFormReads(string $personId): void
    {
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee'), A::role('admin', 'System admin')]));
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('sam', 'Sample Holder'));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([]));
    }

    public function test_new_role_opens_from_the_list_in_a_modal_whose_page_holds_one_body_with_plain_choices_one_save_and_cancel(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee')]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));

        $this->get('/admin/roles')->assertOk()->assertSee('href="http://localhost/admin/roles/new" data-mh-modal data-mh-page data-testid="newRole">New role</a>', false);
        $page = $this->get('/admin/roles/new', self::FROM_MODAL)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $body = self::bodyOf($page);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-mh-modal-body'));
        $this->assertStringContainsString('data-mh-modal-title="New role"', $body);
        $this->assertStringContainsString('action="http://localhost/admin/roles" data-testid="newRoleForm">', $body);
        $this->assertStringContainsString('<a class="btn btn-link" href="http://localhost/admin/roles" data-mh-modal-close>Cancel</a>', $body);
        $this->assertSame(1, substr_count($body, '>Create the role</button>') - 1, 'One Save, beside its copy for Enter.');
        $this->assertMatchesRegularExpression('#<form[^>]*>.*?<button type="submit" class="mh-modal__default" tabindex="-1" aria-hidden="true">Create the role</button>#s', $body, 'Enter in a field saves, and never adds a pill.');
        $this->assertStringContainsString('>Create the role</button>', $body);
        self::assertEveryBoxIsAPermissionByItsWords($body, self::givableKeys());
        $this->assertSame([], array_filter(self::permissionBoxes($body), static fn (array $box): bool => $box['checked']), 'A new role starts with nothing ticked.');
        $this->assertStringNotContainsString('<select', $body);
        $this->assertStringNotContainsString('data-mh-modal-refusal', $body);
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=|<style\b|<script(?![^>]*\ssrc=)[^>]*>/i', (string) $page->getContent());
    }

    public function test_a_new_role_the_api_refuses_from_the_modal_goes_back_to_the_forms_own_page_drawn_with_the_refusal_and_what_was_typed(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $this->api->respond('POST', '/api/v1/roles', 400, A::refusal('invalidArgument', 'Some of what was entered needs another look.', ['name' => 'Choose a shorter name.']));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));

        $this->from('/admin/roles')->post('/admin/roles', ['name' => 'Employee', 'permissions' => ['members.secondFactor.reset']], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/roles/new');
        $body = self::bodyOf($this->get('/admin/roles/new', self::FROM_MODAL)->assertOk());

        $this->assertMatchesRegularExpression('#<div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1">\s*<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="invalidArgument">#', $body);
        $this->assertStringContainsString('Some of what was entered needs another look.', $body);
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="roleName" name="name" value="Employee"/', $body);
        $this->assertStringContainsString('Choose a shorter name.', $body);
        $this->assertTrue(self::permissionBoxes($body)['members.secondFactor.reset']['checked']);
    }

    public function test_a_new_role_saved_from_the_modal_closes_it_and_goes_to_the_role(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $this->api->respond('POST', '/api/v1/roles', 201, A::role('helpers', 'Helpers'));

        $saved = $this->from('/admin/roles')->post('/admin/roles', ['name' => 'Helpers', 'permissions' => []], self::FROM_MODAL);

        $saved->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/roles/'.A::id('helpers'))->assertHeaderMissing('Location');
        $this->assertNull(session(AdminFeedback::DONE));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/roles'));
    }

    public function test_a_new_role_that_asks_a_reauthentication_closes_the_modal_and_the_one_dialog_is_drawn_over_the_roles(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $this->api->respond('POST', '/api/v1/roles', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204);
        $this->api->respond('POST', '/api/v1/roles', 201, A::role('helpers', 'Helpers'));

        $asked = $this->from('/admin/roles')->post('/admin/roles', ['name' => 'Helpers', 'permissions' => []], self::FROM_MODAL);

        $asked->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, '/admin/roles');
        $this->assertNull(session(AdminFeedback::REFUSAL), 'A reauthentication asked keeps no refusal, so the modal closes.');
        $dialog = app(Reauthentications::class)->dialogFor('/admin/roles');
        $this->assertNotNull($dialog, 'The one dialog is kept for the page under the modal.');
        $this->from('/admin/roles')->post('/admin/roles', [Reauthentications::STATE_FIELD => $dialog->state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect('/admin/roles/'.A::id('helpers'));
        $sent = $this->api->callsTo('POST', '/api/v1/roles');
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0]['body'], $sent[1]['body'], 'The answer of the dialog sends the form the modal held.');
    }

    public function test_give_a_role_leads_the_persons_page_and_opens_its_own_page_in_a_modal(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, ['etag' => '"r6e260ff6b02c35d79ee6736dd1f06c01"', ...A::person('sam', 'Sample Holder'), 'roles' => [A::roleGrant('holding', 'sam', 'Sample Holder', 'front', 'Employee')]]);
        $this->api->respond('GET', '/api/v1/people/'.$personId.'/permissions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->giveFormReads($personId);

        $person = $this->get('/admin/roles/people/'.$personId)->assertOk();
        $person->assertSee('href="http://localhost/admin/roles/people/'.$personId.'/give" data-mh-modal data-mh-target="'.ShowPersonRoles::HELD.'" data-testid="grantRole">Give a role</a>', false);
        $person->assertDontSee('data-testid="giveRoleForm"', false)->assertDontSee('data-bs-toggle', false);
        $person->assertSee('<summary class="btn btn-outline-danger">End it</summary>', false)->assertSee('name="_method" value="DELETE"', false)->assertSee('>Cancel</a>', false);
        $page = $this->get('/admin/roles/people/'.$personId.'/give', self::FROM_MODAL)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $body = self::bodyOf($page);
        $this->assertStringContainsString('data-mh-modal-title="Give a role"', $body);
        $this->assertStringContainsString('<p class="mh-modal__line">For Sample Holder</p>', $body);
        $this->assertStringContainsString('action="http://localhost/admin/roles/people/'.$personId.'" data-testid="giveRoleForm">', $body);
        $this->assertStringContainsString('<option value="'.A::id('admin').'" >System admin</option>', $body);
        $this->assertStringContainsString('<a class="btn btn-link" href="http://localhost/admin/roles/people/'.$personId.'" data-mh-modal-close>Cancel</a>', $body);
        $this->assertSame(1, substr_count($body, 'type="submit"'), 'One Save.');
        $this->assertStringContainsString('>Give the role</button>', $body);
        $this->assertSame('200', $this->api->callsTo('GET', '/api/v1/roles')[0]['query']['limit']);
    }

    public function test_a_role_the_api_refuses_to_give_from_the_modal_is_drawn_again_on_the_forms_own_page(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $this->api->respond('POST', '/api/v1/people/'.$personId.'/roleGrants', 422, A::refusal('unknownReference', 'There is no such role.', ['roleId' => 'Choose a role that is on file.']));
        $this->giveFormReads($personId);

        $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, ['roleId' => A::id('admin'), 'endsAt' => '2030-06-01T18:00', 'limit' => ''], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/roles/people/'.$personId.'/give');
        $body = self::bodyOf($this->get('/admin/roles/people/'.$personId.'/give', self::FROM_MODAL)->assertOk());

        $this->assertStringContainsString('data-mh-modal-refusal', $body);
        $this->assertStringContainsString('There is no such role.', $body);
        $this->assertStringContainsString('<select class="form-select is-invalid" id="giveRoleId"', $body);
        $this->assertStringContainsString('<option value="'.A::id('admin').'" selected>System admin</option>', $body);
        $this->assertStringContainsString('value="2030-06-01T18:00"', $body);
    }

    public function test_a_role_given_from_the_modal_closes_it_and_a_reauthentication_asked_draws_the_one_dialog_over_the_person(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $path = '/api/v1/people/'.$personId.'/roleGrants';
        $this->api->respond('POST', $path, 201, A::roleGrant('holding', 'sam', 'Sample Holder', 'front', 'Employee'));
        $this->api->respond('POST', $path, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());

        $saved = $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => '', 'limit' => ''], self::FROM_MODAL);
        $saved->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/roles/people/'.$personId);
        $this->assertNull(session(AdminFeedback::DONE));

        $asked = $this->from('/admin/roles/people/'.$personId)->post('/admin/roles/people/'.$personId, ['roleId' => A::id('front'), 'endsAt' => '', 'limit' => ''], self::FROM_MODAL);
        $asked->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, '/admin/roles/people/'.$personId);
        $this->assertSame(['operationId' => 'grantRole', 'pathParameters' => ['personId' => $personId]], $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body']);
        $this->assertNotNull(app(Reauthentications::class)->dialogFor('/admin/roles/people/'.$personId), 'The dialog is kept for the person\'s page under the modal.');
    }

    public function test_the_give_form_for_an_id_nobody_has_is_not_found_and_one_whose_name_cannot_be_read_names_nobody(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $nobody = A::id('nobody');
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee')]));
        $this->api->respond('GET', '/api/v1/people/'.$nobody, 404, A::refusal('notFound', 'There is no such person.'));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([]));

        $missing = $this->get('/admin/roles/people/'.$nobody.'/give', self::FROM_MODAL);
        self::assertAdminPage($missing, 404);
        $missing->assertSee('There is no such person.')->assertDontSee('data-mh-modal-body', false);

        $hidden = A::id('hidden');
        $this->api->respond('GET', '/api/v1/people/'.$hidden, 403, A::refusal('permissionMissing', 'You may not read people.'));
        $body = self::bodyOf($this->get('/admin/roles/people/'.$hidden.'/give')->assertOk());
        $this->assertStringNotContainsString('mh-modal__line', $body, 'No line names a person the caller may not read.');
        $this->assertStringNotContainsString('You may not read people.', $body);
    }

    public function test_the_give_form_whose_roles_the_api_refuses_is_the_refusal_and_no_form(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $personId = A::id('sam');
        $this->api->respond('GET', '/api/v1/roles', 403, A::refusal('permissionMissing', 'You may not see the roles.'));
        $this->api->respond('GET', '/api/v1/people/'.$personId, 200, A::person('sam', 'Sample Holder'));
        $this->api->respond('GET', '/api/v1/areas', 200, A::list([]));

        $page = $this->get('/admin/roles/people/'.$personId.'/give');

        self::assertAdminPage($page, 403);
        $page->assertSee('You may not see the roles.')->assertDontSee('data-mh-modal-body', false);
    }

    public function test_the_roles_table_scrolls_in_its_own_box_with_the_role_kept_in_view_and_the_four_pages_share_tabs(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee', ['members.person.view', 'members.secondFactor.reset'])]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $html = (string) $this->get('/admin/roles')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<div class="mh-table-box" tabindex="0" role="region" aria-label="The roles, which scrolls sideways on a narrow screen">\s*<table class="table table-vcenter mh-table card-table mh-table--scroll"#', $html);
        $this->assertStringContainsString('<th scope="row" data-label="Role"><a href="http://localhost/admin/roles/'.A::id('front').'?from=%2Fadmin%2Froles">Employee</a></th>', $html, 'A role leads to its page with the list\'s address, so the page steps through the list.');
        $this->assertStringContainsString('<td data-testid="roleCount-members" data-label="Members">2 of 84</td>', $html);
        $this->assertStringNotContainsString('table-responsive', $html);
        $this->assertMatchesRegularExpression('#<nav class="mh-tabs mb-3" aria-label="Roles and permissions"\s+id="tabStrip" data-mh-part\s*>\s*<a href="http://localhost/admin/roles"[^>]*\saria-current="page"\s*>Roles</a>#', $html);
        foreach (['/admin/roles/holdings' => 'Who has which role', '/admin/roles/permissions' => 'Permissions', '/admin/roles/age-bands' => 'Age groups'] as $url => $tab) {
            $this->assertMatchesRegularExpression('#<a href="http://localhost'.preg_quote($url, '#').'"[^>]*>'.$tab.'</a>#', $html);
        }

        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([]));
        $holdings = (string) $this->get('/admin/roles/holdings')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a href="http://localhost/admin/roles/holdings"[^>]*\saria-current="page"\s*>Who has which role</a>#', $holdings);
        $this->assertStringContainsString('Nobody has a role.', $holdings);
    }

    public function test_a_tab_of_the_roles_redraws_its_own_header_with_the_strip_and_names_its_own_title(): void
    {
        $this->signInHolding(self::MAY_CHANGE);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));

        $roles = (string) $this->get('/admin/roles')->assertOk()->getContent();
        $permissions = (string) $this->get('/admin/roles/permissions', InPlace::read('tabHead tabStrip tabPanel'))->assertOk()->getContent();

        $this->assertStringContainsString('<h1 class="page-title">Roles</h1>', InPlace::part($roles, 'tabHead'));
        $this->assertStringContainsString('<h1 class="page-title">Permissions</h1>', InPlace::part($permissions, 'tabHead'), 'The header differs between the tabs, so a tab redraws it.');
        $this->assertMatchesRegularExpression('#<title>Permissions · #', $permissions, 'The browser\'s title is taken from the tab\'s page.');
        $this->assertMatchesRegularExpression('#href="http://localhost/admin/roles/permissions"[^>]*\saria-current="page"\s*>Permissions</a>#', InPlace::part($permissions, 'tabStrip'));
        $this->assertStringNotContainsString('id="tabStrip"', InPlace::part($permissions, 'tabPanel'));
    }

    public function test_a_person_who_may_view_roles_and_not_change_them_is_shown_each_change_disabled(): void
    {
        $roleId = A::id('front');
        $script = function () use ($roleId): void {
            $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Employee')]));
            $this->api->respond('GET', '/api/v1/roles/'.$roleId, 200, A::role('front', 'Employee', ['money.payment.view', 'members.secondFactor.reset']));
            $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
            $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
            $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([]));
        };
        $this->signInHolding(['system.role.view']);
        $script();

        $list = $this->get('/admin/roles')->assertOk();
        self::assertControlDisabled($list, 'newRole');
        self::assertControlDisabled($list, 'giveARole');
        $list->assertDontSee('href="http://localhost/admin/roles/people"', false);
        $role = $this->get('/admin/roles/'.$roleId)->assertOk();

        self::assertControlDisabled($role, 'retireRole');
        self::assertControlDisabled($role, 'save');
        $role->assertSee('<fieldset disabled class="mh-record__fields" data-testid="roleFields">', false)->assertDontSee('data-testid="editRole"', false);
        $boxes = self::permissionBoxes((string) $role->getContent());
        $this->assertTrue($boxes['money.payment.view']['checked']);
        $this->assertTrue($boxes['members.secondFactor.reset']['checked']);
        $role->assertSee('Nobody has this role.');
        $this->assertControlsDisabledNotLeftOut('/admin/roles', [PermissionKey::SystemRoleView], $script);
        // Discard applies only once a field changes, so a page where nothing can change draws none: it is no press of a permission.
        $this->assertControlsDisabledNotLeftOut('/admin/roles/'.$roleId, [PermissionKey::SystemRoleView], $script, ['discard', 'discardItem']);
    }
}
