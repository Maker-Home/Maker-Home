<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\IdempotencyKeys;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The list of the organization's own profile fields and New profile field (docs/design.md MEM-13, D317): the
 * list, a table that stacks on a phone, with an empty state that says what to do, each field's name leading to
 * its page; New profile field, a page that is its form under the record head, sent to its own address with its
 * idempotency key and leading to the new field's page; the API's refusals in its words with what was typed; and
 * New drawn disabled for a person who does not make fields, though the list is public. A field's own page is
 * {@see ProfileFieldPageTest}.
 */
final class ProfileFieldsScreensTest extends AdminScreenTestCase
{
    /** The fields' path at the API. */
    private const string FIELDS = '/api/v1/profileFields';

    /** The list's address on the frontend. */
    private const string LIST = 'http://localhost/admin/profileFields';

    /** An idempotency key as a form's page draws one. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** A version tag as the list draws one. */
    private const string ETAG = '"r0a0b0c0d0e0f00112233445566778899"';

    /**
     * A field as the API answers it.
     *
     * @param  string  $key  Its key.
     * @param  string  $name  Its name.
     * @param  string  $visibility  Who sees a person's value.
     * @param  bool  $inWebsiteDirectory  Whether a member may show it in the website directory.
     * @param  string  $type  Its type.
     * @param  ?list<string>  $choices  Its choices, for a choice type.
     * @param  ?int  $valueCount  How many people have a value, as a person who manages the fields is told.
     * @return array<string, mixed>
     */
    private static function field(string $key, string $name, string $visibility = 'profile', bool $inWebsiteDirectory = false, string $type = 'text', ?array $choices = null, ?int $valueCount = 0): array
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');

        return ['key' => $key, 'etag' => self::ETAG, 'name' => $name, 'type' => $type, 'choices' => $choices, 'visibility' => $visibility, 'inWebsiteDirectory' => $inWebsiteDirectory, 'valueCount' => $valueCount, 'createdAt' => $now, 'updatedAt' => $now];
    }

    /**
     * A person who manages the fields.
     */
    private function signInManagingFields(): void
    {
        $this->signInHolding([PermissionKey::MembersProfileFieldCreate->value, PermissionKey::MembersProfileFieldDelete->value, PermissionKey::MembersProfileFieldEdit->value]);
    }

    public function test_the_fields_are_a_table_with_who_sees_them_and_the_website_directory(): void
    {
        $this->signInManagingFields();
        $this->api->answer('GET', self::FIELDS, 200, A::list([
            self::field('skills', 'Skills', 'name', true, 'multipleChoice', ['Welding', 'Sewing'], 3),
            self::field('tShirtSize', 'T-shirt size', 'profile', false, 'choice', ['S', 'M', 'L'], 1),
            self::field('notes', 'Admin notes', 'admin', false, 'text', null, 0),
        ], 'fieldsNext'));

        $page = $this->get('/admin/profileFields');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Profile fields', 'Ops Settings');
        $page->assertSee('Fields your organization adds to a person&#039;s profile. A member fills in their own on their profile, and an admin on the person&#039;s page.', false);
        $page->assertSee('Fields in use')->assertSeeInOrder(['Name', 'Key', 'Type', 'Visible to', 'Website directory', 'Values'])->assertDontSee('>Actions<', false);
        $page->assertSeeInOrder(['Skills', 'skills', '>Multiple choice<', 'Everyone who sees the person&#039;s name', 'Members can show it', '>3<'], false);
        $page->assertSeeInOrder(['T-shirt size', 'tShirtSize', '>Single choice<', 'The person, and admins who see contact details', 'Not shown', '>1<'], false);
        $page->assertSeeInOrder(['Admin notes', 'notes', '>Text<', 'Admins only', 'Not shown', '>0<'], false);
        $page->assertSee('href="'.self::LIST.'/new" data-testid="newProfileField">New field</a>', false);
        $page->assertSee('<a href="'.self::LIST.'/tShirtSize?from=%2Fadmin%2FprofileFields">T-shirt size</a>', false);
        $page->assertDontSee('data-testid="editProfileField"', false)->assertDontSee('data-testid="retireProfileField"', false);
        $page->assertSee('href="'.self::LIST.'?cursor=fieldsNext"', false);
    }

    public function test_an_empty_list_tells_a_person_to_add_the_first_field(): void
    {
        $this->signInManagingFields();
        $this->api->answer('GET', self::FIELDS, 200, A::list([]));

        $page = $this->get('/admin/profileFields');

        $page->assertSee('data-testid="noProfileFields"', false)->assertSee('No profile fields yet. Add the first one, and people can fill it in on their profile.');
        $page->assertSee('data-testid="newProfileFieldEmpty">New field</a>', false)->assertDontSee('<table', false);
    }

    public function test_a_person_who_does_not_manage_fields_reads_the_list_with_new_disabled_and_new_profile_field_disabled_with_the_kits_words(): void
    {
        $this->signInHolding([PermissionKey::MembersPersonView->value, PermissionKey::MembersPersonPhotoView->value, PermissionKey::MembersPrivatePhotoView->value]);
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills')]));

        $page = $this->get('/admin/profileFields');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Profile fields');
        $page->assertSee('<td data-label="Name"><a href="'.self::LIST.'/skills?from=%2Fadmin%2FprofileFields">Skills</a></td>', false);
        self::assertControlDisabled($page, 'newProfileField');
        $new = (string) $this->get('/admin/profileFields/new')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="You do not have permission for this\\." data-testid="save">Create/', $new);
        $this->assertMatchesRegularExpression('#<fieldset\s+disabled class="mh-record__fields">#', $new);
        foreach ([[self::field('skills', 'Skills')], []] as $fields) {
            $this->assertControlsDisabledNotLeftOut('/admin/profileFields', [PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView], function () use ($fields): void {
                $this->api->answer('GET', self::FIELDS, 200, A::list($fields));
            });
        }
    }

    public function test_new_profile_field_is_a_page_under_the_record_head_whose_key_follows_the_name_and_whose_tick_is_off_for_admins_only(): void
    {
        $this->signInManagingFields();

        $page = $this->get('/admin/profileFields/new');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSee('<h1', false)->assertSee('New profile field')->assertDontSee('data-mh-modal-body', false);
        $this->assertMatchesRegularExpression('#data-testid="save"[^>]*>Create</button>#', $html);
        $this->assertMatchesRegularExpression('#<form id="profileFieldNewForm" class="mh-record__form" method="post" action="'.preg_quote(self::LIST, '#').'/new" data-mh-page#', $html);
        $page->assertSee('href="'.self::LIST.'"', false)->assertDontSee('data-testid="recordMore"', false);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="[0-9a-f]{32}">#', $html);
        $this->assertMatchesRegularExpression('#name="key"[^>]*maxlength="40"[^>]*data-mh-key-from="name"#', $html);
        $page->assertSee('Names the field in the API. A lower-case letter, then letters and digits. It can&#039;t be changed later.', false);
        $page->assertSeeInOrder(['Everyone who sees the person&#039;s name', 'The person, and admins who see contact details', 'Admins only'], false);
        $this->assertDoesNotMatchRegularExpression('#name="visibility"[^>]*checked#', $html, 'No one is chosen at first.');
        $page->assertSee('data-mh-enabled-when="visibility:name profile"', false)->assertSee('Members can show this in the website directory');
        $page->assertSee('A field only admins see is never shown in the website directory.');
        $page->assertSee('/assets/formFits.js?v=', false);
    }

    public function test_a_new_field_is_sent_with_its_key_and_leads_to_its_page(): void
    {
        $this->signInManagingFields();
        $this->api->answer('POST', self::FIELDS, 201, self::field('hamRadioCallSign', 'Ham radio call sign', 'name', true));

        $this->from(self::LIST.'/new')->post('/admin/profileFields/new', ['name' => 'Ham radio call sign', 'key' => 'hamRadioCallSign', 'type' => 'text', 'choices' => "Kept back\n", 'visibility' => 'name', 'inWebsiteDirectory' => '1', IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect(self::LIST.'/hamRadioCallSign')->assertSessionHas(AdminFeedback::DONE, 'Created Ham radio call sign.');

        $sent = $this->api->callsTo('POST', self::FIELDS);
        $this->assertCount(1, $sent);
        $this->assertSame(['key' => 'hamRadioCallSign', 'name' => 'Ham radio call sign', 'type' => 'text', 'visibility' => 'name', 'inWebsiteDirectory' => true], $sent[0]['body'], 'A text field is sent with no choices.');
        $this->assertSame(self::KEY, $sent[0]['headers']['Idempotency-Key']);
    }

    public function test_a_refusal_is_drawn_on_its_field_in_the_apis_words_with_what_was_typed(): void
    {
        $this->signInManagingFields();
        $this->api->answer('POST', self::FIELDS, 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['key' => 'That key is taken. Choose another.']));

        $this->from(self::LIST.'/new')->post('/admin/profileFields/new', ['name' => 'Skills', 'key' => 'skills', 'type' => 'text', 'visibility' => 'profile', IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect(self::LIST.'/new');
        $again = $this->get('/admin/profileFields/new');

        $again->assertSee('That key is taken. Choose another.')->assertSee('value="skills"', false);
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="profileField-key"/', (string) $again->getContent());
        $this->assertMatchesRegularExpression('#value="profile" required checked#', (string) $again->getContent());
    }

    public function test_the_key_new_is_refused_by_the_server_on_the_key_field_with_what_was_typed(): void
    {
        $this->signInManagingFields();
        $words = 'You can\'t use new as a key. Choose another key.';
        $this->api->answer('POST', self::FIELDS, 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['key' => $words]));

        $this->from(self::LIST.'/new')->post('/admin/profileFields/new', ['name' => 'New members', 'key' => 'new', 'type' => 'text', 'visibility' => 'profile', IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect(self::LIST.'/new');
        $again = (string) $this->get('/admin/profileFields/new')->getContent();

        $this->assertSame(['key' => 'new', 'name' => 'New members', 'type' => 'text', 'visibility' => 'profile', 'inWebsiteDirectory' => false], $this->api->callsTo('POST', self::FIELDS)[0]['body'], 'The frontend sends the key and leaves the refusal to the server.');
        $this->assertStringContainsString('<div class="invalid-feedback" id="profileField-key-error">'.e($words).'</div>', $again);
        $this->assertMatchesRegularExpression('#name="key"[^>]*value="new"|value="new"[^>]*name="key"#', $again);
        $this->assertMatchesRegularExpression('#name="name"[^>]*value="New members"|value="New members"[^>]*name="name"#s', $again);
    }

    public function test_a_new_field_with_no_choice_of_who_sees_it_is_refused_on_that_choice_and_not_sent(): void
    {
        $this->signInManagingFields();

        $this->from(self::LIST.'/new')->post('/admin/profileFields/new', ['name' => 'Skills', 'key' => 'skills', 'type' => 'text', IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect(self::LIST.'/new');
        $again = $this->get('/admin/profileFields/new');

        $again->assertSee('<div class="invalid-feedback d-block" id="profileField-visibility-error">Choose who sees the field.</div>', false);
        $this->assertCount(0, $this->api->callsTo('POST', self::FIELDS));
    }

    public function test_new_field_offers_the_six_types_text_first_and_choices_only_for_a_choice_type(): void
    {
        $this->signInManagingFields();

        $html = (string) $this->get('/admin/profileFields/new')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#name="type"\s+data-testid="profileFieldType"[^>]*>\s*<option value="text"\s*selected>Text</option>\s*<option value="number"\s*>Number</option>\s*<option value="date"\s*>Date</option>\s*<option value="boolean"\s*>Yes or no</option>\s*<option value="choice"\s*>Single choice</option>\s*<option value="multipleChoice"\s*>Multiple choice</option>#', $html);
        $this->assertStringContainsString('The type can&#039;t be changed later.', $html);
        $this->assertStringContainsString('data-testid="profileFieldChoices"  data-mh-shown-when="type:choice multipleChoice"', $html);
        $this->assertStringContainsString('One per line, in the order people see them.', $html);
        $this->assertLessThan(strpos($html, 'name="type"'), strpos($html, 'name="key"'), 'Type comes after Key.');
    }

    public function test_a_new_choice_field_sends_its_choices_trimmed_with_empty_lines_dropped(): void
    {
        $this->signInManagingFields();
        $this->api->answer('POST', self::FIELDS, 201, self::field('tShirtSize', 'T-shirt size', 'profile', false, 'choice', ['S', 'M', 'L']));

        $this->from(self::LIST.'/new')->post('/admin/profileFields/new', ['name' => 'T-shirt size', 'key' => 'tShirtSize', 'type' => 'choice', 'choices' => " S \r\n\r\nM\nL\n", 'visibility' => 'profile', IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect(self::LIST.'/tShirtSize')->assertSessionHas(AdminFeedback::DONE, 'Created T-shirt size.');

        $this->assertSame(['key' => 'tShirtSize', 'name' => 'T-shirt size', 'type' => 'choice', 'visibility' => 'profile', 'choices' => ['S', 'M', 'L'], 'inWebsiteDirectory' => false], $this->api->callsTo('POST', self::FIELDS)[0]['body']);
    }

    public function test_a_refusal_of_one_choice_is_drawn_on_choices_with_what_was_typed(): void
    {
        $this->signInManagingFields();
        $this->api->answer('POST', self::FIELDS, 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['choices.1' => 'Write each choice once.']));

        $this->from(self::LIST.'/new')->post('/admin/profileFields/new', ['name' => 'Size', 'key' => 'size', 'type' => 'multipleChoice', 'choices' => "S\nS", 'visibility' => 'profile', IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect(self::LIST.'/new');
        $html = (string) $this->get('/admin/profileFields/new')->getContent();

        $this->assertMatchesRegularExpression('#<textarea class="form-control is-invalid" id="profileField-choices" name="choices"[^>]*>S\nS</textarea>#', $html);
        $this->assertStringContainsString('<div class="invalid-feedback" id="profileField-choices-error">Write each choice once.</div>', $html);
        $this->assertMatchesRegularExpression('#<option value="multipleChoice"\s*selected>#', $html);
    }
}
