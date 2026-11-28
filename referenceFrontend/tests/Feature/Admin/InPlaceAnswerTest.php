<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;

/**
 * A form sent in place (public/assets/parts.js), with the header that names the parts its answer
 * redraws, is answered as a form sent from a modal is (App\Http\Middleware\AnswerModal), on a real form,
 * assigning a membership: saved, it is `204` with the page to read in `MH-Go`; refused, the redirect
 * stands, so the script reads the page with the refusal beside its form; a reauthentication asked is a
 * `204` to the page under it, which draws the one dialog that confirms it is you, so the script goes
 * there; and without the header the form is answered as it always was.
 */
final class InPlaceAnswerTest extends AdminTestCase
{
    private const string ACTION = '/admin/people/'.self::OTHER.'/memberships';

    private const string PERSON_PAGE = '/admin/people/'.self::OTHER;

    private const string PLAN = 'PlanPlanPlanPlanPlan01';

    private const string MEMBERSHIP = 'MemberMemberMember0001';

    /** The header the script sends, naming the parts of the page. */
    private const array IN_PLACE = [AnswerModal::TARGET_HEADER => 'memberships personFacts'];

    /**
     * Sign in an admin who may assign, with the person and the plans the form's page reads.
     */
    private function mayAssign(): void
    {
        $this->holding(PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER, ['displayName' => 'To Assign']));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));
    }

    /**
     * The form as a person fills it in.
     *
     * @return array<string, string>
     */
    private static function filled(): array
    {
        return ['planId' => self::PLAN, 'withoutCharge' => '1', 'reason' => 'Runs the open night.', 'endsOn' => '', 'idempotencyKey' => str_repeat('cd', 16)];
    }

    public function test_a_form_saved_in_place_is_a_204_naming_the_page_to_read_and_the_sentence_is_kept_for_it(): void
    {
        $this->mayAssign();
        $this->api->answer('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP));

        $saved = $this->from(self::PERSON_PAGE)->post(self::ACTION, self::filled(), self::IN_PLACE);

        $saved->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/memberships/'.self::MEMBERSHIP.'?from=%2Fadmin%2Fpeople%2F'.self::OTHER)->assertHeaderMissing('Location');
        $this->assertSame('The membership was assigned.', session(AdminFeedback::DONE));
    }

    public function test_a_form_refused_in_place_keeps_its_redirect_so_the_page_is_read_with_the_refusal(): void
    {
        $this->mayAssign();
        $this->api->answer('POST', '/api/v1/memberships', 422, self::refusal('unknownReference', 'There is no such plan.', ['planId' => 'Choose a plan that is on file.']));

        $this->from(self::PERSON_PAGE)->post(self::ACTION, self::filled(), self::IN_PLACE)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/memberships/new');
        $this->assertNotNull(session(AdminFeedback::REFUSAL));
    }

    public function test_a_reauthentication_asked_in_place_is_a_204_to_the_page_that_draws_the_dialog(): void
    {
        $this->mayAssign();
        $this->api->answer('POST', '/api/v1/memberships', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'ProofProofProofProof01', 'etag' => '"r1b39d99700bffa2cd4ff94c428a8ff30"', 'action' => 'Assign a membership.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);

        $asked = $this->from(self::PERSON_PAGE)->post(self::ACTION, self::filled(), self::IN_PLACE);

        $asked->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PERSON_PAGE);
        $this->assertNull(session(AdminFeedback::REFUSAL));
        $this->assertNotNull(app(Reauthentications::class)->dialogFor(self::PERSON_PAGE), 'The page MH-Go names draws the one dialog, so the script goes there.');
    }

    public function test_without_the_header_the_form_is_answered_as_it_always_was(): void
    {
        $this->mayAssign();
        $this->api->answer('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP));

        $this->from(self::PERSON_PAGE)->post(self::ACTION, self::filled())
            ->assertStatus(303)->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP.'?from=%2Fadmin%2Fpeople%2F'.self::OTHER)->assertHeaderMissing(AnswerModal::GO_HEADER);
    }
}
