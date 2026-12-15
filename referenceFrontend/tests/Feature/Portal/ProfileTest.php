<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Profile\ShowChild;
use App\Http\Controllers\Portal\Profile\ShowProfile;
use App\Http\Middleware\RespondToModal;
use App\Support\Portal\PortalRefusals;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CallsMade;
use Tests\Support\InPlace;

/**
 * The portal's profile (App\Http\Controllers\Portal\Profile): one's own profile and a guardian's page of
 * each child, each a page that is its form under the record head, with Back alone, Save and Discard and the
 * links to its sections (docs/design.md POR-9, D186, W-87, D317); Save sending what the details' form always
 * sent, with the record's tag, and nothing where nothing changed; the fields whose setting the code decides
 * (the legal name, the date of birth, the private photo, a field the person may not set) never read from
 * what is sent where the page did not offer them, and a post that forges one as drawn the API's to refuse; the address for messages saved apart by its own forms; and
 * one line for each agreement, the liability waiver among them: signed with the day, or not signed with the
 * link to the page that signs it (AGR-5).
 */
final class ProfileTest extends PortalTestCase
{
    use CallsMade;

    /** The header the modal's script sends a form with. */
    private const array FROM_MODAL = [RespondToModal::HEADER => '1'];

    /** The record's version tag after a save. */
    private const string SAVED_TAG = '"r5aved00000000000000000000000000a1"';

    /**
     * Sign in a member whose own record the API answers on every read.
     *
     * @param  array<string, mixed>  $fields  Fields of their record in place of the defaults.
     */
    private function signInReadEveryTime(array $fields = []): void
    {
        $this->signInAsMember($fields);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, $fields));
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
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['guardianOf' => [['id' => $child, 'etag' => '"r3b15de30438318ca7c51cbc8681157ca"', 'name' => 'Sample Child']]]));
        $this->api->fallback('GET', '/api/v1/people/'.$child, 200, self::personResponse($child, ['displayName' => 'Sample Child', 'phone' => '+15555550142', ...$fields]));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/agreements', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$child.'/certificationHoldings', 200, A::list([]));

        return $child;
    }

    /**
     * The calls that would write the person: their changes, date of birth, photos and fields.
     *
     * @param  string  $personId  Whose.
     * @return list<array<string, mixed>>
     */
    private function writes(string $personId): array
    {
        $calls = [];
        foreach ([['PATCH', ''], ['PUT', '/dateOfBirth'], ['PUT', '/photo'], ['DELETE', '/photo'], ['PUT', '/privatePhoto'], ['PUT', '/profileFields'], ['PUT', '/legalName']] as [$method, $path]) {
            $calls = [...$calls, ...$this->api->callsTo($method, '/api/v1/people/'.$personId.$path)];
        }

        return $calls;
    }

    public function test_the_profile_is_its_form_under_the_head_with_back_alone_and_its_sections(): void
    {
        $this->signInAsMember();

        $response = $this->get('/portal/profile');

        self::assertPortalPage($response);
        $html = (string) $response->getContent();
        $head = InPlace::part($html, 'profileHead');
        $this->assertStringContainsString('<h1 class="page-title">Profile</h1>', $head);
        $this->assertMatchesRegularExpression('#<nav class="mh-steps mh-record-head__steps" aria-label="Back to Home" data-testid="stepping">.*href="http://localhost/portal".*data-testid="back"#s', $head);
        $this->assertStringNotContainsString('data-testid="previous"', $head);
        $this->assertMatchesRegularExpression('#<button[^>]*form="profileForm"[^>]*data-testid="save"[^>]*>Save</button>#', $head);
        $this->assertStringContainsString('href="http://localhost/portal/profile"', $head);
        $this->assertStringContainsString('data-testid="discard"', $head);
        $response->assertSeeInOrder(['data-testid="sectionLinks"', '#detailsSection', '#emailSection', '#certificationsSection'], false);
        $this->assertStringNotContainsString('#agreementsSection', $head, 'A section with nothing in it has no link.');
        $form = InPlace::part($html, 'profileDetails');
        $this->assertMatchesRegularExpression('#<form id="profileForm" class="mh-record__form" method="post" action="http://localhost/portal/profile" data-mh-target="profileHead profileDetails profileEmail"\s+enctype="multipart/form-data"#', $form);
        $this->assertStringContainsString('name="_method" value="PATCH"', $form);
        $this->assertStringContainsString('name="etag" value="'.e(self::MEMBER_TAG).'"', $form);
        foreach (['value="+15555550100"', 'value="1 Sample Street"', 'value="Sample City"', 'value="Sample Contact"', 'value="Friend"', 'data-testid="photoGroup"'] as $drawn) {
            $this->assertStringContainsString($drawn, $form);
        }
        $this->assertStringNotContainsString('name="email"', $form, 'The address one signs in with is no field of the form.');
        $this->assertSame(1, substr_count($form, '<form'), 'No form stands inside the page\'s form.');
        $response->assertSeeInOrder(['id="profileDetails"', 'id="emailSection"', 'member@example.org', 'id="certificationsSection"'], false);
        $response->assertDontSee('/portal/profile/edit', false)->assertDontSee('data-testid="editDetails"', false)->assertDontSee('data-mh-modal-body', false);
        $response->assertSee('/assets/recordHead.js', false);
        $response->assertDontSee('data-testid="guardians"', false)->assertDontSee('data-testid="children"', false);
        $this->get('/portal/profile/edit')->assertNotFound();
    }

    public function test_save_sends_what_the_details_form_sent_with_the_tag_and_redraws_the_head_the_form_and_the_email(): void
    {
        $this->signInReadEveryTime(['email' => 'other@example.org', 'emailConfirmed' => true]);
        $this->api->respond('PATCH', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId));
        $sent = self::sentAsDrawn((string) $this->get('/portal/profile')->getContent(), 'profileForm');

        $saved = $this->call('PATCH', '/portal/profile', ['phone' => '', 'emergencyContact' => ['name' => 'New Contact', 'phone' => '+15555550111', 'relationship' => '']] + $sent, [], [], InPlace::pressed(ShowProfile::EMAIL, url('/portal/profile')));

        $saved->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/portal/profile');
        $calls = $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId);
        $this->assertCount(1, $calls);
        $this->assertSame([
            'phone' => null,
            'postalAddress' => ['lines' => ['1 Sample Street'], 'city' => 'Sample City', 'region' => 'Sample Region', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'New Contact', 'phone' => '+15555550111'],
            'useGravatar' => false,
        ], $calls[0]['body']);
        $this->assertSame(self::MEMBER_TAG, $calls[0]['headers']['If-Match'] ?? null);
        $this->assertCount(1, $this->writes($this->personId), 'Nothing else is sent: no fields, no photo.');
        $this->drawAfresh();
        $this->signInAsMember(['email' => 'other@example.org', 'emailConfirmed' => true, 'etag' => self::SAVED_TAG]);
        $html = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::EMAIL))->getContent();
        $parts = InPlace::parts($html, ShowProfile::EMAIL);
        $this->assertSame(['profileHead', 'profileDetails', 'profileEmail'], array_keys($parts), 'The section Email is redrawn with the head and the form.');
        $this->assertMatchesRegularExpression('#<form id="profileForm"[^>]*data-mh-target="'.ShowProfile::EMAIL.'"#', $parts['profileDetails'], 'Save redraws the section Email.');
        $this->assertMatchesRegularExpression('#data-mh-target="'.ShowProfile::EMAIL.'"[^>]*data-testid="discard"#', $parts['profileHead'], 'Discard redraws it too.');
        $this->assertMatchesRegularExpression('#data-testid="removeMessageEmail">.*name="etag" value="'.preg_quote(e(self::SAVED_TAG), '#').'"#s', $parts['profileEmail'], 'Remove carries the tag the save answered.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Profile saved</div>', $html);
    }

    public function test_a_form_sent_as_drawn_calls_nothing_and_says_so(): void
    {
        $this->signInReadEveryTime(['legalName' => 'Sample Member Legal']);

        $sent = self::sentAsDrawn((string) $this->get('/portal/profile')->getContent(), 'profileForm');
        $this->patch('/portal/profile', $sent)->assertRedirect('http://localhost/portal/profile');

        $this->assertSame([], $this->writes($this->personId));
        $this->get('/portal/profile')->assertSee('Nothing changed');
    }

    public function test_the_two_names_stand_first_and_only_the_name_that_changed_is_sent(): void
    {
        $this->signInReadEveryTime(['legalName' => 'Sample Member Legal', 'displayName' => 'Sample']);
        $this->api->respond('PATCH', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId));

        $page = $this->get('/portal/profile')->assertOk();
        $this->patch('/portal/profile', ['displayName' => 'Sam'] + self::sentAsDrawn((string) $page->getContent(), 'profileForm'))->assertRedirect('http://localhost/portal/profile');

        $page->assertSeeInOrder(['>Legal name</label>', 'value="Sample Member Legal"', 'As your government ID shows it.', '>Display name</label>', 'value="Sample"', 'What other people see.', '>Phone</label>'], false);
        $this->assertMatchesRegularExpression('#name="legalName"\s+value="Sample Member Legal" autocomplete="name"\s+maxlength="200"\s+required#', (string) $page->getContent());
        $body = $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body'];
        $this->assertSame('Sam', $body['displayName'] ?? null, 'The display name that changed is sent.');
        $this->assertArrayNotHasKey('legalName', $body, 'The legal name typed as it was drawn is not sent.');
    }

    public function test_a_refusal_comes_back_to_the_page_in_the_apis_words_with_what_was_typed_and_the_field_marked(): void
    {
        $this->signInReadEveryTime();
        $this->api->respond('PATCH', '/api/v1/people/'.$this->personId, 400, A::refusal('invalidArgument', 'Some of what was entered needs another look.', ['phone' => 'This is not a phone number.']));
        $sent = self::sentAsDrawn((string) $this->get('/portal/profile')->getContent(), 'profileForm');

        $this->call('PATCH', '/portal/profile', ['phone' => 'not a number'] + $sent, [], [], InPlace::pressed(ShowProfile::DETAILS, url('/portal/profile')))
            ->assertStatus(303)->assertRedirect('http://localhost/portal/profile');

        $html = (string) $this->get('/portal/profile')->getContent();
        $form = InPlace::part($html, 'profileDetails');
        $this->assertMatchesRegularExpression('#<div class="mh-record__refusal" data-testid="detailsRefused">\s*<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="invalidArgument">#', $form);
        $this->assertStringContainsString('Some of what was entered needs another look.', $form);
        $this->assertStringContainsString('This is not a phone number.', $form);
        $this->assertStringContainsString('value="not a number"', $form);
        $this->assertMatchesRegularExpression('/<input type="tel" class="form-control is-invalid" id="details-phone"/', $form);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($html, 'profileHead'), 'The head starts with the changes not saved.');
    }

    public function test_a_locked_legal_name_and_a_date_of_birth_are_not_read_from_what_is_sent_and_a_forged_drawn_name_is_the_apis_to_refuse(): void
    {
        $this->signInReadEveryTime(['legalName' => 'Sample Member Legal', 'legalNameLocked' => true]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/identityChecks', 200, A::list([]));
        $this->api->respond('PATCH', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId));
        $this->api->respond('PATCH', '/api/v1/people/'.$this->personId, 422, A::refusal('legalNameLocked', 'Your legal name was checked against your ID, so only an admin can change it.'));
        $sent = self::sentAsDrawn((string) $this->get('/portal/profile')->getContent(), 'profileForm');
        $tampered = ['phone' => '+15555550111', 'legalName' => 'Someone Else', 'dateOfBirth' => '2000-01-01', 'email' => 'other@example.org'] + $sent;

        $this->patch('/portal/profile', $tampered)->assertRedirect('http://localhost/portal/profile');
        $this->patch('/portal/profile', ['drawn' => ['legalName' => 'Sample Member Legal', 'email' => ''] + $sent['drawn']] + $tampered)->assertRedirect('http://localhost/portal/profile');

        $writes = $this->writes($this->personId);
        $this->assertCount(2, $writes, 'The date of birth is never sent.');
        $this->assertSame(['phone', 'postalAddress', 'emergencyContact', 'useGravatar'], array_keys($writes[0]['body']), 'No legal name, no date of birth and no email for messages goes with the change.');
        $this->assertSame('Someone Else', $writes[1]['body']['legalName'] ?? null, 'A post that forges what was drawn carries the name on, which the API refuses: the frontend reads what was offered from the post.');
        $this->assertSame('other@example.org', $writes[1]['body']['email'] ?? null, 'The email it forges goes on too, as the address for messages the member may set on the section Email.');
        $this->assertArrayNotHasKey('dateOfBirth', $writes[1]['body']);
    }

    public function test_the_details_the_old_member_system_keeps_are_drawn_disabled_and_saving_sends_none_of_them(): void
    {
        $this->signInReadEveryTime(['etag' => '"rff6ea713bbda7e041e3ae24558c29a3a"', 'inChargeElsewhere' => true, 'legalName' => 'Sample Member Legal', 'displayName' => 'Sample', 'signInAddress' => null, 'dateOfBirth' => null, 'under18' => null]);
        $this->api->respond('PATCH', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId));

        $this->api->respond('PATCH', '/api/v1/people/'.$this->personId, 422, A::refusal('inChargeElsewhere', "Your legal name, email and phone are still kept in the old member system, so they can't be changed here yet."));

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();
        $sent = self::sentAsDrawn($html, 'profileForm');
        $tampered = ['displayName' => 'Sam', 'legalName' => 'Other', 'phone' => '+15555550111', 'email' => 'other@example.org'] + $sent;
        $this->patch('/portal/profile', $tampered)->assertRedirect('http://localhost/portal/profile');
        $this->patch('/portal/profile', ['drawn' => ['legalName' => 'Sample Member Legal', 'email' => '', 'phone' => ''] + $sent['drawn']] + $tampered)->assertRedirect('http://localhost/portal/profile');

        $form = InPlace::part($html, 'profileDetails');
        $this->assertStringContainsString("Your legal name, date of birth, email and phone are still kept in the old member system, so they can't be changed here yet.", $form);
        foreach (['legalName', 'email', 'phone'] as $field) {
            $this->assertMatchesRegularExpression('#name="'.$field.'"[^>]*disabled#', $form);
        }
        $this->assertSame(3, substr_count($form, "Kept in the old member system. It can't be changed here yet."), 'Each field the old member system keeps says so.');
        InPlace::assertDisabledIn($form, 'addDateOfBirth', 'Kept in the old member system');
        $body = $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame(['displayName', 'postalAddress', 'emergencyContact', 'useGravatar'], array_keys($body), 'The legal name, the email and the phone are not sent.');
        $forged = $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[1]['body'];
        $this->assertSame(['Other', 'other@example.org', '+15555550111'], [$forged['legalName'] ?? null, $forged['email'] ?? null, $forged['phone'] ?? null], 'A post that forges what was drawn carries them on, which the API refuses while the old member system keeps them.');
    }

    public function test_a_person_with_no_sign_in_changes_their_email_on_the_form_and_has_no_email_section(): void
    {
        $this->signInReadEveryTime(['signInAddress' => null, 'email' => 'messages@example.org']);
        $this->api->respond('PATCH', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId));

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();
        $this->patch('/portal/profile', ['email' => 'new@example.org'] + self::sentAsDrawn($html, 'profileForm'))->assertRedirect('http://localhost/portal/profile');

        $form = InPlace::part($html, 'profileDetails');
        $this->assertStringContainsString('>Email</label>', $form);
        $this->assertStringContainsString('value="messages@example.org"', $form);
        $this->assertStringContainsString('We send your messages here.', $form);
        $this->assertStringNotContainsString('id="emailSection"', $html);
        $this->assertStringContainsString('data-mh-target="'.ShowProfile::DETAILS.'"', $form, 'With no section Email, a press redraws the head and the form alone.');
        $this->assertSame('new@example.org', $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body']['email'] ?? null);
    }

    public function test_the_email_section_shows_the_sign_in_address_and_offers_a_different_address_for_messages(): void
    {
        $this->signInAsMember();

        $section = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileEmail');

        $this->assertMatchesRegularExpression('#<dt class="col-12 col-sm-5">Email</dt>\s*<dd class="col-12 col-sm-7" data-testid="detailsEmail">\s*<span class="text-break">member@example.org</span>#', $section);
        $this->assertStringContainsString('href="http://localhost/portal/security/signInAddress?from=profile" data-testid="changeEmail">Edit</a>', $section);
        $this->assertStringContainsString('You sign in with this address and we send your messages to it.', $section);
        $this->assertStringContainsString('<a href="http://localhost/portal/profile/messageEmail" data-mh-modal="" data-mh-target="profileHead profileDetails profileEmail" data-testid="addMessageEmail">Send messages to a different address</a>', $section);
        $this->assertStringNotContainsString('Email for messages', $section);
    }

    public function test_the_modal_saves_a_separate_address_apart_from_save_and_redraws_the_form_with_the_section(): void
    {
        $this->signInReadEveryTime();
        $this->api->respond('PATCH', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['email' => 'other@example.org', 'emailConfirmed' => false]));

        $page = $this->get('/portal/profile/messageEmail');
        $modal = $this->get('/portal/profile/messageEmail', self::FROM_MODAL);
        $saved = $this->call('PUT', '/portal/profile/messageEmail', ['email' => 'other@example.org', 'etag' => self::MEMBER_TAG], [], [], InPlace::fromModal(url('/portal/profile')));

        self::assertPortalPage($page);
        $page->assertSee('<section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="Send messages to a different address"', false);
        $page->assertSee('You still sign in with member@example.org.')->assertSee('>Email for messages</label>', false)->assertSee('name="email"', false)->assertSee('>Save</button>', false);
        $page->assertSee('name="_method" value="PUT"', false)->assertSee('name="etag" value="'.e(self::MEMBER_TAG).'"', false);
        $this->assertSame(self::bodyOf((string) $page->getContent()), self::bodyOf((string) $modal->getContent()));
        $saved->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/portal/profile');
        $calls = $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId);
        $this->assertSame(['email' => 'other@example.org'], $calls[0]['body']);
        $this->assertSame(self::MEMBER_TAG, $calls[0]['headers']['If-Match'] ?? null);
        $this->drawAfresh();
        $this->signInAsMember(['email' => 'other@example.org', 'emailConfirmed' => false]);
        $html = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::EMAIL))->assertOk()->getContent();
        $this->assertSame(['profileHead', 'profileDetails', 'profileEmail'], array_keys(InPlace::parts($html, ShowProfile::EMAIL)), 'The form, whose tag moved, is drawn again with the section.');
        $section = InPlace::part($html, 'profileEmail');
        $this->assertStringContainsString('data-mh-notice data-testid="done">Email saved</div>', $html);
        $this->assertMatchesRegularExpression('#<dt class="col-12 col-sm-5">Email for messages</dt>\s*<dd class="col-12 col-sm-7 mb-0" data-testid="detailsEmailForMessages">\s*<span class="text-break">other@example.org</span>\s*<span class="badge bg-warning-lt" data-testid="emailNotConfirmed">Not confirmed</span>#', $section);
        $this->assertStringContainsString('We send your messages to member@example.org until you open the link we sent to other@example.org.', $section);
        $this->assertStringContainsString('<a class="btn btn-outline-primary btn-sm" href="http://localhost/portal/profile/messageEmail" data-mh-modal="" data-mh-target="profileHead profileDetails profileEmail" data-testid="changeMessageEmail">Edit</a>', $section);
        $this->assertStringNotContainsString('data-testid="addMessageEmail"', $section);
    }

    public function test_a_confirmed_separate_address_reads_without_the_mark_and_its_form_starts_from_it(): void
    {
        $this->signInReadEveryTime(['email' => 'other@example.org', 'emailConfirmed' => true]);

        $section = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileEmail');
        $form = $this->get('/portal/profile/messageEmail')->assertOk();

        $this->assertStringContainsString('<span class="text-break">other@example.org</span>', $section);
        $this->assertStringNotContainsString('Not confirmed', $section);
        $this->assertStringNotContainsString('until you open the link', $section);
        $this->assertStringContainsString('data-testid="removeMessageEmail"', $section);
        $form->assertSee('value="other@example.org"', false);
    }

    public function test_remove_asks_first_outside_the_form_and_redraws_the_form_with_the_section(): void
    {
        $this->signInAsMember(['email' => 'other@example.org', 'emailConfirmed' => true]);
        $this->api->respond('PATCH', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId));

        $html = (string) $this->get('/portal/profile')->assertOk()->getContent();
        $this->call('DELETE', '/portal/profile/messageEmail', ['etag' => self::MEMBER_TAG], [], [], InPlace::pressed(ShowProfile::EMAIL, url('/portal/profile')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/portal/profile');

        $section = InPlace::part($html, 'profileEmail');
        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="removeMessageEmail" data-mh-confirm-action="" data-testid="removeMessageEmail">\s*<summary class="btn btn-outline-danger btn-sm">Remove</summary>.*Remove other@example\.org\?.*<form class="mh-modal__form" method="post" action="http://localhost/portal/profile/messageEmail" data-mh-target="profileHead profileDetails profileEmail">#s', $section, 'Remove asks first, in its box.');
        $this->assertStringNotContainsString('removeMessageEmail', InPlace::part($html, 'profileDetails'), 'It stands outside the page\'s form.');
        $this->assertSame(['email' => null], $this->api->callsTo('PATCH', '/api/v1/people/'.$this->personId)[0]['body']);
        $this->drawAfresh();
        $this->signInAsMember();
        $after = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::EMAIL))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="done"', $after);
        $this->assertStringContainsString('data-testid="addMessageEmail"', InPlace::part($after, 'profileEmail'));
    }

    public function test_while_the_old_member_system_keeps_the_details_the_separate_address_controls_are_drawn_disabled(): void
    {
        $this->signInAsMember(['inChargeElsewhere' => true, 'email' => 'imported@example.org', 'emailConfirmed' => true]);
        $withSeparate = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileEmail');
        $this->drawAfresh();
        $this->signInAsMember(['inChargeElsewhere' => true]);
        $withNone = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileEmail');

        $this->assertStringContainsString('<span class="text-break">imported@example.org</span>', $withSeparate);
        InPlace::assertDisabledIn($withSeparate, 'changeMessageEmail', 'Kept in the old member system');
        InPlace::assertDisabledIn($withSeparate, 'removeMessageEmail', 'Kept in the old member system');
        InPlace::assertDisabledIn($withNone, 'addMessageEmail', 'Kept in the old member system');
        $this->assertStringContainsString('data-testid="changeEmail">Edit</a>', $withNone);
    }

    public function test_a_date_of_birth_on_record_is_the_day_that_only_an_admin_corrects(): void
    {
        $this->signInAsMember(['dateOfBirth' => '1990-04-02']);

        $form = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileDetails');

        $this->assertMatchesRegularExpression('#data-testid="detailsDateOfBirth">\s*<div class="form-label">Date of birth</div>\s*<div>2 Apr 1990</div>\s*<div class="form-hint">Only an admin can correct it.</div>#', $form);
        $this->assertStringNotContainsString('data-testid="addDateOfBirth"', $form);
        $this->assertStringNotContainsString('name="dateOfBirth"', $form);
    }

    public function test_with_none_on_record_add_opens_its_own_form_whose_save_redraws_the_form(): void
    {
        $this->signInReadEveryTime(['dateOfBirth' => null, 'under18' => null]);
        $this->api->respond('PUT', '/api/v1/people/'.$this->personId.'/dateOfBirth', 200, self::personResponse($this->personId, ['dateOfBirth' => '1990-04-02']));

        $form = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileDetails');
        $page = $this->get('/portal/profile/dateOfBirth');
        $saved = $this->call('PUT', '/portal/profile/dateOfBirth', ['dateOfBirth' => '1990-04-02', 'etag' => self::MEMBER_TAG], [], [], InPlace::fromModal(url('/portal/profile')));

        $this->assertMatchesRegularExpression('#<span>None</span>\s*<a class="btn btn-outline-primary btn-sm" href="http://localhost/portal/profile/dateOfBirth" data-mh-modal="" aria-label="Add your date of birth" data-mh-target="profileHead profileDetails profileEmail" data-testid="addDateOfBirth">Add</a>#', $form);
        self::assertPortalPage($page);
        $page->assertSee('<section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="Add your date of birth"', false);
        $page->assertSee('Check it before you save. You can&#039;t change it later. Only an admin can correct it.', false);
        $saved->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/portal/profile');
        $calls = $this->api->callsTo('PUT', '/api/v1/people/'.$this->personId.'/dateOfBirth');
        $this->assertSame(['dateOfBirth' => '1990-04-02'], $calls[0]['body']);
        $this->assertSame(self::MEMBER_TAG, $calls[0]['headers']['If-Match'] ?? null);
        $this->drawAfresh();
        $this->signInAsMember(['dateOfBirth' => '1990-04-02']);
        $html = (string) $this->get('/portal/profile', InPlace::read(ShowProfile::DETAILS))->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-notice data-testid="done">Date of birth saved</div>', $html);
        $this->assertStringContainsString('2 Apr 1990', InPlace::part($html, 'profileDetails'));
    }

    public function test_a_refusal_of_the_date_of_birth_is_drawn_in_its_form_with_the_field_marked(): void
    {
        $this->signInReadEveryTime(['dateOfBirth' => null, 'under18' => null]);
        $this->api->respond('PUT', '/api/v1/people/'.$this->personId.'/dateOfBirth', 409, A::refusal('dateOfBirthConflict', 'That date of birth doesn\'t match the age on your record. Ask an admin to add your date of birth.', ['dateOfBirth' => 'Not the age on your record.']));

        $this->from('/portal/profile')->put('/portal/profile/dateOfBirth', ['dateOfBirth' => '2015-04-02', 'etag' => self::MEMBER_TAG], self::FROM_MODAL)
            ->assertStatus(303)->assertRedirect('http://localhost/portal/profile/dateOfBirth');
        $body = self::bodyOf((string) $this->get('/portal/profile/dateOfBirth', self::FROM_MODAL)->getContent());

        $this->assertStringContainsString('data-code="dateOfBirthConflict"', $body);
        $this->assertStringContainsString('Not the age on your record.', $body);
        $this->assertStringContainsString('value="2015-04-02"', $body);
    }

    public function test_the_date_of_birth_form_leads_back_to_the_profile_where_a_date_is_on_record_or_the_old_member_system_keeps_it(): void
    {
        $this->signInReadEveryTime();
        $this->get('/portal/profile/dateOfBirth')->assertRedirect('http://localhost/portal/profile');
        $this->drawAfresh();
        $this->signInReadEveryTime(['dateOfBirth' => null, 'under18' => null, 'inChargeElsewhere' => true]);
        $this->get('/portal/profile/dateOfBirth')->assertRedirect('http://localhost/portal/profile');
    }

    public function test_no_emergency_contact_says_so_above_its_empty_fields(): void
    {
        $this->signInAsMember(['emergencyContact' => null]);

        $form = InPlace::part((string) $this->get('/portal/profile')->assertOk()->getContent(), 'profileDetails');

        $this->assertMatchesRegularExpression('#data-testid="noEmergencyContact">You have no emergency contact on record.</p>.*name="emergencyContact\[name\]"\s+value=""#s', $form);
    }

    public function test_a_child_sees_their_guardians_with_how_to_reach_each(): void
    {
        $this->signInAsMember(['guardians' => [['id' => A::id('guardian'), 'etag' => '"r9ea67d05453ac1f268bdb83bb8f6a987"', 'name' => 'Sample Guardian', 'email' => 'guardian@example.org', 'phone' => '+15555550123']]]);

        $response = $this->get('/portal/profile');

        $response->assertOk()->assertSee('data-testid="guardians"', false)->assertSee('Sample Guardian')->assertSee('href="#guardiansSection"', false);
        $response->assertSee('href="mailto:guardian@example.org"', false)->assertSee('href="tel:+15555550123"', false);
    }

    public function test_a_guardian_sees_their_children_each_linked_to_their_page(): void
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'etag' => '"r3b15de30438318ca7c51cbc8681157ca"', 'name' => 'Sample Child']]]);

        $this->get('/portal/profile')->assertOk()->assertSee('data-testid="children"', false)->assertSee('href="#childrenSection"', false)
            ->assertSee('href="http://localhost/portal/profile/children/'.$child.'"', false)->assertSee('Sample Child');
    }

    public function test_a_childs_page_is_their_form_under_the_head_with_back_to_the_profile(): void
    {
        $child = $this->signInAsGuardian();

        $page = $this->get('/portal/profile/children/'.$child);

        self::assertPortalPage($page);
        $html = (string) $page->getContent();
        $head = InPlace::part($html, 'childHead');
        $this->assertStringContainsString('<h1 class="page-title">Sample Child</h1>', $head);
        $this->assertMatchesRegularExpression('#aria-label="Back to your profile" data-testid="stepping">.*href="http://localhost/portal/profile".*data-testid="back"#s', $head);
        $this->assertMatchesRegularExpression('#<button[^>]*form="childForm"[^>]*data-testid="save"[^>]*>Save</button>#', $head);
        $page->assertSeeInOrder(['data-testid="sectionLinks"', '#detailsSection', '#registrationsSection'], false);
        $form = InPlace::part($html, 'childDetails');
        $this->assertMatchesRegularExpression('#<form id="childForm" class="mh-record__form" method="post" action="http://localhost/portal/profile/children/'.$child.'" data-mh-target="childHead childDetails"\s+data-testid="childDetailsForm">#', $form);
        foreach (['value="+15555550142"', 'name="email"', 'We send their messages here.', 'Their relationship to your child'] as $drawn) {
            $this->assertStringContainsString($drawn, $form);
        }
        foreach (['detailsDateOfBirth', 'photoGroup', 'moreGroup', 'useGravatar'] as $absent) {
            $this->assertStringNotContainsString($absent, $form, 'A child\'s form offers no '.$absent.'.');
        }
        $page->assertSee('href="http://localhost/portal/profile/children/'.$child.'/registrations"', false);
        $this->get('/portal/profile/children/'.$child.'/edit')->assertNotFound();
    }

    public function test_a_guardian_saves_their_childs_details_with_the_tag_and_nothing_where_nothing_changed(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->respond('PATCH', '/api/v1/people/'.$child, 200, self::personResponse($child, ['displayName' => 'Sample Child']));
        $sent = self::sentAsDrawn((string) $this->get('/portal/profile/children/'.$child)->getContent(), 'childForm');

        $this->patch('/portal/profile/children/'.$child, $sent)->assertRedirect('http://localhost/portal/profile/children/'.$child);
        $this->assertSame([], $this->writes($child), 'A form sent as drawn calls nothing.');
        $this->call('PATCH', '/portal/profile/children/'.$child, ['email' => '', 'phone' => '+15555550143'] + $sent, [], [], InPlace::pressed(ShowChild::DETAILS, url('/portal/profile/children/'.$child)))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url('/portal/profile/children/'.$child));

        $calls = $this->api->callsTo('PATCH', '/api/v1/people/'.$child);
        $this->assertCount(1, $calls);
        $this->assertSame(['email' => null, 'phone' => '+15555550143', 'postalAddress' => ['lines' => ['1 Sample Street'], 'city' => 'Sample City', 'region' => 'Sample Region', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'Sample Contact', 'phone' => '+15555550199', 'relationship' => 'Friend']], $calls[0]['body']);
        $this->assertSame(self::MEMBER_TAG, $calls[0]['headers']['If-Match'] ?? null);
        $html = (string) $this->get('/portal/profile/children/'.$child, InPlace::read(ShowChild::DETAILS))->getContent();
        $this->assertSame(['childHead', 'childDetails'], array_keys(InPlace::parts($html, ShowChild::DETAILS)));
        $this->assertStringContainsString('Profile saved', $html);
    }

    public function test_a_childs_page_never_reads_what_it_does_not_offer_from_what_is_sent(): void
    {
        $child = $this->signInAsGuardian(['legalName' => 'Sample Child Legal', 'legalNameLocked' => true]);
        $this->api->respond('PATCH', '/api/v1/people/'.$child, 200, self::personResponse($child));
        $html = (string) $this->get('/portal/profile/children/'.$child)->getContent();

        $this->call('PATCH', '/portal/profile/children/'.$child, ['phone' => '+15555550143', 'legalName' => 'Someone Else', 'dateOfBirth' => '2000-01-01', 'useGravatar' => '1', 'drawn' => [...self::sentAsDrawn($html, 'childForm')['drawn'], 'useGravatar' => ''],
            'values' => ['pronouns' => ['type' => 'text', 'value' => 'they']], 'removePhoto' => '1'] + self::sentAsDrawn($html, 'childForm'), [], ['photo' => UploadedFile::fake()->createWithContent('me.png', 'a picture'), 'privatePhoto' => UploadedFile::fake()->createWithContent('me.png', 'a picture')])
            ->assertRedirect('http://localhost/portal/profile/children/'.$child);

        $this->assertMatchesRegularExpression('#name="legalName"\s+value="Sample Child Legal"[^>]*disabled#', InPlace::part($html, 'childDetails'));
        $writes = $this->writes($child);
        $this->assertCount(1, $writes, 'No photo, field or date of birth is sent.');
        $this->assertSame(['email', 'phone', 'postalAddress', 'emergencyContact'], array_keys($writes[0]['body']), 'No legal name and no Use my Gravatar goes with the change.');
    }

    public function test_a_refused_change_of_a_childs_details_comes_back_to_their_page_with_what_was_typed(): void
    {
        $child = $this->signInAsGuardian();
        $this->api->respond('PATCH', '/api/v1/people/'.$child, 400, A::refusal('invalidArgument', 'Some of what was entered needs another look.', ['phone' => 'This is not a phone number.']));
        $sent = self::sentAsDrawn((string) $this->get('/portal/profile/children/'.$child)->getContent(), 'childForm');

        $this->patch('/portal/profile/children/'.$child, ['phone' => 'nine'] + $sent)->assertStatus(303)->assertRedirect('http://localhost/portal/profile/children/'.$child);

        $form = InPlace::part((string) $this->get('/portal/profile/children/'.$child)->getContent(), 'childDetails');
        $this->assertStringContainsString('This is not a phone number.', $form);
        $this->assertStringContainsString('value="nine"', $form);
    }

    public function test_a_childs_details_the_old_member_system_keeps_are_drawn_disabled_and_the_rest_open(): void
    {
        $child = $this->signInAsGuardian(['inChargeElsewhere' => true]);

        $form = InPlace::part((string) $this->get('/portal/profile/children/'.$child)->assertOk()->getContent(), 'childDetails');

        $this->assertStringContainsString("Their legal name, email and phone are still kept in the old member system, so they can't be changed here yet.", $form);
        $this->assertMatchesRegularExpression('#name="phone"\s+value="\+15555550142"[^>]*disabled#', $form);
        $this->assertSame(3, substr_count($form, "Kept in the old member system. It can't be changed here yet."));
        $this->assertMatchesRegularExpression('#name="emergencyContact\[name\]"(?![^>]*disabled)#', $form);
    }

    public function test_a_person_who_is_not_ones_child_is_refused_and_the_api_is_not_asked(): void
    {
        $other = A::id('other');
        $this->signInAsMember(['guardianOf' => [['id' => A::id('child'), 'etag' => '"r233ef573387d6bf414b68fa3c60bd2d0"', 'name' => 'Sample Child']]]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['guardianOf' => [['id' => A::id('child'), 'etag' => '"r233ef573387d6bf414b68fa3c60bd2d0"', 'name' => 'Sample Child']]]));

        $page = $this->get('/portal/profile/children/'.$other);
        $change = $this->patch('/portal/profile/children/'.$other, ['phone' => '+15555550143', 'etag' => self::MEMBER_TAG]);

        self::assertPortalPage($page, 403);
        $page->assertSee(PortalRefusals::NOT_REACHED);
        $change->assertForbidden();
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$other));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/people/'.$other));
    }

    public function test_a_childs_record_the_api_refuses_is_shown_in_its_words(): void
    {
        $child = A::id('child');
        $this->signInAsMember(['guardianOf' => [['id' => $child, 'etag' => '"r3b15de30438318ca7c51cbc8681157ca"', 'name' => 'Sample Child']]]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['guardianOf' => [['id' => $child, 'etag' => '"r3b15de30438318ca7c51cbc8681157ca"', 'name' => 'Sample Child']]]));
        $this->api->fallback('GET', '/api/v1/people/'.$child, 404, A::refusal('notFound', 'There is no such person.'));

        $page = $this->get('/portal/profile/children/'.$child);

        self::assertPortalPage($page, 404);
        $page->assertSee('There is no such person.');
    }

    public function test_a_refused_own_record_is_the_apis_refusal_page(): void
    {
        $this->signInHolding([]);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId, 403, A::refusal('scopeExcludes', 'This sign-in cannot read your profile.'));

        $page = $this->get('/portal/profile');

        self::assertPortalPage($page, 403);
        $page->assertSee('This sign-in cannot read your profile.');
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

    public function test_each_agreement_has_one_line_signed_with_the_day_or_not_signed_with_the_page_that_signs_it(): void
    {
        $this->signInReadEveryTime(self::agreementsIncluded([$this->agreementLine('liabilityWaiverxxxxxxx', 'Liability waiver', true), $this->agreementLine('toolRulesxxxxxxxxxxxxx', 'Tool rules', false)]));

        $this->get('/portal/profile')->assertOk()
            ->assertSeeInOrder(['Agreements', 'Liability waiver:', 'signed on 15 Jan 2030', 'Tool rules:', 'not signed.', 'href="/portal/agreements/toolRulesxxxxxxxxxxxxx/versions/2" data-mh-modal data-mh-target="profileAgreements">Sign it</a>'], false);
    }

    public function test_an_agreement_no_longer_asked_of_the_person_reads_the_day_it_was_signed_and_offers_nothing_to_sign(): void
    {
        $signed = $this->agreementLine('liabilityWaiverxxxxxxx', 'Liability waiver', true);
        $this->signInReadEveryTime(self::agreementsIncluded([[...$signed, 'asked' => false, 'current' => false, 'signAgainBy' => '2030-02-01', 'signatures' => [[...$signed['signatures'][0], 'counts' => false]]]]));

        $page = $this->get('/portal/profile')->assertOk();
        $page->assertSeeInOrder(['Liability waiver:', 'signed on 15 Jan 2030', 'View version 2, signed on 15 Jan 2030'], false);
        $html = (string) $page->getContent();
        $this->assertStringNotContainsString('/portal/agreements/liabilityWaiverxxxxxxx/versions/2"', $html, 'No Sign is offered.');
        $this->assertStringNotContainsString('not signed.', $html);
        $this->assertStringNotContainsString('Sign again by', $html);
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
        $line['signatures'][0] = [...$line['signatures'][0], 'place' => 'checkInTablet', 'credentialType' => 'sessionPass'];
        $this->signInReadEveryTime(self::agreementsIncluded([$line]));

        $this->get('/portal/profile')->assertOk()
            ->assertSee('href="/portal/profile/agreements/'.A::id('signature').'" data-testid="signedAgreementLink">View version 2, signed on 15 Jan 2030</a>', false)
            ->assertDontSee('tablet')->assertDontSee('session pass');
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

    public function test_the_profile_reads_the_record_with_its_agreements_certifications_and_id_checks_and_never_calls_their_lists(): void
    {
        $this->signInReadEveryTime(self::agreementsIncluded([$this->agreementLine('liabilityWaiverxxxxxxx', 'Liability waiver', true)]));

        $this->get('/portal/profile')->assertOk()->assertSee('Liability waiver:');
        $this->assertSame([
            'GET /api/v1/tokens/current include',
            'GET /api/v1/people/signedInxxxxxxxxxxxxxx include',
            'GET /api/v1/organization',
            'GET /api/v1/people/signedInxxxxxxxxxxxxxx/recoveryCases limit,status',
            'GET /api/v1/profileFields limit',
        ], $this->callsMade(), 'The agreements, the certifications and the ID checks come with the record.');

        $this->assertSame([['include' => 'agreements,identityChecks,affiliations,certificationHoldings']], array_column($this->api->callsTo('GET', '/api/v1/people/'.$this->personId), 'query'));
        foreach (['agreements', 'identityChecks', 'certificationHoldings'] as $list) {
            $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/'.$list), "The {$list} come with the record.");
        }
    }

    public function test_the_profile_says_each_held_until_when_and_each_ended_one_and_nothing_of_who_or_why(): void
    {
        $held = static fn (string $id, string $expiresOn, bool $holds, ?string $endedAt): array => [
            'id' => A::id($id), 'etag' => '"r2829bdf15c43f83d237ba36e9d60c846"', 'personId' => A::id('signedIn'), 'affiliationType' => ['id' => A::id('student'), 'etag' => '"r2829bdf15c43f83d237ba36e9d60c846"', 'name' => 'Student'],
            'expiresOn' => $expiresOn, 'holds' => $holds, 'recordedAt' => A::MOMENT, 'endedAt' => $endedAt,
        ];
        $this->signInReadEveryTime(['included' => ['affiliations' => A::list([$held('held', '2099-06-14', true, null), $held('ended', '2099-03-01', false, '2030-01-15T12:00:00Z')])], 'includable' => ['affiliations'], 'includeWaiting' => []]);

        $page = $this->get('/portal/profile')->assertOk();

        $page->assertSee('Student, until 14 Jun 2099')->assertSee('Student, ended <time datetime="2030-01-15T12:00:00Z" title="15 Jan 2030, 12:00 UTC">15 Jan 2030</time>', false)->assertDontSee('Recorded by');
    }

    public function test_the_profile_says_when_none_is_held(): void
    {
        $this->signInReadEveryTime(['included' => ['affiliations' => A::list([])], 'includable' => ['affiliations'], 'includeWaiting' => []]);

        $this->get('/portal/profile')->assertOk()->assertSee('You hold no affiliations.');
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

        return ['etag' => '"rd1aaf62cd7f92656eaa84b0bccf48b69"', 'personId' => $this->personId, 'documentId' => $key, 'title' => $name, 'currentVersionNumber' => 2, 'asked' => true, 'current' => $current, 'stillToSign' => $current ? [] : ['person'], 'signers' => ['person'], 'signAgainBy' => null, 'signatures' => $current ? [$signature] : []];
    }
}
