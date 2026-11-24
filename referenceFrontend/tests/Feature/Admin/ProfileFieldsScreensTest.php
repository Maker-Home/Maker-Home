<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Support\Admin\IdempotencyKeys;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin screens for the organization's own profile fields (docs/design.md MEM-13): the list, a table
 * that stacks on a phone, with an empty state that says what to do; New field and Edit, each a form's own
 * page that the list opens in a modal; Delete behind the "are you sure" box, saying how many values went
 * with the field; the API's refusals in its words; and what changes a field drawn disabled for a person who
 * does not manage them, though the list is public.
 */
final class ProfileFieldsScreensTest extends AdminScreenTestCase
{
    /** The fields' path at the API. */
    private const string FIELDS = '/api/v1/profileFields';

    /** The list's address on the frontend. */
    private const string LIST = 'http://localhost/admin/profileFields';

    /** The header the modal's script sends. */
    private const array FROM_MODAL = [AnswerModal::HEADER => '1'];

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
     * @return array<string, mixed>
     */
    private static function field(string $key, string $name, string $visibility = 'profile', bool $inWebsiteDirectory = false): array
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');

        return ['key' => $key, 'etag' => self::ETAG, 'name' => $name, 'visibility' => $visibility, 'inWebsiteDirectory' => $inWebsiteDirectory, 'createdAt' => $now, 'updatedAt' => $now];
    }

    /**
     * A person who manages the fields.
     */
    private function signInManagingFields(): void
    {
        $this->signInHolding([PermissionKey::MembersProfileFieldManage->value]);
    }

    public function test_the_fields_are_a_table_with_who_sees_them_and_the_website_directory(): void
    {
        $this->signInManagingFields();
        $this->api->answer('GET', self::FIELDS, 200, A::list([
            self::field('skills', 'Skills', 'name', true),
            self::field('tShirtSize', 'T-shirt size'),
            self::field('notes', 'Admin notes', 'admin'),
        ], 'fieldsNext'));

        $page = $this->get('/admin/profileFields');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Profile fields', 'Ops Settings');
        $page->assertSee('Fields your organization adds to a person&#039;s profile. A member fills in their own on their profile, and an admin on the person&#039;s page.', false);
        $page->assertSee('Fields in use')->assertSeeInOrder(['Name', 'Key', 'Visible to', 'Website directory', 'Actions']);
        $page->assertSeeInOrder(['Skills', 'skills', 'Everyone who sees the person&#039;s name', 'Members can show it'], false);
        $page->assertSeeInOrder(['T-shirt size', 'tShirtSize', 'The person, and admins who see contact details', 'Not shown']);
        $page->assertSeeInOrder(['Admin notes', 'notes', 'Admins only', 'Not shown']);
        $page->assertSee('href="'.self::LIST.'/new" data-mh-modal data-mh-target="profileFieldsList" data-testid="newProfileField">New field</a>', false);
        $page->assertSee('href="'.self::LIST.'/skills/edit" data-mh-modal="" data-mh-target="profileFieldsList" data-testid="editProfileField">Edit</a>', false);
        $page->assertSee('Delete Skills?')->assertSee("<p>Deleting it removes every person's value.</p>", false);
        $page->assertSee("<code>skills</code> can't be used again. Courses that let instructors edit this field no longer list it.", false);
        $page->assertSee('>Delete the field</button>', false)->assertSee('<input type="hidden" name="name" value="Skills">', false);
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

    public function test_a_person_who_does_not_manage_fields_reads_the_list_with_new_edit_and_delete_disabled(): void
    {
        $this->signInHolding([PermissionKey::MembersPersonView->value]);
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills')]));

        $page = $this->get('/admin/profileFields');

        self::assertAdminPage($page);
        self::assertMenuDisables($page, 'Profile fields');
        $page->assertSee('<td data-label="Name">Skills</td>', false);
        foreach (['newProfileField', 'editProfileField', 'retireProfileField'] as $testid) {
            self::assertControlDisabled($page, $testid);
        }
        foreach ([[self::field('skills', 'Skills')], []] as $fields) {
            $this->assertControlsDisabledNotLeftOut('/admin/profileFields', [PermissionKey::MembersPersonView], function () use ($fields): void {
                $this->api->answer('GET', self::FIELDS, 200, A::list($fields));
            });
        }
    }

    public function test_new_field_is_a_modals_page_whose_key_follows_the_name_and_whose_tick_is_off_for_admins_only(): void
    {
        $this->signInManagingFields();

        $page = $this->get('/admin/profileFields/new', self::FROM_MODAL);

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $page->assertSee('data-mh-modal-title="New field"', false)->assertSee('>Create field</button>', false);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="[0-9a-f]{32}">#', $html);
        $this->assertMatchesRegularExpression('#name="key"[^>]*maxlength="40"[^>]*data-mh-key-from="name"#', $html);
        $page->assertSee('Names the field in the API. A lower-case letter, then letters and digits. It can&#039;t be changed later.', false);
        $page->assertSeeInOrder(['Everyone who sees the person&#039;s name', 'The person, and admins who see contact details', 'Admins only'], false);
        $this->assertDoesNotMatchRegularExpression('#name="visibility"[^>]*checked#', $html, 'No one is chosen at first.');
        $page->assertSee('data-mh-enabled-when="visibility:name profile"', false)->assertSee('Members can show this in the website directory');
        $page->assertSee('A field only admins see is never shown in the website directory.');
        $page->assertSee('/assets/formFits.js?v=', false);
    }

    public function test_a_new_field_is_sent_with_its_key_and_the_list_says_it_was_created(): void
    {
        $this->signInManagingFields();
        $this->api->answer('POST', self::FIELDS, 201, self::field('hamRadioCallSign', 'Ham radio call sign', 'name', true));

        $this->from('/admin/profileFields')->post('/admin/profileFields', ['name' => 'Ham radio call sign', 'key' => 'hamRadioCallSign', 'visibility' => 'name', 'inWebsiteDirectory' => '1', IdempotencyKeys::FIELD => self::KEY], self::FROM_MODAL)
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::LIST)->assertSessionHas(AdminFeedback::DONE, 'Created Ham radio call sign.');

        $sent = $this->api->callsTo('POST', self::FIELDS);
        $this->assertCount(1, $sent);
        $this->assertSame(['key' => 'hamRadioCallSign', 'name' => 'Ham radio call sign', 'visibility' => 'name', 'inWebsiteDirectory' => true], $sent[0]['body']);
        $this->assertSame(self::KEY, $sent[0]['headers']['Idempotency-Key']);
    }

    public function test_a_refusal_is_drawn_on_its_field_in_the_apis_words_with_what_was_typed(): void
    {
        $this->signInManagingFields();
        $this->api->answer('POST', self::FIELDS, 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['key' => 'That key is taken. Choose another.']));

        $this->from('/admin/profileFields')->post('/admin/profileFields', ['name' => 'Skills', 'key' => 'skills', 'visibility' => 'profile', IdempotencyKeys::FIELD => self::KEY], self::FROM_MODAL)
            ->assertRedirect(self::LIST.'/new');
        $again = $this->get('/admin/profileFields/new', self::FROM_MODAL);

        $again->assertSee('That key is taken. Choose another.')->assertSee('value="skills"', false);
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="profileField-key"/', (string) $again->getContent());
        $this->assertMatchesRegularExpression('#value="profile" checked#', (string) $again->getContent());
    }

    public function test_a_new_field_with_no_choice_of_who_sees_it_is_refused_on_that_choice_and_not_sent(): void
    {
        $this->signInManagingFields();

        $this->from('/admin/profileFields')->post('/admin/profileFields', ['name' => 'Skills', 'key' => 'skills', IdempotencyKeys::FIELD => self::KEY], self::FROM_MODAL)
            ->assertRedirect(self::LIST.'/new');
        $again = $this->get('/admin/profileFields/new', self::FROM_MODAL);

        $again->assertSee('<div class="invalid-feedback d-block" id="profileField-visibility-error">Choose who sees the field.</div>', false);
        $this->assertCount(0, $this->api->callsTo('POST', self::FIELDS));
    }

    public function test_edit_draws_the_key_disabled_and_sends_the_rest_with_the_fields_tag(): void
    {
        $this->signInManagingFields();
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('first', 'First field')], 'later'));
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills', 'name', true)]));
        $this->api->answer('PATCH', self::FIELDS.'/skills', 200, self::field('skills', 'Skills and trades', 'profile'));

        $page = $this->get('/admin/profileFields/skills/edit', self::FROM_MODAL);
        $this->from('/admin/profileFields')->patch('/admin/profileFields/skills', ['etag' => self::ETAG, 'name' => 'Skills and trades', 'key' => 'other', 'visibility' => 'profile'], self::FROM_MODAL)
            ->assertNoContent()->assertSessionHas(AdminFeedback::DONE, 'Saved Skills and trades.');

        $html = (string) $page->assertOk()->getContent();
        $page->assertSee('data-mh-modal-title="Edit Skills"', false)->assertSee('>Save</button>', false)->assertSee('name="_method" value="PATCH"', false);
        $this->assertMatchesRegularExpression('#id="profileFieldChange-key" name="key"\s+value="skills"[^>]*disabled#', $html);
        $page->assertSee('Can&#039;t be changed.', false)->assertSee('value="Skills"', false)->assertSee('<input type="hidden" name="etag" value="'.e(self::ETAG).'">', false);
        $this->assertMatchesRegularExpression('#value="name" checked#', $html);
        $this->assertMatchesRegularExpression('#name="inWebsiteDirectory" value="1"\s+checked#', $html);
        $this->assertSame(['cursor' => 'later', 'limit' => '100'], $this->api->callsTo('GET', self::FIELDS)[1]['query']);
        $call = $this->api->callsTo('PATCH', self::FIELDS.'/skills')[0];
        $this->assertSame(['name' => 'Skills and trades', 'visibility' => 'profile', 'inWebsiteDirectory' => false], $call['body']);
        $this->assertSame(self::ETAG, $call['headers']['If-Match']);
    }

    public function test_a_wider_class_refused_comes_back_on_visible_to_in_the_apis_words(): void
    {
        $this->signInManagingFields();
        $words = 'People have written values of this field for fewer readers. Delete it and make a new field to open it wider.';
        $this->api->answer('PATCH', self::FIELDS.'/skills', 400, A::refusal('malformed', 'Some of what was entered needs another look.', ['visibility' => $words]));
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills', 'admin')]));

        $this->from('/admin/profileFields')->patch('/admin/profileFields/skills', ['etag' => self::ETAG, 'name' => 'Skills', 'visibility' => 'name'], self::FROM_MODAL)
            ->assertRedirect(self::LIST.'/skills/edit');
        $again = $this->get('/admin/profileFields/skills/edit', self::FROM_MODAL);

        $again->assertSee('<div class="invalid-feedback d-block" id="profileFieldChange-visibility-error">'.$words.'</div>', false);
        $this->assertMatchesRegularExpression('#value="name" checked#', (string) $again->getContent());
    }

    public function test_the_edit_form_of_a_key_on_no_page_is_not_found(): void
    {
        $this->signInManagingFields();
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('skills', 'Skills')]));

        $this->get('/admin/profileFields/gone/edit')->assertNotFound();
    }

    public function test_delete_sends_the_fields_tag_and_says_how_many_values_went(): void
    {
        $this->signInManagingFields();
        $this->api->answer('DELETE', self::FIELDS.'/skills', 200, ['key' => 'skills', 'etag' => self::ETAG, 'valuesRemoved' => 3]);
        $this->api->answer('DELETE', self::FIELDS.'/notes', 200, ['key' => 'notes', 'etag' => self::ETAG, 'valuesRemoved' => 1]);
        $this->api->fallback('GET', self::FIELDS, 200, A::list([]));

        $this->call('DELETE', self::LIST.'/skills', ['etag' => self::ETAG, 'name' => 'Skills'], [], [], InPlace::pressed('profileFieldsList', self::LIST))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::LIST);
        $html = (string) $this->get(self::LIST, InPlace::read('profileFieldsList'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-notice data-testid="done">Deleted Skills. 3 values removed.</div>', $html);
        $this->assertSame(self::ETAG, $this->api->callsTo('DELETE', self::FIELDS.'/skills')[0]['headers']['If-Match']);

        $this->from('/admin/profileFields')->delete('/admin/profileFields/notes', ['etag' => self::ETAG, 'name' => 'Admin notes'])
            ->assertRedirect(self::LIST)->assertSessionHas(AdminFeedback::DONE, 'Deleted Admin notes. 1 value removed.');
    }

    public function test_a_refused_delete_is_shown_at_the_top_of_the_list(): void
    {
        $this->signInManagingFields();
        $this->api->answer('DELETE', self::FIELDS.'/skills', 404, A::refusal('notFound', 'That field was not found.'));
        $this->api->answer('GET', self::FIELDS, 200, A::list([self::field('notes', 'Admin notes')]));

        $this->from('/admin/profileFields')->delete('/admin/profileFields/skills', ['etag' => self::ETAG, 'name' => 'Skills'])->assertRedirect(self::LIST);
        $page = $this->get('/admin/profileFields');

        $page->assertSee('That field was not found.');
        $this->assertStringContainsString('data-testid="retireRefused"', InPlace::part((string) $page->getContent(), 'profileFieldsList'));
    }
}
