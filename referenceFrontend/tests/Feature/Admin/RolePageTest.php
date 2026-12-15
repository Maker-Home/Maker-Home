<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Roles\ChangeRole;
use App\Http\Controllers\Admin\Roles\ShowRole;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PermissionsFormAssertions;
use Tests\Support\InPlace;

/**
 * A role's page, which is its form (docs/design.md PRM-3, PRM-7, PRM-8, ADM-1, D317), with the client faked: the
 * page under the record head, stepping through the list of roles it was opened from, its name, its permissions
 * tick for tick and what it needs open, Delete in More and no Edit, and who holds it after the form; Save
 * leading to the review, which lists exactly what is added and taken away, carries the whole form and saves
 * nothing, says who it reaches, nobody or more than listed, and whose own form, posted as drawn, sends the role as
 * it stood with what the review listed applied, with the tag the page was drawn with, once; its Go back without
 * saving draws the page with what was typed; every permission unticked sent as none and coming back unticked;
 * the page posted back as drawn calling nothing; the dialog that
 * confirms it is you, canceled and answered; a stale tag and the server's refusals of what a role may hold
 * coming back with what was typed; a press of a person known not to be allowed refused before the review is
 * drawn; and Delete keeping, and after the role is gone following, only a way back that is a page of the admin
 * screens.
 */
final class RolePageTest extends AdminScreenTestCase
{
    use PermissionsFormAssertions;

    /** What a system admin holds. */
    private const array ADMIN = ['system.role.view', 'system.globalAdmin'];

    /** The version tag the page is drawn with, as the contract's sample role gives it. */
    private const string TAG = '"rbe701ba0d5e06b83a2dac5f435fad6dd"';

    /** The permissions the role holds. */
    private const array HELD = ['members.person.view', 'members.secondFactor.reset'];

    /** The path to the review's one form, whose Save sends the change. */
    private const string REVIEW_FORM = '//form[@data-testid="roleChangeSend"]';

    public function test_the_page_is_its_form_under_the_head_with_every_tick_and_steps_through_the_list_it_was_opened_from(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role(needs: ['laser' => 'Laser engraver']), others: [A::role('board', 'Board member', ['events.session.publish'])], holders: [A::roleGrant('holding', 'sam', 'Sample Holder', 'front', 'Employee')]);
        $this->api->respond('GET', '/api/v1/roles/'.self::id().'/neighbors', 200, [
            'etag' => '"r5e3a163a961535d1bce369dbf44b351d"',
            'previous' => ['id' => A::id('board'), 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'Board member'], 'next' => null, 'place' => 2, 'totalSize' => 2, 'totalSizeIsMore' => false, 'inList' => true,
        ]);

        $page = $this->get(self::page().'?from=%2Fadmin%2Froles')->assertOk();

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $head = InPlace::part($html, ShowRole::HEAD);
        $this->assertStringContainsString('href="http://localhost/admin/roles/'.A::id('board').'?from=%2Fadmin%2Froles" rel="prev"', $head);
        $this->assertStringContainsString('2 of 2', $head);
        $this->assertStringContainsString('data-mh-record-form="'.ShowRole::FORM_ID.'"', $head);
        $this->assertStringContainsString('data-testid="retireRole"', $head, 'Delete stands in More.');
        $this->assertStringContainsString('href="http://localhost/admin/roles/'.self::id().'?from=%2Fadmin%2Froles" data-mh-target="'.ShowRole::DETAILS.'"', $head, 'Discard keeps the list.');
        $page->assertSeeInOrder(['href="#roleDetailsSection"', 'href="#roleHoldersSection"'], false)->assertDontSee('data-testid="editRole"', false)->assertDontSee('/edit"', false);
        $form = InPlace::part($html, ShowRole::FORM_PART);
        $this->assertStringContainsString('action="http://localhost/admin/roles/'.self::id().'?from=%2Fadmin%2Froles" data-mh-target="'.ShowRole::DETAILS.'"', $form);
        $this->assertStringContainsString('data-mh-record-review', $form, 'A change is saved through the review.');
        $this->assertStringContainsString('value="Employee"', $form);
        $this->assertStringNotContainsString('<fieldset disabled', $form);
        $boxes = self::permissionBoxes($form);
        $this->assertSame(self::HELD, array_keys(array_filter($boxes, static fn (array $box): bool => $box['checked'])), 'The role\'s permissions are ticked, and nothing else.');
        $this->assertSame([], array_filter($boxes, static fn (array $box): bool => $box['withheld'] !== null), 'Every box is open.');
        $this->assertStringContainsString('data-testid="rolePermissions-events-session-publishAside"><span class="badge bg-secondary-lt" data-testid="roleChip">Board member</span>', $form);
        $this->assertStringContainsString('<input type="hidden" name="needsCertifications[]" value="'.A::id('laser').'"', $form, 'What it needs is a pill.');
        $this->assertStringNotContainsString('data-testid="roleHolders"', $form, 'Who holds it stands after the form.');
        $page->assertSee('Sample Holder')->assertSee('href="http://localhost/admin/roles/holdings?roleId='.self::id().'"', false);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id()));
    }

    public function test_opened_from_no_list_back_alone_leads_to_the_roles_and_a_way_back_that_is_no_page_of_the_admin_screens_is_not_followed(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role());

        foreach (['', '?from='.urlencode('https://elsewhere.example/admin/roles')] as $query) {
            $head = InPlace::part((string) $this->get(self::page().$query)->assertOk()->getContent(), ShowRole::HEAD);
            $this->assertStringContainsString('href="http://localhost/admin/roles"', $head, 'Back leads to the roles.');
            $this->assertStringNotContainsString('elsewhere.example"', $head);
        }
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/roles/'.self::id().'/neighbors'), 'No list opened it, so no neighbors are read.');
    }

    public function test_save_leads_to_the_review_which_lists_exactly_what_is_added_and_taken_away_carries_the_whole_form_and_saves_nothing(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role(), holders: [A::roleGrant('first', 'sam', 'Sample Holder', 'front', 'Employee'), A::roleGrant('second', 'alex', 'Another Holder', 'front', 'Employee')]);

        $review = $this->from(self::page().'?from=%2Fadmin%2Froles')->patch(self::page().'?from=%2Fadmin%2Froles', self::form(['name' => 'Front of house', 'permissions' => ['members.person.view', 'events.session.publish', 'events.session.cancel'], 'from' => '/admin/roles']));

        self::assertAdminPage($review);
        $html = (string) preg_replace('/\s+/', ' ', (string) $review->getContent());
        $this->assertStringContainsString('<td data-label="Now">Employee</td> <td data-label="After saving">Front of house</td>', $html);
        $review->assertSeeInOrder(['data-testid="permissionsGained"', 'data-testid="permissionsGainedArea-events"', A::permission('events.session.publish')['words'], A::permission('events.session.cancel')['words']], false);
        $review->assertSeeInOrder(['data-testid="permissionsLost"', 'data-testid="permissionsLostArea-members"', A::permission('members.secondFactor.reset')['words']], false);
        preg_match('#data-testid="permissionsGained">(.*?)</section>#s', $html, $gained);
        preg_match('#data-testid="permissionsLost">(.*?)</section>#s', $html, $lost);
        foreach (['members.person.view', 'members.secondFactor.reset'] as $key) {
            $this->assertStringNotContainsString(A::permission($key)['words'], $gained[1] ?? '', 'Added: only what was ticked anew.');
        }
        foreach (['members.person.view', 'events.session.publish', 'events.session.cancel'] as $key) {
            $this->assertStringNotContainsString(A::permission($key)['words'], $lost[1] ?? '', 'Taken away: only what was unticked.');
        }
        $review->assertSeeInOrder(['Who this affects', 'Sample Holder', 'Another Holder'], false);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id()), 'Nothing is saved at the review.');
        preg_match('#<form [^>]*data-testid="roleChangeSend">.*?</form>#s', (string) $review->getContent(), $found);
        $send = $found[0] ?? '';
        $this->assertStringContainsString('action="http://localhost/admin/roles/'.self::id().'?from=%2Fadmin%2Froles"', $send, 'The review is sent to the page\'s own address.');
        foreach (['name" value="Front of house"', 'drawnName" value="Employee"', 'etag" value="'.e(self::TAG).'"', 'from" value="/admin/roles"', 'permissions[2]" value="events.session.cancel"', 'drawnPermissions[1]" value="members.secondFactor.reset"', ChangeRole::REVIEWED.'" value="1"'] as $field) {
            $this->assertStringContainsString('name="'.$field, $send, 'The review carries the whole form: '.$field);
        }
        $this->assertStringContainsString('name="'.ChangeRole::BACK.'" value="1"', $send);
    }

    public function test_the_reviews_save_sends_todays_body_once_with_the_tag_the_page_was_drawn_with(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role());
        $page = self::page().'?from=%2Fadmin%2Froles';
        $this->api->respond('PATCH', '/api/v1/roles/'.self::id(), 200, A::role('front', 'Front of house', ['members.person.view']));

        $this->from($page)->patch($page, self::form(['name' => 'Front of house', 'permissions' => ['members.person.view'], 'reviewed' => '1']))
            ->assertRedirect('http://localhost'.$page)->assertSessionHas(AdminFeedback::DONE, 'Role saved');

        $sent = $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id());
        $this->assertCount(1, $sent);
        $this->assertSame(['name' => 'Front of house', 'permissions' => ['members.person.view'], 'needsCertifications' => []], $sent[0]['body'], 'The name, the single permissions ticked and what it needs, as the form sent them.');
        $this->assertSame(self::TAG, $sent[0]['headers']['If-Match'] ?? null);
    }

    public function test_go_back_without_saving_draws_the_page_with_what_was_typed_and_sends_nothing(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role());

        $this->from(self::page())->patch(self::page(), self::form(['name' => 'Front of house', 'permissions' => ['events.session.publish'], 'reviewed' => '1', ChangeRole::BACK => '1']))->assertRedirect(self::page());

        $this->assertTypedComesBack();
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id()));
    }

    public function test_the_page_posted_back_as_it_was_drawn_calls_nothing(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role(['system.globalAdmin', 'system.signIn.pass'], ['laser' => 'Laser engraver']));

        $drawn = self::drawnForm((string) $this->get(self::page())->assertOk()->getContent());
        $this->from(self::page())->patch(self::page(), $drawn)->assertRedirect(self::page())->assertSessionHas(AdminFeedback::DONE, 'Nothing changed');

        $this->assertArrayHasKey('name', $drawn, 'The page drew its fields open.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/roles/'.self::id().'/previewNeeds'), 'No review is drawn.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id()));
    }

    public function test_the_reviews_save_asks_to_confirm_it_is_you_over_the_page_and_a_cancel_brings_back_what_was_typed(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role());
        $this->api->respond('PATCH', '/api/v1/roles/'.self::id(), 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());

        // The review is drawn at the page's own address, so that is the Referer its Save is sent with.
        $this->from(self::page())->patch(self::page(), self::form(['name' => 'Front of house', 'permissions' => ['events.session.publish'], 'reviewed' => '1']))->assertRedirect(self::page());
        $this->assertSame(self::page(), session(Reauthentications::DIALOG_KEY.'.shownAt'), 'The dialog is drawn over the role\'s page.');
        $state = session(Reauthentications::DIALOG_KEY)['state'] ?? null;
        $this->assertIsString($state);
        $this->get('/confirm/cancel?state='.urlencode($state))->assertRedirect(self::page());

        $this->assertTypedComesBack();
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id()), 'Nothing is sent again.');
    }

    public function test_confirmed_the_change_goes_through_once(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role());

        // The dialog's answer comes to the bare address, so the way back is read from the form.
        $this->sendThroughReauthentication('PATCH', '/api/v1/roles/'.self::id(), 200, A::role('front', 'Front of house'), self::page(), 'PATCH', self::page(), self::form(['name' => 'Front of house', 'reviewed' => '1', 'from' => '/admin/roles?cursor=two']), 'changeRole', ['roleId' => self::id()])
            ->assertRedirect(self::page().'?from=%2Fadmin%2Froles%3Fcursor%3Dtwo')->assertSessionHas(AdminFeedback::DONE, 'Role saved');

        $sent = $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id());
        $this->assertCount(2, $sent, 'Refused once for the dialog, then sent once.');
        $this->assertSame($sent[0]['body'], $sent[1]['body']);
    }

    public function test_a_stale_tag_comes_back_with_what_was_typed(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role());
        $this->api->respond('PATCH', '/api/v1/roles/'.self::id(), 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it.'));

        $this->from(self::page())->patch(self::page(), self::form(['name' => 'Front of house', 'permissions' => ['events.session.publish'], 'reviewed' => '1']))->assertRedirect(self::page());

        $this->assertTypedComesBack('Someone changed this since you opened it.');
    }

    public function test_a_tampered_post_is_sent_as_typed_and_the_servers_refusal_of_what_a_role_may_hold_is_shown(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role());
        $refusals = [
            [400, 'invalidArgument', 'A role cannot be given that permission.', ['permissions.1' => 'A role cannot be given that permission.']],
            [409, 'lastSystemAdmin', 'This would leave nobody who can give roles. Make someone else a system admin first.', []],
        ];

        foreach ($refusals as [$status, $code, $words, $fields]) {
            $this->api->respond('PATCH', '/api/v1/roles/'.self::id(), $status, A::refusal($code, $words, $fields));
        }

        foreach ($refusals as $at => [, , $words]) {
            $answer = $this->from(self::page())->patch(self::page(), self::form(['permissions' => ['members.person.view', 'members.person.mineView', 'not.aPermission'], 'reviewed' => '1']));

            $this->assertBackWithRefusal($answer, self::page(), $words);
            $this->assertSame(['members.person.view', 'members.person.mineView', 'not.aPermission'], $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id())[$at]['body']['permissions'] ?? null, 'The server decides what a role may hold.');
        }
    }

    public function test_a_press_of_a_person_known_not_to_be_allowed_is_refused_before_the_review_is_drawn_and_before_anything_is_sent(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->script(self::role());

        foreach ([[], ['reviewed' => '1']] as $marks) {
            $answer = $this->from(self::page())->patch(self::page(), self::form(['name' => 'Front of house', ...$marks]));

            $this->assertBackWithRefusal($answer, self::page(), NoPermission::WORDS);
        }
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/roles/'.self::id().'/previewNeeds'), 'The review is not drawn.');
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id()));
    }

    public function test_delete_keeps_the_way_back_and_once_the_role_is_gone_follows_it_only_where_it_is_a_page_of_the_admin_screens(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role());
        $this->api->fallback('GET', '/api/v1/roles/'.self::id().'/neighbors', 200, ['etag' => '"r5e3a163a961535d1bce369dbf44b351d"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 1, 'totalSizeIsMore' => false, 'inList' => true]);
        $this->api->respond('DELETE', '/api/v1/roles/'.self::id(), 409, A::refusal('roleStillHeld', 'Someone still holds this role. End each holding first.'));
        $this->api->respond('DELETE', '/api/v1/roles/'.self::id(), 204, null);
        $this->api->respond('DELETE', '/api/v1/roles/'.self::id(), 204, null);

        $head = InPlace::part((string) $this->get(self::page().'?from=%2Fadmin%2Froles%3Fcursor%3Dtwo')->assertOk()->getContent(), ShowRole::HEAD);
        $this->assertStringContainsString('action="http://localhost/admin/roles/'.self::id().'?from=%2Fadmin%2Froles%3Fcursor%3Dtwo"', $head);
        $this->delete(self::page().'?from=%2Fadmin%2Froles%3Fcursor%3Dtwo', ['etag' => self::TAG])->assertRedirect(self::page().'?from=%2Fadmin%2Froles%3Fcursor%3Dtwo');
        $this->delete(self::page().'?from=%2Fadmin%2Froles%3Fcursor%3Dtwo', ['etag' => self::TAG])->assertRedirect('/admin/roles?cursor=two')->assertSessionMissing(AdminFeedback::DONE);
        $this->delete(self::page().'?from='.urlencode('//elsewhere.example/admin/roles'), ['etag' => self::TAG])->assertRedirect('/admin/roles');
    }

    public function test_every_permission_unticked_sends_none_and_comes_back_unticked_after_a_refusal_and_after_go_back(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role());
        $this->api->respond('PATCH', '/api/v1/roles/'.self::id(), 409, A::refusal('lastSystemAdmin', 'This would leave nobody who can give roles. Make someone else a system admin first.'));
        // A form with every box unticked sends no permissions at all.
        $unticked = array_diff_key(self::form(), ['permissions' => true]);

        $review = $this->from(self::page())->patch(self::page(), $unticked)->assertOk();
        $carried = self::drawnForm((string) $review->getContent(), self::REVIEW_FORM);
        $this->assertArrayNotHasKey('permissions', $carried, 'The review carries no permission.');
        $review->assertSeeInOrder(['data-testid="permissionsLost"', A::permission('members.person.view')['words'], A::permission('members.secondFactor.reset')['words']], false);

        $this->from(self::page())->patch(self::page(), $carried)->assertRedirect(self::page());
        $sent = $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id());
        $this->assertCount(1, $sent);
        $this->assertSame([], $sent[0]['body']['permissions'] ?? null, 'Every permission unticked is sent as none.');
        $page = (string) $this->get(self::page())->assertOk()->getContent();
        $this->assertStringContainsString('This would leave nobody who can give roles.', $page);
        $this->assertSame([], array_filter(self::permissionBoxes($page), static fn (array $box): bool => $box['checked']), 'After a refusal every box comes back unticked, not with the role\'s own ticks.');

        $this->from(self::page())->patch(self::page(), [...$carried, ChangeRole::BACK => '1'])->assertRedirect(self::page());
        $page = (string) $this->get(self::page())->assertOk()->getContent();
        $this->assertSame([], array_filter(self::permissionBoxes($page), static fn (array $box): bool => $box['checked']), 'After Go back every box comes back unticked.');
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id()), 'Go back sends nothing.');
    }

    public function test_the_review_of_a_role_nobody_holds_says_the_change_reaches_nobody_and_lists_only_what_changes(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role());

        $review = $this->from(self::page())->patch(self::page(), self::form(['name' => 'Front of house']))->assertOk();

        $review->assertSee('Nobody has this role, so the change affects nobody now.')
            ->assertSee('data-testid="changedName"', false)
            ->assertDontSee('data-testid="changedNeeds"', false)
            ->assertDontSee('data-testid="permissionsUnchanged"', false)
            ->assertDontSee('data-testid="permissionsGained"', false)
            ->assertDontSee('data-testid="permissionsLost"', false)
            ->assertDontSee('data-testid="roleChangeReachesMore"', false);
    }

    public function test_the_review_says_more_people_hold_the_role_than_listed_and_reads_the_first_page_of_holders_whatever_page_the_list_was_on(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role());
        $this->api->respond('GET', '/api/v1/roleGrants', 200, A::list([A::roleGrant('first', 'sam', 'Sample Holder', 'front', 'Employee')], 'morePeople'));
        $page = self::page().'?from=%2Fadmin%2Froles%3Fcursor%3DlastPage';

        $review = $this->from($page)->patch($page, self::form(['name' => 'Front of house']))->assertOk();

        $review->assertSeeInOrder(['Who this affects', 'Sample Holder', 'More people have this role than are listed here, and the change affects them all.'], false)
            ->assertDontSee('Nobody has this role');
        $read = $this->api->callsTo('GET', '/api/v1/roleGrants');
        $this->assertCount(1, $read);
        $this->assertArrayNotHasKey('cursor', $read[0]['query'], 'The first page, whatever page the list was on.');
        $this->assertSame(self::id(), $read[0]['query']['roleId'] ?? null);
    }

    public function test_the_reviews_own_form_sends_what_it_listed_applied_to_the_role_as_it_stood_and_the_carried_fields_decide_what_is_sent(): void
    {
        $this->signInHolding(self::ADMIN);
        $this->script(self::role(needs: ['laser' => 'Laser engraver']));
        $this->api->respond('PATCH', '/api/v1/roles/'.self::id(), 200, A::role('front', 'Front of house'));
        $this->api->respond('PATCH', '/api/v1/roles/'.self::id(), 200, A::role('front', 'Front of house'));

        $drawn = self::drawnForm((string) $this->get(self::page())->assertOk()->getContent());
        $drawn['name'] = 'Front of house';
        $drawn['permissions'] = ['members.person.view', 'events.session.publish', 'events.session.cancel'];
        $review = (string) $this->from(self::page())->patch(self::page(), $drawn)->assertOk()->getContent();
        $added = self::listed($review, 'permissionsGained');
        $takenAway = self::listed($review, 'permissionsLost');
        $this->assertSame(['events.session.cancel', 'events.session.publish'], $added);
        $this->assertSame(['members.secondFactor.reset'], $takenAway);
        $listed = array_values(array_diff(array_unique([...self::HELD, ...$added]), $takenAway));
        sort($listed);
        $carried = self::drawnForm($review, self::REVIEW_FORM);

        $this->from(self::page())->patch(self::page(), $carried)->assertRedirect(self::page());

        $sent = $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id());
        $this->assertCount(1, $sent);
        $body = $sent[0]['body'];
        $this->assertIsArray($body);
        $this->assertIsArray($body['permissions'] ?? null);
        $this->assertSame($listed, self::sorted($body['permissions']), 'What is sent is the role as it stood with what the review listed as added and taken away.');
        $this->assertSame('Front of house', $body['name'] ?? null);
        $this->assertMatchesRegularExpression('#<th scope="row" data-label="What">Name</th>\s*<td data-label="Now">Employee</td>\s*<td data-label="After saving">Front of house</td>#', $review, 'The name sent is the review\'s After saving.');
        $this->assertSame([A::id('laser')], $body['needsCertifications'] ?? null);
        $this->assertStringNotContainsString('data-testid="changedNeeds"', $review, 'What it needs is sent as it stood, and is not listed as a change.');
        $this->assertSame(self::TAG, $sent[0]['headers']['If-Match'] ?? null, 'With the tag the page was drawn with.');

        // The review's list is what the person reads, and its Save sends the fields it carries: a person who
        // confirms approves the change of their own form as the review listed it. A carried field changed by
        // hand is sent as changed, and the list no longer matches; only the signed-in person can do that, as
        // they could send the same body to the server by hand, and the server decides what a role may hold.
        $tampered = $carried;
        $this->assertIsArray($tampered['permissions'] ?? null);
        $tampered['permissions'][] = 'members.person.mineView';
        $this->from(self::page())->patch(self::page(), $tampered)->assertRedirect(self::page());

        $resent = $this->api->callsTo('PATCH', '/api/v1/roles/'.self::id())[1]['body']['permissions'] ?? null;
        $this->assertIsArray($resent);
        $this->assertSame(self::sorted($tampered['permissions']), self::sorted($resent), 'The body follows the carried fields.');
        $this->assertNotSame($listed, self::sorted($resent), 'The comparison with the review\'s list catches the difference.');
    }

    /**
     * The keys of the permissions a review lists under one heading, read back from the catalogue's words on each
     * of its lines, sorted.
     *
     * @param  string  $html  The review.
     * @param  string  $testid  The heading's section: permissionsGained or permissionsLost.
     * @return list<string>
     */
    private static function listed(string $html, string $testid): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $lines = [];
        foreach ((new \DOMXPath($document))->query('//section[@data-testid="'.$testid.'"]//li') ?: [] as $line) {
            if (! $line instanceof \DOMElement) {
                continue;
            }
            $text = (string) preg_replace('/\s+/', ' ', trim($line->textContent));
            $onRow = str_starts_with($line->getAttribute('data-testid'), $testid.'Row-');
            $lines[] = ', '.($onRow ? substr($text, (int) strpos($text, ': ') + 2) : $text).', ';
        }
        $keys = [];
        foreach (A::catalogue() as $permission) {
            foreach ($lines as $line) {
                if (str_contains($line, ', '.$permission['words'].', ')) {
                    $keys[] = (string) $permission['key'];
                }
            }
        }
        sort($keys);

        return $keys;
    }

    /**
     * A list of permissions sent, sorted, to compare as a set.
     *
     * @param  array<mixed>  $permissions  The list as it was sent.
     * @return list<string>
     */
    private static function sorted(array $permissions): array
    {
        $keys = array_values(array_map(static fn (mixed $key): string => is_string($key) ? $key : '', $permissions));
        sort($keys);

        return $keys;
    }

    /**
     * Assert the page draws again with what the tests type: the name Front of house and Publish a session ticked,
     * and its head marked changed, with the refusal drawn where one is given.
     *
     * @param  ?string  $refusal  The refusal's words; null for none.
     */
    private function assertTypedComesBack(?string $refusal = null): void
    {
        $html = (string) $this->get(self::page())->assertOk()->getContent();
        if ($refusal !== null) {
            $this->assertStringContainsString($refusal, InPlace::part($html, ShowRole::FORM_PART), 'The refusal stands over the form.');
        }
        $this->assertStringContainsString('value="Front of house"', $html, 'The name comes back as typed.');
        $boxes = self::permissionBoxes($html);
        $this->assertTrue($boxes['events.session.publish']['checked'], 'The permissions come back as typed.');
        $this->assertFalse($boxes['members.person.view']['checked']);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($html, ShowRole::HEAD));
    }

    /**
     * What a form sends as it was drawn, read from its markup as a browser reads it: every named field of the form
     * not disabled and not inside a disabled fieldset, a tick only where it is checked.
     *
     * @param  string  $html  The page.
     * @param  string  $form  The path to the form in the page; the role page's own form where none is given.
     * @return array<int|string, mixed>
     */
    private static function drawnForm(string $html, string $form = '//form[@id="'.ShowRole::FORM_ID.'"]'): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $pairs = [];
        foreach ((new \DOMXPath($document))->query($form.'//input[@name]') ?: [] as $field) {
            if (! $field instanceof \DOMElement || $field->hasAttribute('disabled')) {
                continue;
            }
            for ($up = $field->parentNode; $up instanceof \DOMElement; $up = $up->parentNode) {
                if (($up->nodeName === 'fieldset' && $up->hasAttribute('disabled')) || $up->nodeName === 'template') {
                    continue 2;
                }
            }
            if (in_array(strtolower($field->getAttribute('type')), ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked')) {
                continue;
            }
            $pairs[] = urlencode($field->getAttribute('name')).'='.urlencode($field->getAttribute('value'));
        }
        parse_str(implode('&', $pairs), $form);

        return $form;
    }

    /**
     * Answer the reads the page makes, as often as asked: the role, the catalogue and the other roles, who holds
     * it, and the certifications in use.
     *
     * @param  array<string, mixed>  $role  The role as the API answers it.
     * @param  list<array<string, mixed>>  $others  The other roles, each with its permissions.
     * @param  list<array<string, mixed>>  $holders  Who holds it.
     */
    private function script(array $role, array $others = [], array $holders = []): void
    {
        $this->api->fallback('GET', '/api/v1/roles/'.self::id(), 200, $role);
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([$role, ...$others]));
        $this->api->fallback('GET', '/api/v1/roleGrants', 200, A::list($holders));
        $this->api->fallback('GET', '/api/v1/certifications', 200, A::list([]));
        $this->api->fallback('POST', '/api/v1/roles/'.self::id().'/previewNeeds', 200, ['stopping' => []]);
    }

    /**
     * The form as the page sends it for the sample role, with what a test typed in place of what was drawn.
     *
     * @param  array<string, mixed>  $typed  What was typed, by field.
     * @return array<string, mixed>
     */
    private static function form(array $typed = []): array
    {
        return [...[
            'etag' => self::TAG,
            'name' => 'Employee', 'drawnName' => 'Employee',
            'permissions' => self::HELD, 'drawnPermissions' => self::HELD,
            'needsDrawn' => '1', 'needsCertifications' => [],
        ], ...$typed];
    }

    /**
     * The sample role's page.
     */
    private static function page(): string
    {
        return '/admin/roles/'.self::id();
    }

    /**
     * The sample role's id.
     */
    private static function id(): string
    {
        return A::id('front');
    }

    /**
     * The sample role as the API answers it.
     *
     * @param  list<string>  $permissions  What it holds.
     * @param  array<string, string>  $needs  The certifications it needs, each name by the word its id is made from.
     * @return array<string, mixed>
     */
    private static function role(array $permissions = self::HELD, array $needs = []): array
    {
        $needed = [];
        foreach ($needs as $word => $name) {
            $needed[] = ['certificationId' => A::id($word), 'name' => $name];
        }

        return ['needsCertifications' => $needed] + A::role('front', 'Employee', $permissions);
    }
}
