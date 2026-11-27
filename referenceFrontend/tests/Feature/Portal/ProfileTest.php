<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Profile\ShowChild;
use App\Http\Controllers\Portal\Profile\ShowProfile;
use App\Http\Middleware\AnswerModal;
use App\Support\Portal\PortalRefusals;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The portal's profile (App\Http\Controllers\Portal\Profile): one's own contact details and emergency
 * contact as a page to read, with the form that changes them as a form's own page the profile opens in a
 * modal; a child's guardians; a guardian keeping each child's details the same way (docs/design.md
 * POR-9, D186, W-87); and one line for each agreement, the liability waiver among them: signed with the
 * day, or not signed with the link to the page that signs it (AGR-5); each form's save closing its modal
 * into the parts it changed, redrawn in place.
 */
final class ProfileTest extends PortalTestCase
{
    /** The header the modal's script sends a form with. */
    private const array FROM_MODAL = [AnswerModal::HEADER => '1'];

    /**
     * Sign in a member whose own record the API answers on every read.
     *
     * @param  array<string, mixed>  $fields  Fields of their record in place of the defaults.
     */
    private function signInReadEveryTime(array $fields = []): void
    {
        $this->signInAsMember($fields);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, $fields));
    }

    /**
     * Sign in a guardian of one child, whose record the API answers on every read.
     *
     * @param  array<string, mixed>  $fields  Fields of the child's record in place of the defaults.
     * @return string The child's id.
     */
    private function signInAsGuardian(array $fields = []): string
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'etag' => '"r3b15de30438318ca7c51cbc8681157ca"', 'name' => 'Sample Child']]]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['guardianOf' => [['id' => $child, 'etag' => '"r3b15de30438318ca7c51cbc8681157ca"', 'name' => 'Sample Child']]]));
        $this->api->fallback('GET', '/api/v1/people/'.$child, 200, self::personAnswer($child, ['displayName' => 'Sample Child', 'phone' => '+15555550142', ...$fields]));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/certificationHoldings', 200, A::list([]));

        return $child;
    }

    /**
     * The element of a page the modal's script takes.
     *
     * @param  string  $html  The page.
     */
    private static function bodyOf(string $html): string
    {
        self::assertSame(1, preg_match('#<section class="mh-modal-page" data-mh-modal-body.*?</section>#s', $html, $found), 'The page holds the modal\'s body.');

        return $found[0] ?? '';
    }

    public function test_the_profile_is_a_page_to_read_whose_action_opens_the_form_in_a_modal(): void
    {
        $this->signInAsMember();

        $response = $this->get('/portal/profile');

        self::assertPortalPage($response);
        $response->assertSeeInOrder(['data-testid="details"', 'member@example.org', '+15555550100', '1 Sample Street', 'Sample City, Sample Region 00000', 'US'], false);
        $response->assertSeeInOrder(['data-testid="emergencyContact"', 'Sample Contact', 'href="tel:+15555550199"', 'Their relationship to you', 'Friend'], false);
        $response->assertSee('<a class="btn btn-primary" href="http://localhost/portal/profile/edit" data-mh-modal data-mh-target="profileDetails profileContact profilePhoto profileFields" data-testid="editDetails">Edit your details</a>', false);
        $response->assertDontSee('<form method="post" action="http://localhost/portal/profile"', false)->assertDontSee('data-testid="detailsForm"', false);
        $response->assertDontSee('data-testid="guardians"', false)->assertDontSee('data-testid="children"', false);
    }

    public function test_the_form_is_a_page_of_its_own_that_the_modal_takes_whole(): void
    {
        $this->signInReadEveryTime();

        $page = $this->get('/portal/profile/edit');
        $modal = $this->get('/portal/profile/edit', self::FROM_MODAL);

        self::assertPortalPage($page);
        $html = (string) $page->getContent();
        $this->assertSame(1, substr_count($html, 'data-mh-modal-body'), 'One body for the modal.');
        $page->assertSee('<title>Edit your details · ', false)->assertSee('mh-page--reading', false);
        $page->assertSee('<section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="Edit your details"', false);
        $page->assertSee('action="http://localhost/portal/profile" enctype="multipart/form-data"', false)->assertSee('data-testid="detailsForm">', false)->assertSee('name="_method" value="PATCH"', false);
        $page->assertSee('value="member@example.org"', false)->assertSee('value="+15555550100"', false);
        $page->assertSee('value="1 Sample Street"', false)->assertSee('value="Sample Contact"', false)->assertSee('value="Friend"', false);
        $page->assertSee('The two-letter code, such as US.');
        $page->assertSee('<a class="btn btn-link" href="http://localhost/portal/profile" data-mh-modal-close>Cancel</a>', false);
        $this->assertSame(1, substr_count(self::bodyOf($html), 'type="submit"'), 'One Save.');
        $page->assertSee('>Save the details</button>', false)->assertDontSee('type="password"', false);
        self::assertPortalPage($modal);
        $this->assertSame(self::bodyOf($html), self::bodyOf((string) $modal->getContent()));
    }

    public function test_saving_sends_every_part_as_typed_and_the_profile_says_so(): void
    {
        $this->signInAsMember();
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId));

        $response = $this->from('/portal/profile/edit')->patch('/portal/profile', [
            'etag' => self::MEMBER_TAG,
            'phone' => '',
            'postalAddress' => ['lines' => ['2 New Street', '', ''], 'city' => 'New City', 'region' => 'New Region', 'postalCode' => '11111', 'country' => 'US'],
            'emergencyContact' => ['name' => 'New Contact', 'phone' => '+15555550111', 'relationship' => ''],
        ]);

        $response->assertRedirect('http://localhost/portal/profile');
        $this->assertSame([
            'phone' => null,
            'postalAddress' => ['lines' => ['2 New Street'], 'city' => 'New City', 'region' => 'New Region', 'postalCode' => '11111', 'country' => 'US'],
            'emergencyContact' => ['name' => 'New Contact', 'phone' => '+15555550111'],
        ], $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body']);
        $this->get('/portal/profile')->assertSee('data-testid="done"', false)->assertSee('Your details were saved.');
    }

    public function test_the_two_names_stand_first_on_the_form_and_only_the_name_that_changed_is_sent(): void
    {
        $this->signInReadEveryTime(['legalName' => 'Sample Member Legal', 'displayName' => 'Sample']);
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId));

        $form = $this->get('/portal/profile/edit')->assertOk();
        $this->from('/portal/profile/edit')->patch('/portal/profile', [
            'etag' => self::MEMBER_TAG,
            'legalName' => 'Sample Member Legal',
            'displayName' => 'Sam',
            'drawn' => ['legalName' => 'Sample Member Legal', 'displayName' => 'Sample'],
            'email' => 'member@example.org',
        ])->assertRedirect('http://localhost/portal/profile');

        $form->assertSeeInOrder(['>Legal name</label>', 'value="Sample Member Legal"', 'As your government ID shows it.', '>Display name</label>', 'value="Sample"', 'What other people see.', '>Email</label>'], false);
        $form->assertSee('name="drawn[legalName]" value="Sample Member Legal"', false)->assertSee('name="drawn[displayName]" value="Sample"', false);
        $this->assertMatchesRegularExpression('#name="legalName"\s+value="Sample Member Legal" autocomplete="name"\s+maxlength="200"\s+required#', (string) $form->getContent());
        $body = $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body'];
        $this->assertSame('Sam', $body['displayName'] ?? null, 'The display name that changed is sent.');
        $this->assertArrayNotHasKey('legalName', $body, 'The legal name typed as it was drawn is not sent.');
    }

    public function test_saving_from_the_modal_closes_it_onto_the_profile(): void
    {
        $this->signInAsMember();
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId));

        $saved = $this->from('/portal/profile')->patch('/portal/profile', ['email' => 'member@example.org', 'phone' => '+15555550111', 'etag' => self::MEMBER_TAG], self::FROM_MODAL);

        $saved->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/portal/profile')->assertHeaderMissing('Location');
        $this->assertCount(1, $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId));
        $this->drawAfresh();
        $this->signInAsMember(['phone' => '+15555550111']);
        $html = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::DETAILS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowProfile::DETAILS);
        $this->assertStringContainsString('+15555550111', $parts['profileDetails']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your details were saved.</div>', $html);
    }

    public function test_a_childs_details_saved_from_the_modal_close_it_and_redraw_the_head_and_the_details(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->answer('PATCH', '/api/v1/people/'.$child, 200, self::personAnswer($child, ['displayName' => 'Sample Child']));

        $this->call('PATCH', '/portal/profile/children/'.$child, ['email' => '', 'phone' => '+15555550143', 'etag' => self::MEMBER_TAG], [], [], InPlace::fromModal(url('/portal/profile/children/'.$child)))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal/profile/children/'.$child));
        $this->drawAfresh();
        $child = $this->signInAsGuardian(['displayName' => 'Robin Child', 'phone' => '+15555550143']);
        $html = (string) $this->get('/portal/profile/children/'.$child, InPlace::read(ShowChild::DETAILS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowChild::DETAILS);
        $this->assertStringContainsString('Robin Child', $parts['childHead']);
        $this->assertStringContainsString('+15555550143', $parts['profileDetails']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Their details were saved.</div>', $html);
    }

    public function test_a_refusal_comes_back_to_the_forms_own_page_in_the_apis_words_with_the_field_marked(): void
    {
        $this->signInReadEveryTime();
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['phone' => 'This is not a phone number.']));

        $response = $this->from('/portal/profile')->patch('/portal/profile', ['phone' => 'not a number', 'etag' => self::MEMBER_TAG], self::FROM_MODAL);

        $response->assertStatus(303)->assertRedirect('http://localhost/portal/profile/edit');
        $page = $this->get('/portal/profile/edit', self::FROM_MODAL);
        self::assertPortalPage($page);
        $body = self::bodyOf((string) $page->getContent());
        $this->assertMatchesRegularExpression('#<div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1">\s*<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="malformed">#', $body);
        $this->assertStringContainsString('Some of what was entered needs another look.', $body);
        $this->assertStringContainsString('This is not a phone number.', $body);
        $this->assertStringNotContainsString('A developer\'s message the page never shows.', $body);
        $this->assertStringContainsString('value="not a number"', $body);
        $this->assertMatchesRegularExpression('/<input type="tel" class="form-control is-invalid" id="details-phone"/', $body);
    }

    public function test_details_the_old_member_system_keeps_are_shown_whole_and_the_rest_offered_to_change(): void
    {
        $this->signInReadEveryTime(['inChargeElsewhere' => true]);

        $response = $this->get('/portal/profile');

        self::assertPortalPage($response);
        $response->assertSee('data-testid="detailsElsewhere"', false)->assertSee("Your legal name, date of birth, email and phone are still kept in the old member system, so they can't be changed here yet.", false);
        $response->assertSee('member@example.org')->assertSee('1 Sample Street')->assertSee('Sample Contact');
        $response->assertSee('<a class="btn btn-primary" href="http://localhost/portal/profile/edit" data-mh-modal data-mh-target="profileDetails profileContact profilePhoto profileFields" data-testid="editDetails">Edit your details</a>', false);
    }

    public function test_the_form_of_an_imported_record_draws_what_the_old_member_system_keeps_disabled_and_the_rest_open(): void
    {
        $this->signInReadEveryTime(['inChargeElsewhere' => true, 'legalName' => 'Sample Member Legal']);

        $form = $this->get('/portal/profile/edit');

        self::assertPortalPage($form);
        $html = self::bodyOf((string) $form->getContent());
        $hint = 'Kept in the old member system. It can&#039;t be changed here yet.';
        $this->assertMatchesRegularExpression('#name="legalName"\s+value="Sample Member Legal"[^>]*disabled#', $html);
        $this->assertMatchesRegularExpression('#id="details-signInEmail" value="member@example.org" disabled#', $html);
        $this->assertMatchesRegularExpression('#name="phone"\s+value="\+15555550100"[^>]*disabled#', $html);
        $this->assertSame(2, substr_count($html, $hint), 'Each field the old member system keeps says so.');
        $this->assertSame(3, substr_count($html, ' disabled'), 'Only those two and the email are disabled.');
        $this->assertStringNotContainsString('name="drawn[legalName]"', $html);
        $this->assertMatchesRegularExpression('#name="displayName"[^>]*required#', $html);
        $this->assertStringContainsString('name="postalAddress[city]"', $html);
        $this->assertStringContainsString('name="emergencyContact[name]"', $html);
    }

    public function test_saving_an_imported_record_sends_the_display_name_and_none_of_what_the_old_member_system_keeps(): void
    {
        $this->signInReadEveryTime(['inChargeElsewhere' => true, 'displayName' => 'Sample']);
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId));

        $this->from('/portal/profile/edit')->patch('/portal/profile', [
            'etag' => self::MEMBER_TAG,
            'displayName' => 'Sam',
            'drawn' => ['displayName' => 'Sample'],
            'postalAddress' => ['lines' => ['1 Sample Street', '', ''], 'city' => 'Sample City', 'region' => 'Sample Region', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550199', 'relationship' => 'Friend'],
        ])->assertRedirect('http://localhost/portal/profile');

        $body = $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body'];
        $this->assertSame('Sam', $body['displayName'] ?? null);
        $this->assertSame(['displayName', 'postalAddress', 'emergencyContact'], array_keys($body), 'The legal name, the email and the phone are not sent.');
    }

    public function test_a_refusal_because_the_old_member_system_keeps_a_field_is_drawn_in_the_form_in_the_apis_words(): void
    {
        $this->signInReadEveryTime(['inChargeElsewhere' => true]);
        $words = 'The system being left is still in charge of this person\'s details, so they are read-only here.';
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 422, A::refusal('inChargeElsewhere', $words));

        $this->from('/portal/profile')->patch('/portal/profile', ['email' => 'new@example.org', 'etag' => self::MEMBER_TAG], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/portal/profile/edit');

        $body = self::bodyOf((string) $this->get('/portal/profile/edit', self::FROM_MODAL)->getContent());
        $this->assertStringContainsString('data-mh-modal-refusal', $body);
        $this->assertStringContainsString('data-code="inChargeElsewhere"', $body);
        $this->assertStringContainsString(e($words), $body);
    }

    public function test_the_profile_has_one_line_email_with_change_and_the_link_to_a_different_address(): void
    {
        $this->signInAsMember();

        $response = $this->get('/portal/profile');

        self::assertPortalPage($response);
        $details = InPlace::part((string) $response->getContent(), 'profileDetails');
        $this->assertMatchesRegularExpression('#<dt class="col-12 col-sm-5">Email</dt>\s*<dd class="col-12 col-sm-7" data-testid="detailsEmail">\s*<span class="text-break">member@example.org</span>#', $details);
        $this->assertStringContainsString('href="http://localhost/portal/security/signInAddress?from=profile" data-testid="changeEmail">Change</a>', $details);
        $this->assertStringContainsString('<a href="http://localhost/portal/profile/messageEmail" data-mh-modal="" data-mh-target="profileDetails" data-testid="addMessageEmail">Send messages to a different address</a>', $details);
        $this->assertStringNotContainsString('Email for messages', $details);
    }

    public function test_the_edit_form_draws_the_email_disabled_with_the_way_to_change_it_and_sends_none(): void
    {
        $this->signInReadEveryTime();
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId));

        $html = self::bodyOf((string) $this->get('/portal/profile/edit')->assertOk()->getContent());
        $this->from('/portal/profile/edit')->patch('/portal/profile', ['etag' => self::MEMBER_TAG, 'displayName' => 'Sample Member', 'phone' => '+15555550100'])
            ->assertRedirect('http://localhost/portal/profile');

        $this->assertMatchesRegularExpression('#<label class="form-label" for="details-signInEmail">Email</label>\s*<input type="email" class="form-control" id="details-signInEmail" value="member@example.org" disabled#', $html);
        $this->assertStringContainsString('You sign in with this address and we send your messages to it. <a href="http://localhost/portal/security/signInAddress?from=profile">Change your email</a>', $html);
        $this->assertStringNotContainsString('name="email"', $html);
        $body = $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body'];
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('email', $body, 'The form sends no email.');
    }

    public function test_a_person_with_no_sign_in_reads_one_line_email_and_changes_it_on_the_form(): void
    {
        $this->signInReadEveryTime(['signInAddress' => null, 'email' => 'messages@example.org']);
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId));

        $details = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileDetails');
        $form = $this->get('/portal/profile/edit')->assertOk();
        $this->from('/portal/profile/edit')->patch('/portal/profile', ['etag' => self::MEMBER_TAG, 'email' => 'new@example.org'])->assertRedirect('http://localhost/portal/profile');

        $this->assertStringContainsString('messages@example.org', $details);
        $this->assertStringNotContainsString('data-testid="changeEmail"', $details);
        $this->assertStringNotContainsString('data-testid="addMessageEmail"', $details);
        $form->assertSee('>Email</label>', false)->assertSee('name="email"', false)->assertSee('We send your messages here.');
        $this->assertSame('new@example.org', $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body']['email'] ?? null);
    }

    public function test_the_modal_saves_a_separate_address_and_the_line_says_it_is_not_confirmed_yet(): void
    {
        $this->signInReadEveryTime();
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['email' => 'other@example.org', 'emailConfirmed' => false]));

        $page = $this->get('/portal/profile/messageEmail');
        $modal = $this->get('/portal/profile/messageEmail', self::FROM_MODAL);
        $saved = $this->from('/portal/profile')->put('/portal/profile/messageEmail', ['email' => 'other@example.org', 'etag' => self::MEMBER_TAG], self::FROM_MODAL);

        self::assertPortalPage($page);
        $page->assertSee('<section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="Send messages to a different address"', false);
        $page->assertSee('You still sign in with member@example.org.')->assertSee('>Email for messages</label>', false)->assertSee('name="email"', false)->assertSee('>Save</button>', false);
        $page->assertSee('name="_method" value="PUT"', false)->assertSee('name="etag" value="'.e(self::MEMBER_TAG).'"', false);
        $this->assertSame(self::bodyOf((string) $page->getContent()), self::bodyOf((string) $modal->getContent()));
        $saved->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/portal/profile');
        $calls = $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId);
        $this->assertSame(['email' => 'other@example.org'], $calls[0]['body']);
        $this->assertSame(self::MEMBER_TAG, $calls[0]['headers']['If-Match'] ?? null);
        $this->drawAfresh();
        $this->signInAsMember(['email' => 'other@example.org', 'emailConfirmed' => false]);
        $html = (string) $this->get('/portal/profile', InPlace::read('profileDetails'))->assertOk()->getContent();
        $details = InPlace::part($html, 'profileDetails');
        $this->assertStringContainsString('data-mh-notice data-testid="done">We sent a link to other@example.org. Your messages go there once you open it.</div>', $html);
        $this->assertMatchesRegularExpression('#<dt class="col-12 col-sm-5">Email for messages</dt>\s*<dd class="col-12 col-sm-7" data-testid="detailsEmailForMessages">\s*<span class="text-break">other@example.org</span>\s*<span class="badge bg-warning-lt" data-testid="emailNotConfirmed">Not confirmed</span>#', $details);
        $this->assertStringContainsString('We send your messages to member@example.org until you open the link we sent to other@example.org.', $details);
        $this->assertStringContainsString('<a class="btn btn-outline-primary btn-sm" href="http://localhost/portal/profile/messageEmail" data-mh-modal="" data-mh-target="profileDetails" data-testid="changeMessageEmail">Change</a>', $details);
        $this->assertStringNotContainsString('data-testid="addMessageEmail"', $details);
    }

    public function test_a_confirmed_separate_address_reads_without_the_mark_and_its_form_starts_from_it(): void
    {
        $this->signInReadEveryTime(['email' => 'other@example.org', 'emailConfirmed' => true]);

        $details = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileDetails');
        $form = $this->get('/portal/profile/messageEmail')->assertOk();

        $this->assertStringContainsString('<span class="text-break">other@example.org</span>', $details);
        $this->assertStringNotContainsString('Not confirmed', $details);
        $this->assertStringNotContainsString('until you open the link', $details);
        $this->assertStringContainsString('data-testid="removeMessageEmail"', $details);
        $form->assertSee('value="other@example.org"', false);
    }

    public function test_remove_asks_first_and_sends_the_messages_to_the_sign_in_address_again_in_place(): void
    {
        $this->signInAsMember(['email' => 'other@example.org', 'emailConfirmed' => true]);
        $this->api->answer('PATCH', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId));

        $form = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileDetails');
        $this->call('DELETE', '/portal/profile/messageEmail', ['etag' => self::MEMBER_TAG], [], [], InPlace::pressed('profileDetails', url('/portal/profile')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/portal/profile');

        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="removeMessageEmail" data-mh-confirm-action="" data-testid="removeMessageEmail">\s*<summary class="btn btn-outline-danger btn-sm">Remove</summary>.*Remove other@example\.org\?.*<form class="mh-modal__form" method="post" action="http://localhost/portal/profile/messageEmail" data-mh-target="profileDetails">#s', $form, 'Remove asks first, in its box.');
        $this->assertStringContainsString('name="_method" value="DELETE"', $form);
        $this->assertSame(['email' => null], $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body']);
        $this->drawAfresh();
        $this->signInAsMember();
        $html = (string) $this->get('/portal/profile', InPlace::read('profileDetails'))->assertOk()->getContent();
        $details = InPlace::part($html, 'profileDetails');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your messages go to member@example.org again.</div>', $html);
        $this->assertStringNotContainsString('Email for messages', $details);
        $this->assertStringContainsString('data-testid="addMessageEmail"', $details);
    }

    public function test_while_the_old_member_system_keeps_the_details_the_separate_address_controls_are_drawn_disabled(): void
    {
        $this->signInAsMember(['inChargeElsewhere' => true, 'email' => 'imported@example.org', 'emailConfirmed' => true]);
        $withSeparate = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileDetails');
        $this->drawAfresh();
        $this->signInAsMember(['inChargeElsewhere' => true]);
        $withNone = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileDetails');

        $this->assertStringContainsString('<span class="text-break">imported@example.org</span>', $withSeparate);
        InPlace::assertDisabledIn($withSeparate, 'changeMessageEmail', 'Kept in the old member system');
        InPlace::assertDisabledIn($withSeparate, 'removeMessageEmail', 'Kept in the old member system');
        InPlace::assertDisabledIn($withNone, 'addMessageEmail', 'Kept in the old member system');
        $this->assertStringContainsString('data-testid="changeEmail">Change</a>', $withNone);
    }

    public function test_a_date_of_birth_on_record_is_the_day_with_nothing_to_press(): void
    {
        $this->signInAsMember(['dateOfBirth' => '1990-04-02']);

        $details = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileDetails');

        $this->assertMatchesRegularExpression('#<dt class="col-12 col-sm-5">Date of birth</dt>\s*<dd class="col-12 col-sm-7 mb-0" data-testid="detailsDateOfBirth">\s*2 Apr 1990\s*</dd>#', $details);
        $this->assertStringNotContainsString('data-testid="addDateOfBirth"', $details);
    }

    public function test_with_none_on_record_add_opens_the_form_whose_save_redraws_the_card(): void
    {
        $this->signInReadEveryTime(['dateOfBirth' => null, 'under18' => null]);
        $this->api->answer('PUT', '/api/v1/people/'.$this->personId.'/dateOfBirth', 200, self::personAnswer($this->personId, ['dateOfBirth' => '1990-04-02']));

        $details = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileDetails');
        $page = $this->get('/portal/profile/dateOfBirth');
        $modal = $this->get('/portal/profile/dateOfBirth', self::FROM_MODAL);
        $saved = $this->from('/portal/profile')->put('/portal/profile/dateOfBirth', ['dateOfBirth' => '1990-04-02', 'etag' => self::MEMBER_TAG], self::FROM_MODAL);

        $this->assertMatchesRegularExpression('#data-testid="detailsDateOfBirth">\s*None\s*<a class="btn btn-outline-primary btn-sm ms-2" href="http://localhost/portal/profile/dateOfBirth" data-mh-modal="" data-mh-target="profileDetails" data-testid="addDateOfBirth" aria-label="Add your date of birth">Add</a>#', $details);
        self::assertPortalPage($page);
        $page->assertSee('<section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="Add your date of birth"', false);
        $page->assertSee('>Date of birth</label>', false)->assertSee('type="date"', false)->assertSee('name="dateOfBirth"', false)->assertSee(' required', false)->assertSee('max="', false);
        $page->assertSee('Check it before you save. You can&#039;t change it later. Only an admin can correct it.', false)->assertSee('>Save</button>', false);
        $page->assertSee('name="_method" value="PUT"', false)->assertSee('name="etag" value="'.e(self::MEMBER_TAG).'"', false);
        $this->assertSame(self::bodyOf((string) $page->getContent()), self::bodyOf((string) $modal->getContent()));
        $saved->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/portal/profile');
        $calls = $this->api->callsTo('PUT', '/api/v1/people/'.$this->personId.'/dateOfBirth');
        $this->assertSame(['dateOfBirth' => '1990-04-02'], $calls[0]['body']);
        $this->assertSame(self::MEMBER_TAG, $calls[0]['headers']['If-Match'] ?? null);
        $this->drawAfresh();
        $this->signInAsMember(['dateOfBirth' => '1990-04-02']);
        $html = (string) $this->get('/portal/profile', InPlace::read('profileDetails'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your date of birth is saved.</div>', $html);
        $this->assertStringContainsString('2 Apr 1990', InPlace::part($html, 'profileDetails'));
    }

    public function test_a_refusal_of_the_date_of_birth_is_drawn_in_its_form_with_the_field_marked(): void
    {
        $this->signInReadEveryTime(['dateOfBirth' => null, 'under18' => null]);
        $this->api->answer('PUT', '/api/v1/people/'.$this->personId.'/dateOfBirth', 409, A::refusal('dateOfBirthConflict', 'That date of birth doesn\'t match the age on your record. Ask an admin to add your date of birth.', ['dateOfBirth' => 'Not the age on your record.']));

        $this->from('/portal/profile')->put('/portal/profile/dateOfBirth', ['dateOfBirth' => '2015-04-02', 'etag' => self::MEMBER_TAG], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/portal/profile/dateOfBirth');
        $body = self::bodyOf((string) $this->get('/portal/profile/dateOfBirth', self::FROM_MODAL)->getContent());

        $this->assertStringContainsString('data-code="dateOfBirthConflict"', $body);
        $this->assertStringContainsString('That date of birth doesn&#039;t match the age on your record. Ask an admin to add your date of birth.', $body);
        $this->assertStringContainsString('Not the age on your record.', $body);
        $this->assertStringContainsString('value="2015-04-02"', $body);
        $this->assertMatchesRegularExpression('/<input type="date" class="form-control is-invalid" id="dateOfBirth-dateOfBirth"/', $body);
    }

    public function test_the_form_leads_back_to_the_profile_where_a_date_is_on_record_or_the_old_member_system_keeps_it(): void
    {
        $this->signInReadEveryTime();
        $this->get('/portal/profile/dateOfBirth')->assertRedirect('http://localhost/portal/profile');
        $this->drawAfresh();
        $this->signInReadEveryTime(['dateOfBirth' => null, 'under18' => null, 'inChargeElsewhere' => true]);
        $this->get('/portal/profile/dateOfBirth')->assertRedirect('http://localhost/portal/profile');
    }

    public function test_while_the_old_member_system_keeps_the_details_add_is_drawn_disabled(): void
    {
        $this->signInAsMember(['dateOfBirth' => null, 'under18' => null, 'inChargeElsewhere' => true]);

        $details = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileDetails');

        InPlace::assertDisabledIn($details, 'addDateOfBirth', 'Kept in the old member system');
        $this->assertStringContainsString('legal name, date of birth, email and phone are still kept in the old member system', $details);
    }

    public function test_a_childs_page_draws_no_date_of_birth_line(): void
    {
        $child = $this->signInAsGuardian(['dateOfBirth' => null]);

        $details = InPlace::part((string) $this->get('/portal/profile/children/'.$child)->assertOk()->getContent(), 'profileDetails');

        $this->assertStringNotContainsString('detailsDateOfBirth', $details);
        $this->assertStringNotContainsString('addDateOfBirth', $details);
    }

    public function test_no_emergency_contact_says_so_and_offers_to_add_one(): void
    {
        $this->signInAsMember(['emergencyContact' => null, 'postalAddress' => null, 'phone' => null]);

        $response = $this->get('/portal/profile');

        self::assertPortalPage($response);
        $response->assertSeeInOrder(['data-testid="noEmergencyContact"', 'You have no emergency contact on record.', 'href="http://localhost/portal/profile/edit" data-mh-modal data-mh-target="profileDetails profileContact profilePhoto profileFields">Add one</a>'], false);
        $response->assertSeeInOrder(['data-testid="detailsPhone">None', 'data-testid="detailsAddress">', 'None'], false);
    }

    public function test_a_child_sees_their_guardians_with_how_to_reach_each(): void
    {
        $this->signInAsMember(['guardians' => [['id' => A::id('guardian'), 'etag' => '"r9ea67d05453ac1f268bdb83bb8f6a987"', 'name' => 'Sample Guardian', 'email' => 'guardian@example.org', 'phone' => '+15555550123']]]);

        $response = $this->get('/portal/profile');

        $response->assertOk()->assertSee('data-testid="guardians"', false)->assertSee('Sample Guardian');
        $response->assertSee('href="mailto:guardian@example.org"', false)->assertSee('href="tel:+15555550123"', false);
    }

    public function test_a_guardian_sees_their_children_each_linked_to_their_page(): void
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'etag' => '"r3b15de30438318ca7c51cbc8681157ca"', 'name' => 'Sample Child']]]);

        $this->get('/portal/profile')->assertOk()->assertSee('data-testid="children"', false)
            ->assertSee('href="http://localhost/portal/profile/children/'.$child.'"', false)->assertSee('Sample Child');
    }

    public function test_a_guardian_reads_their_childs_details_and_changes_them_through_the_form(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->answer('PATCH', '/api/v1/people/'.$child, 200, self::personAnswer($child, ['displayName' => 'Sample Child']));

        $page = $this->get('/portal/profile/children/'.$child);
        self::assertPortalPage($page);
        $page->assertSee('Sample Child')->assertSee('+15555550142')->assertSee('Their relationship to your child');
        $page->assertSeeInOrder(['<dt class="col-12 col-sm-5">Email</dt>', 'member@example.org'], false)->assertDontSee('Email for messages')->assertDontSee('data-testid="changeEmail"', false);
        $page->assertSee('href="http://localhost/portal/profile/children/'.$child.'/edit" data-mh-modal data-mh-target="childHead profileDetails profileContact" data-testid="editDetails">Edit their details</a>', false);
        $page->assertSee('href="http://localhost/portal/profile"', false)->assertDontSee('data-testid="childDetailsForm"', false);

        $form = $this->get('/portal/profile/children/'.$child.'/edit');
        self::assertPortalPage($form);
        $form->assertSee('value="+15555550142"', false)->assertSee('data-testid="childDetailsForm"', false)->assertSee('For Sample Child');
        $form->assertSee('action="http://localhost/portal/profile/children/'.$child.'"', false)->assertSee('We send their messages here.');
        $form->assertSee('>Email</label>', false)->assertSee('name="email"', false);
        $form->assertSee('<a class="btn btn-link" href="http://localhost/portal/profile/children/'.$child.'" data-mh-modal-close>Cancel</a>', false);

        $saved = $this->from('/portal/profile/children/'.$child.'/edit')->patch('/portal/profile/children/'.$child, ['email' => '', 'phone' => '+15555550143', 'etag' => self::MEMBER_TAG]);

        $saved->assertRedirect('http://localhost/portal/profile/children/'.$child);
        $this->assertSame(['email' => null, 'phone' => '+15555550143', 'postalAddress' => null, 'emergencyContact' => null], $this->api->callsTo('PATCH', '/api/v1/people/'.$child)[0]['body']);
        $this->get('/portal/profile/children/'.$child)->assertSee('Their details were saved.');
    }

    public function test_a_refused_change_of_a_childs_details_comes_back_to_its_form(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->answer('PATCH', '/api/v1/people/'.$child, 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['phone' => 'This is not a phone number.']));

        $refused = $this->from('/portal/profile/children/'.$child)->patch('/portal/profile/children/'.$child, ['phone' => 'nine', 'etag' => self::MEMBER_TAG], self::FROM_MODAL);

        $refused->assertStatus(303)->assertRedirect('http://localhost/portal/profile/children/'.$child.'/edit');
        $this->get('/portal/profile/children/'.$child.'/edit')->assertSee('This is not a phone number.')->assertSee('value="nine"', false)
            ->assertSee('data-mh-modal-refusal', false);
    }

    public function test_a_childs_details_the_old_member_system_keeps_are_offered_to_change_for_the_rest(): void
    {
        $child = $this->signInAsGuardian(['inChargeElsewhere' => true]);

        $page = $this->get('/portal/profile/children/'.$child)->assertOk();
        $form = $this->get('/portal/profile/children/'.$child.'/edit');

        $page->assertSee('data-testid="detailsElsewhere"', false)->assertSee("Their legal name, date of birth, email and phone are still kept in the old member system, so they can't be changed here yet.", false);
        $page->assertSee('href="http://localhost/portal/profile/children/'.$child.'/edit" data-mh-modal data-mh-target="childHead profileDetails profileContact" data-testid="editDetails">Edit their details</a>', false);
        self::assertPortalPage($form);
        $html = self::bodyOf((string) $form->getContent());
        $this->assertMatchesRegularExpression('#name="phone"\s+value="\+15555550142"[^>]*disabled#', $html);
        $this->assertSame(3, substr_count($html, 'Kept in the old member system. It can&#039;t be changed here yet.'));
        $this->assertStringContainsString('name="emergencyContact[name]"', $html);
    }

    public function test_a_person_who_is_not_ones_child_is_refused_and_the_api_is_not_asked(): void
    {
        $other = A::id('other');
        $this->signInAsMember(['guardianOf' => [['id' => A::id('child'), 'etag' => '"r233ef573387d6bf414b68fa3c60bd2d0"', 'name' => 'Sample Child']]]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['guardianOf' => [['id' => A::id('child'), 'etag' => '"r233ef573387d6bf414b68fa3c60bd2d0"', 'name' => 'Sample Child']]]));

        $page = $this->get('/portal/profile/children/'.$other);
        $form = $this->get('/portal/profile/children/'.$other.'/edit');
        $change = $this->patch('/portal/profile/children/'.$other, ['phone' => '+15555550143', 'etag' => self::MEMBER_TAG]);

        self::assertPortalPage($page, 403);
        $page->assertSee(PortalRefusals::NOT_REACHED);
        self::assertPortalPage($form, 403);
        $form->assertSee(PortalRefusals::NOT_REACHED);
        $change->assertForbidden();
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$other));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/people/'.$other));
    }

    public function test_a_childs_record_the_api_refuses_is_shown_in_its_words(): void
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'etag' => '"r3b15de30438318ca7c51cbc8681157ca"', 'name' => 'Sample Child']]]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, ['guardianOf' => [['id' => $child, 'etag' => '"r3b15de30438318ca7c51cbc8681157ca"', 'name' => 'Sample Child']]]));
        $this->api->fallback('GET', '/api/v1/people/'.$child, 404, A::refusal('notFound', 'There is no such person.'));

        $page = $this->get('/portal/profile/children/'.$child);
        $form = $this->get('/portal/profile/children/'.$child.'/edit');

        self::assertPortalPage($page, 404);
        $page->assertSee('There is no such person.');
        self::assertPortalPage($form, 404);
        $form->assertSee('There is no such person.');
    }

    public function test_a_refused_own_record_is_the_apis_refusal_page(): void
    {
        $this->signInHolding([]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 403, A::refusal('scopeExcludes', 'This sign-in cannot read your profile.'));

        $page = $this->get('/portal/profile');
        $form = $this->get('/portal/profile/edit');

        self::assertPortalPage($page, 403);
        $page->assertSee('This sign-in cannot read your profile.');
        self::assertPortalPage($form, 403);
        $form->assertSee('This sign-in cannot read your profile.');
    }

    public function test_each_agreement_has_one_line_signed_with_the_day_or_not_signed_with_the_page_that_signs_it(): void
    {
        $this->signInReadEveryTime(self::agreementsIncluded([$this->agreementLine('liabilityWaiverxxxxxxx', 'Liability waiver', true), $this->agreementLine('toolRulesxxxxxxxxxxxxx', 'Tool rules', false)]));

        $this->get('/portal/profile')->assertOk()
            ->assertSeeInOrder(['Agreements', 'Liability waiver:', 'signed on 15 Jan 2030', 'Tool rules:', 'not signed.', 'href="/portal/agreements/toolRulesxxxxxxxxxxxxx/versions/2" data-mh-modal data-mh-target="profileAgreements">Sign it</a>'], false);
    }

    public function test_an_agreement_to_sign_again_by_a_day_says_the_day_while_current_and_sign_again_once_not_with_the_link_to_the_new_version(): void
    {
        $this->signInReadEveryTime(self::agreementsIncluded([
            [...$this->agreementLine('liabilityWaiverxxxxxxx', 'Liability waiver', true), 'signAgainBy' => '2030-02-01'],
            [...$this->agreementLine('toolRulesxxxxxxxxxxxxx', 'Tool rules', false), 'signAgainBy' => '2030-01-10'],
            $this->agreementLine('memberAgreementxxxxxxx', 'Member agreement', true),
        ]));

        $page = $this->get('/portal/profile')->assertOk();
        $html = (string) $page->getContent();

        $page->assertSeeInOrder([
            'Liability waiver:', 'signed on 15 Jan 2030. Sign again by 1 Feb 2030.', 'href="/portal/agreements/liabilityWaiverxxxxxxx/versions/2" data-mh-modal data-mh-target="profileAgreements">Sign the new version</a>',
            'Tool rules:', 'sign again.', 'href="/portal/agreements/toolRulesxxxxxxxxxxxxx/versions/2" data-mh-modal data-mh-target="profileAgreements">Sign the new version</a>',
            'Member agreement:', 'signed on 15 Jan 2030',
        ], false);
        $this->assertStringNotContainsString('memberAgreement/versions/2"', $html, 'A person current with no day to sign again by is offered no link.');
        $this->assertStringNotContainsString('not signed.', $html);
    }

    public function test_each_signature_links_to_the_page_that_shows_what_it_signed(): void
    {
        $olderAt = (new \DateTimeImmutable(A::MOMENT))->modify('-1 year');
        $older = ['id' => A::id('olderSignature'), 'etag' => '"rf7f650623e968714b4b4db07a7af2e5f"', 'personId' => $this->personId, 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 1, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'portal', 'credentialType' => null, 'nameAsSigned' => 'Sample Member', 'signedAt' => $olderAt->format(\DATE_ATOM), 'voided' => false, 'hasScan' => false, 'counts' => true];
        $line = $this->agreementLine('liabilityWaiverxxxxxxx', 'Liability waiver', true);
        $this->signInReadEveryTime(self::agreementsIncluded([[...$line, 'signatures' => [...$line['signatures'], $older]]]));

        $this->get('/portal/profile')->assertOk()->assertSeeInOrder([
            'Liability waiver:', 'href="/portal/profile/agreements/'.A::id('signature').'"', 'View version 2, signed on 15 Jan 2030',
            'href="/portal/profile/agreements/'.A::id('olderSignature').'"', 'View version 1, signed on '.$olderAt->format('j M Y'),
        ], false);
    }

    public function test_a_signature_made_at_a_check_in_tablet_is_listed_as_any_other(): void
    {
        $line = $this->agreementLine('liabilityWaiverxxxxxxx', 'Liability waiver', true);
        $line['signatures'][0] = [...$line['signatures'][0], 'place' => 'checkInTablet', 'credentialType' => 'classPass'];
        $this->signInReadEveryTime(self::agreementsIncluded([$line]));

        $this->get('/portal/profile')->assertOk()
            ->assertSee('href="/portal/profile/agreements/'.A::id('signature').'" data-testid="signedAgreementLink">View version 2, signed on 15 Jan 2030</a>', false)
            ->assertDontSee('tablet')->assertDontSee('class pass');
    }

    public function test_a_agreement_not_signed_or_run_out_links_to_the_page_that_signs_it_and_says_no_day(): void
    {
        $this->signInReadEveryTime(self::agreementsIncluded([$this->agreementLine('liabilityWaiverxxxxxxx', 'Liability waiver', false)]));

        $unsigned = (string) $this->get('/portal/profile')->assertOk()->getContent();

        $this->assertStringContainsString('href="/portal/agreements/liabilityWaiverxxxxxxx/versions/2" data-mh-modal data-mh-target="profileAgreements">Sign it</a>', $unsigned);
        $this->assertStringNotContainsString('signed on', $unsigned);
    }

    public function test_a_signature_a_merge_voided_is_shown_as_not_counted_beside_the_way_to_sign(): void
    {
        $voided = ['id' => A::id('signature'), 'etag' => '"r20da7d163ccf9e766d1ce8175f858642"', 'personId' => $this->personId, 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 2, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'registering', 'credentialType' => null, 'nameAsSigned' => 'Typed Name', 'signedAt' => A::MOMENT, 'voided' => true, 'hasScan' => false, 'counts' => false];
        $this->signInReadEveryTime(self::agreementsIncluded([[...$this->agreementLine('liabilityWaiverxxxxxxx', 'Liability waiver', false), 'signatures' => [$voided]], $this->agreementLine('toolRulesxxxxxxxxxxxxx', 'Tool rules', true)]));

        $page = $this->get('/portal/profile')->assertOk()->assertSeeInOrder(['Liability waiver:', 'not signed.', 'Sign it</a>', 'Not counted: signed before the email address was confirmed.', 'Tool rules:', 'signed on'], false);

        $this->assertSame(1, substr_count((string) $page->getContent(), 'Not counted:'), 'Only the line with a voided signature says so.');
    }

    public function test_agreements_offered_and_not_given_are_told_in_the_card(): void
    {
        $this->signInReadEveryTime(self::agreementsNotGiven());

        $this->get('/portal/profile')->assertOk()->assertSeeInOrder(['Agreements', 'The member system gave a response this page cannot read. Try again in a minute.']);
    }

    public function test_the_profile_reads_the_record_with_its_agreements_and_never_calls_the_list(): void
    {
        $this->signInReadEveryTime(self::agreementsIncluded([$this->agreementLine('liabilityWaiverxxxxxxx', 'Liability waiver', true)]));

        $this->get('/portal/profile')->assertOk()->assertSee('Liability waiver:');

        $this->assertSame([['include' => 'agreements']], array_column($this->api->callsTo('GET', '/api/v1/people/'.$this->personId), 'query'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/agreements'));
    }

    /**
     * Where the person stands in one agreement, as listPersonAgreements answers it: current by one
     * signature, or not current with none.
     *
     * @param  string  $key  The agreement's key.
     * @param  string  $name  Its name.
     * @param  bool  $current  Whether they are current in it.
     * @return array<string, mixed>
     */
    private function agreementLine(string $key, string $name, bool $current): array
    {
        $signature = ['id' => A::id('signature'), 'etag' => '"r20da7d163ccf9e766d1ce8175f858642"', 'personId' => $this->personId, 'documentId' => $key, 'versionNumber' => 2, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'portal', 'credentialType' => null, 'nameAsSigned' => 'Sample Member', 'signedAt' => A::MOMENT, 'voided' => false, 'hasScan' => false, 'counts' => true];

        return ['etag' => '"rd1aaf62cd7f92656eaa84b0bccf48b69"', 'personId' => $this->personId, 'documentId' => $key, 'title' => $name, 'currentVersionNumber' => 2, 'current' => $current, 'stillToSign' => $current ? [] : ['person'], 'signers' => ['person'], 'signAgainBy' => null, 'signatures' => $current ? [$signature] : []];
    }
}
