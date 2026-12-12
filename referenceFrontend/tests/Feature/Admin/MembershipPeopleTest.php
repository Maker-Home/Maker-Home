<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\Reauthentications;
use App\Support\Portal\PlanPeoplePages;
use Tests\Support\InPlace;

/**
 * The people on a plan on the admin's membership page (docs/design.md MEM-2, D271), with the client faked: drawn
 * where the API gives the membership's people, with the payer's own presses, whose words speak of the person who
 * pays; Add a person asks for a recent reauthentication, then sends what was entered under its one key, and comes
 * back to the membership's page; a press of the card acts in place there, redrawing the card on the admin's page.
 */
final class MembershipPeopleTest extends AdminTestCase
{
    private const string MEMBERSHIP = 'MemberMemberMember0001';

    private const string CHILD = 'ChildChildChildChild01';

    public function test_the_people_are_drawn_where_the_api_gives_them_with_the_payer_s_presses(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipInvitationDelete, PermissionKey::MembersMembershipPersonCreate, PermissionKey::MembersMembershipPersonDelete, PermissionKey::MembersMembershipPersonCreate);
        $this->api->respond('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, [
            'people' => [['person' => ['id' => self::CHILD, 'etag' => '"r6dbd266d69cb9e65a2ada799345b08b0"', 'name' => 'Robin Example'], 'ageBand' => 0, 'state' => 'added']],
            'invitations' => [],
        ]));
        $this->api->respond('GET', '/api/v1/plans/PlanPlanPlanPlanPlan01', 200, self::plan('PlanPlanPlanPlanPlan01', ['peopleCovered' => 4]));

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $page->assertSeeText('People on this plan (2 of 4)')->assertSeeText('Robin Example')->assertSeeText('Added')
            ->assertSeeText('Comes in with the person who pays until they set up their own sign-in.')
            ->assertSee('href="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/people/new" data-mh-modal data-mh-target="'.PlanPeoplePages::PART.'" data-testid="addPerson">Add a person</a>', false)
            ->assertSee('href="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/people/'.self::CHILD.'/setUpLink" data-mh-modal data-mh-target="'.PlanPeoplePages::PART.'" data-testid="sendAgain">Send again</a>', false);
        self::assertEveryFormCarriesTheToken($page);
        $this->get('/admin/memberships/'.self::MEMBERSHIP.'/people/new')->assertOk()
            ->assertSee('action="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/people"', false)
            ->assertSee('href="http://localhost/admin/memberships/'.self::MEMBERSHIP.'" data-mh-modal-close', false);
    }

    public function test_a_press_of_the_card_acts_in_place_on_the_membership_s_page(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipInvitationDelete, PermissionKey::MembersMembershipPersonCreate, PermissionKey::MembersMembershipPersonDelete, PermissionKey::MembersMembershipPersonCreate);
        $family = self::membership(self::MEMBERSHIP, [
            'people' => [['person' => ['id' => self::CHILD, 'etag' => '"r6dbd266d69cb9e65a2ada799345b08b0"', 'name' => 'Robin Example'], 'ageBand' => 0, 'state' => 'linkSent']],
            'invitations' => [],
        ]);
        $page = url('/admin/memberships/'.self::MEMBERSHIP);
        $this->api->respond('POST', '/api/v1/memberships/'.self::MEMBERSHIP.'/people/'.self::CHILD.'/sendSetUpLink', 200, $family);

        $this->call('POST', '/admin/memberships/'.self::MEMBERSHIP.'/people/'.self::CHILD.'/setUpLinks', ['idempotencyKey' => str_repeat('ab', 16)], [], [], InPlace::pressed(PlanPeoplePages::PART, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->api->respond('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, $family);
        $this->api->respond('GET', '/api/v1/plans/PlanPlanPlanPlanPlan01', 200, self::plan('PlanPlanPlanPlanPlan01', ['peopleCovered' => 4]));
        $html = (string) $this->get('/admin/memberships/'.self::MEMBERSHIP, InPlace::read(PlanPeoplePages::PART))->assertOk()->getContent();

        $this->assertStringContainsString('Robin Example', InPlace::part($html, PlanPeoplePages::PART));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Link sent</div>', $html);
    }

    public function test_a_membership_the_api_gives_no_people_draws_none(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->respond('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP));

        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertDontSee('data-testid="planPeople"', false);
    }

    public function test_adding_asks_for_a_recent_reauthentication_then_sends_what_was_entered_under_one_key(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipInvitationDelete, PermissionKey::MembersMembershipPersonCreate, PermissionKey::MembersMembershipPersonDelete, PermissionKey::MembersMembershipPersonCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP.'/people';
        $this->api->respond('POST', $path, 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'ProofProofProofProof01', 'etag' => '"r628285a68f5a08fb325ef568b864d460"', 'action' => 'Add a person.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/ProofProofProofProof01/answers', 204);
        $this->api->respond('POST', $path, 200, self::membership(self::MEMBERSHIP, ['people' => [], 'invitations' => []]));
        $key = str_repeat('cd', 16);
        $entered = ['legalName' => 'Robin Example', 'email' => '', 'ageBand' => '0', 'idempotencyKey' => $key];

        $this->from('/admin/memberships/'.self::MEMBERSHIP)->post('/admin/memberships/'.self::MEMBERSHIP.'/people', $entered)->assertStatus(303);
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/people', $this->confirmed())
            ->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)->assertSessionMissing('admin.done');

        $reauthentication = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($reauthentication);
        $this->assertSame(['addMembershipPerson', ['membershipId' => self::MEMBERSHIP]], [$reauthentication['operationId'], $reauthentication['pathParameters']]);
        $sent = $this->api->callsTo('POST', $path);
        $this->assertSame(['legalName' => 'Robin Example', 'ageBand' => 0], $sent[1]['body']);
        $this->assertSame([$key, $key], [$sent[0]['headers']['Idempotency-Key'], $sent[1]['headers']['Idempotency-Key']]);
    }

    /**
     * The answer of the dialog kept for the next page, with a code.
     *
     * @return array<string, string>
     */
    private function confirmed(): array
    {
        $state = session(Reauthentications::DIALOG_KEY.'.state');
        $this->assertIsString($state, 'The dialog was drawn.');

        return [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'];
    }
}
