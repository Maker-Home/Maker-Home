<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Api\ShownRefusal;
use App\Support\SecretFields;
use Illuminate\Http\Request;

/**
 * Adding and editing in a modal (public/assets/modal.js, <x-modal-page>, <x-confirm-action>,
 * App\Http\Middleware\RespondToModal), on a real form, assigning a membership, and on the component page's
 * sample: the form's page as the script asks for it, and the three answers the script tells apart by
 * their status alone, refused, saved, and a reauthentication asked, which closes the modal so that the one
 * dialog that confirms it is you is drawn over the page under it. A form that holds a sign-in secret is
 * never a modal's page.
 */
final class ModalTest extends AdminTestCase
{
    private const string FORM_PAGE = '/admin/people/'.self::OTHER.'/memberships/new';

    private const string ACTION = '/admin/people/'.self::OTHER.'/memberships';

    private const string PERSON_PAGE = '/admin/people/'.self::OTHER;

    private const string PLAN = 'PlanPlanPlanPlanPlan01';

    private const string MEMBERSHIP = 'MemberMemberMember0001';

    /** The header the script sends. */
    private const array FROM_MODAL = [RespondToModal::HEADER => '1'];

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
        return ['planId' => self::PLAN, 'withoutCharge' => '1', 'reason' => 'Runs the open night.', 'endsOn' => '', 'idempotencyKey' => str_repeat('ab', 16)];
    }

    /**
     * The element of a page the script takes into the modal.
     *
     * @param  string  $html  The page.
     */
    private static function bodyOf(string $html): string
    {
        self::assertSame(1, preg_match('#<section class="mh-modal-page" data-mh-modal-body.*?</section>#s', $html, $found), 'The page holds the modal\'s body.');

        return $found[0] ?? '';
    }

    public function test_a_forms_page_asked_for_by_the_modal_holds_one_body_with_the_form_one_save_and_cancel(): void
    {
        $this->mayAssign();

        $page = $this->get(self::FORM_PAGE, self::FROM_MODAL)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $html = (string) $page->getContent();
        $this->assertSame(1, substr_count($html, 'data-mh-modal-body'));
        $body = self::bodyOf($html);
        $this->assertStringStartsWith('<section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="Assign a membership"', $body);
        $this->assertStringContainsString('<h1 class="mh-modal__title" id="assignTitle">Assign a membership</h1>', $body);
        $this->assertStringContainsString('For To Assign', $body);
        $this->assertStringContainsString('action="http://localhost'.self::ACTION.'" data-testid="assignForm">', $body);
        $this->assertStringContainsString('<a class="btn btn-link" href="http://localhost'.self::PERSON_PAGE.'" data-mh-modal-close>Cancel</a>', $body);
        $this->assertSame(1, substr_count($body, 'type="submit"'), 'One Save.');
        $this->assertStringContainsString('>Assign</button>', $body);
        $this->assertStringNotContainsString('data-mh-modal-refusal', $body, 'No place is drawn for a refusal there is not.');
        $this->assertStringContainsString('<dialog class="mh-modal" data-mh-modal data-testid="modalDialog"><div class="mh-modal__frame" data-mh-modal-content></div></dialog>', $html);
        $this->assertMatchesRegularExpression('#<script src="/assets/modal\.js\?v=\d+" defer></script>#', $html);
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_a_form_from_the_modal_that_the_api_refuses_goes_back_to_its_page_drawn_with_the_refusal_and_what_was_typed(): void
    {
        $this->mayAssign();
        $this->api->respond('POST', '/api/v1/memberships', 422, self::refusal('unknownReference', 'There is no such plan.', ['planId' => 'Choose a plan that is on file.']));

        $this->from(self::PERSON_PAGE)->post(self::ACTION, self::filled(), self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost'.self::FORM_PAGE);
        $again = $this->get(self::FORM_PAGE, self::FROM_MODAL)->assertOk();

        $body = self::bodyOf((string) $again->getContent());
        $this->assertMatchesRegularExpression('#<div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1">\s*<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="unknownReference">#', $body);
        $this->assertStringContainsString('There is no such plan.', $body);
        $this->assertStringContainsString('Choose a plan that is on file.', $body);
        $this->assertStringContainsString('>Runs the open night.</textarea>', $body);
        $this->assertStringContainsString('name="withoutCharge" value="1" required checked', $body);
    }

    public function test_a_saved_form_from_the_modal_closes_it_and_the_page_it_goes_to_says_so(): void
    {
        $this->mayAssign();
        $this->api->respond('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP));

        $saved = $this->from(self::PERSON_PAGE)->post(self::ACTION, self::filled(), self::FROM_MODAL);

        $saved->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/memberships/'.self::MEMBERSHIP.'?from=%2Fadmin%2Fpeople%2F'.self::OTHER)->assertHeaderMissing('Location');
        $this->assertNull(session(AdminFeedback::DONE));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/memberships'));
    }

    public function test_a_form_from_the_modal_that_asks_a_reauthentication_closes_it_and_the_dialog_is_drawn_over_the_page_under_it(): void
    {
        $this->mayAssign();
        $this->api->respond('POST', '/api/v1/memberships', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'ProofProofProofProof01', 'etag' => '"r330b9f293b554c253d8004ce2d83ccf8"', 'action' => 'Assign a membership.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/ProofProofProofProof01/answers', 204);
        $this->api->respond('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP));

        $asked = $this->from(self::PERSON_PAGE)->post(self::ACTION, self::filled(), self::FROM_MODAL);

        $asked->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PERSON_PAGE);
        $this->assertNull(session(AdminFeedback::REFUSAL), 'A reauthentication asked keeps no refusal, so the modal closes.');
        $dialog = app(Reauthentications::class)->dialogFor(self::PERSON_PAGE);
        $this->assertNotNull($dialog, 'The one dialog is kept for the page under the modal.');
        $this->assertSame(self::ACTION, $dialog->sendTo);
        $this->from(self::PERSON_PAGE)->post(self::ACTION, [Reauthentications::STATE_FIELD => $dialog->state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP.'?from=%2Fadmin%2Fpeople%2F'.self::OTHER);
        $sent = $this->api->callsTo('POST', '/api/v1/memberships');
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0]['body'], $sent[1]['body'], 'The answer of the dialog sends the form the modal held.');
    }

    public function test_the_component_pages_sample_is_refused_in_the_modal_and_saved_back_to_the_page(): void
    {
        $refused = $this->post('/components/modal', ['name' => ' ', 'kept' => 'year', 'note' => 'Kept for the next try.'], self::FROM_MODAL);
        $refused->assertStatus(303)->assertRedirect('http://localhost/components/modal');
        $again = $this->get('/components/modal', self::FROM_MODAL)->assertOk();

        $again->assertSee('data-testid="sampleForm">', false)->assertSee('Give the sample a name.')->assertSee('data-mh-modal-refusal', false)
            ->assertSee('>Kept for the next try.</textarea>', false)->assertSee('value="year" checked', false);
        self::assertNothingInline($again);

        $saved = $this->post('/components/modal', ['name' => 'A sample', 'kept' => 'week', 'note' => ''], self::FROM_MODAL);
        $saved->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/components/forms');
        $this->get('/components/forms')->assertOk()->assertSee('Sample saved')
            ->assertSee('data-mh-modal data-mh-page data-testid="openSampleForm"', false)->assertSee('data-testid="sampleConfirm"', false);
    }

    public function test_a_form_page_holds_its_modal_body_and_works_whole_with_script_off(): void
    {
        $this->post('/components/modal', ['name' => 'A sample'])->assertStatus(303)->assertRedirect('http://localhost/components/forms');
        $this->post('/components/modal', ['name' => ''])->assertStatus(303)->assertRedirect('http://localhost/components/modal');
        $this->get('/components/modal')->assertOk()->assertSee('Give the sample a name.')->assertSee('<title>A sample form · Sample organization</title>', false);
    }

    public function test_a_modals_page_draws_its_parts_and_a_method_other_than_post_is_sent_as_laravels(): void
    {
        $plain = (string) $this->blade('<x-modal-page title="Change the plan" id="plan" level="2" save="Save the plan" back="/admin/plans/one" action="/admin/plans/one" method="patch"><x-slot:line>For the plan</x-slot:line><input name="name"></x-modal-page>');
        $refused = (string) $this->blade('<x-modal-page title="Change the plan" save="Save the plan" back="/admin/plans/one" action="/admin/plans/one" :refusal="$refusal"><input name="name"></x-modal-page>', [
            'refusal' => new ShownRefusal('invalidArgument', 'Some of what was entered needs another look.', ['name' => 'Give it a name.']),
        ]);

        $this->assertStringContainsString('<section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="Change the plan" data-mh-modal-title-id="planTitle" aria-labelledby="planTitle">', $plain);
        $this->assertStringContainsString('<h2 class="mh-modal__title" id="planTitle">Change the plan</h2>', $plain);
        $this->assertStringContainsString('<p class="mh-modal__line">For the plan</p>', $plain);
        $this->assertStringContainsString('<form class="mh-modal__form" method="post" action="/admin/plans/one">', $plain);
        $this->assertStringContainsString('name="_method" value="PATCH"', $plain);
        $this->assertStringContainsString('name="_token"', $plain);
        $this->assertStringContainsString('<a class="btn btn-link" href="/admin/plans/one" data-mh-modal-close>Cancel</a>', $plain);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary">Save the plan</button>', $plain);
        $this->assertStringNotContainsString('data-mh-modal-refusal', $plain);
        $this->assertStringContainsString('<h1 class="mh-modal__title" id="modalPageTitle">', $refused);
        $this->assertStringContainsString('data-mh-modal-refusal tabindex="-1"', $refused);
        $this->assertStringContainsString('Give it a name.', $refused);
        $this->assertStringNotContainsString('_method', $refused);
    }

    public function test_an_are_you_sure_box_is_a_details_whose_body_holds_the_question_the_real_button_and_keep_it(): void
    {
        $this->app->instance('request', Request::create('/admin/people?search=x&cursor=y'));
        $box = (string) $this->blade(<<<'BLADE'
            <x-confirm-action id="endRole" testid="endRole" label="End it" title="End the role?" confirm="End the role" action="/admin/roles/people/one/two" method="delete" small>
                <x-slot:fields><input type="hidden" name="reason" value="moved"></x-slot:fields>
                <p>They lose what the role gives at once.</p>
            </x-confirm-action>
            BLADE);
        $open = (string) $this->blade('<x-confirm-action id="retire" label="Retire" title="Retire it?" confirm="Retire it" action="/admin/roles/one" tone="primary" keep="/admin/roles" open>It goes.</x-confirm-action>');

        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="endRole" data-mh-confirm-action\s+data-testid="endRole"\s*>#', $box);
        $this->assertStringContainsString('<summary class="btn btn-outline-danger btn-sm">End it</summary>', $box);
        $this->assertStringContainsString('<div class="mh-confirm-action__body" data-mh-confirm-action-body data-mh-modal-title-id="endRoleTitle">', $box);
        $this->assertStringContainsString('<h2 class="mh-modal__title" id="endRoleTitle">End the role?</h2>', $box);
        $this->assertStringContainsString('name="_method" value="DELETE"', $box);
        $this->assertStringContainsString('<input type="hidden" name="reason" value="moved">', $box);
        $this->assertStringContainsString('They lose what the role gives at once.', $box);
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger">End the role</button>', $box);
        $this->assertStringContainsString('<a class="btn btn-link" href="/admin/people" data-mh-modal-close>Cancel</a>', $box, 'Keep it leads to the page itself, never to its query.');
        $this->assertStringNotContainsString(' open', strstr($box, '<summary', true) ?: '');
        $this->assertMatchesRegularExpression('#data-mh-confirm-action\s+open\s*>#', $open);
        $this->assertStringContainsString('<summary class="btn btn-outline-primary">Retire</summary>', $open);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary">Retire it</button>', $open);
        $this->assertStringContainsString('href="/admin/roles" data-mh-modal-close>Cancel</a>', $open);
    }

    public function test_no_page_that_takes_a_sign_in_secret_is_drawn_as_a_modals_page(): void
    {
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));
        $modalPages = [];
        foreach ($views as $file) {
            if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (! str_contains($source, '<x-modal-page')) {
                continue;
            }
            $modalPages[] = $file->getFilename();
            $this->assertStringNotContainsString('type="password"', $source, $file->getPathname().' is a modal\'s page and takes a password.');
            foreach (SecretFields::NAMES as $secret) {
                $this->assertStringNotContainsString('name="'.$secret.'"', $source, $file->getPathname().' is a modal\'s page and takes a sign-in secret.');
            }
            $this->assertDoesNotMatchRegularExpression('#/(signIn|confirm|confirmLink|portal/security|portal/signInSecurity|portal/passkeys|portal/secondFactors)/#', $file->getPathname(), $file->getPathname().' changes a sign-in secret and is a modal\'s page.');
        }
        $this->assertContains('assign.blade.php', $modalPages, 'The walk finds the modal pages there are.');
    }
}
