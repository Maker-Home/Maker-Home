<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Settings\SetOrganizationLogo;
use App\Http\Controllers\Admin\Settings\ShowSetting;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\Reauthentications;
use App\Support\Kit\NoPermission;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The settings screens (docs/design.md OPS-9, OPS-16, SEC-59) through the whole frontend, the API
 * answering as the contract describes listSettings, readSetting, setSetting, changeSetting,
 * readOrganization, setOrganizationLogo, removeOrganizationLogo and beginReauthentication, with
 * answerReauthentication.
 */
final class SettingsScreensTest extends SystemScreenTestCase
{
    /** The version tag of a setting as {@see setting()} gives it, which a form drawn from it sends back. */
    private const string TAG = '"r9eea4b9bb0ba3900c44bf53df6c5e28f"';

    public function test_the_list_shows_each_setting_and_the_organization_and_hides_a_secrets_value(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings', 200, ['items' => [
            self::setting('organization.name', 'A sample place'),
            self::setting('signIn.tokenSeconds', 600, type: 'integer'),
            self::setting('plugins.mail.key', null, secret: true, isSet: true),
            self::setting('organization.colors', ['primary' => 'blue'], type: 'structured'),
        ], 'previousCursor' => null, 'nextCursor' => 'theNextCursor']);

        $response = $this->get('/admin/settings')->assertOk();

        $response->assertSee('Sample organization')->assertSee('America/New_York')->assertSee('USD');
        $response->assertSee('A sample place')->assertSee('10 minutes (600 seconds)')->assertSee('Secret, set')->assertSee('<code>{"primary":"blue"}</code>', false);
        $response->assertSee('<a href="http://localhost/admin/settings/organization.name">Organization name', false)->assertDontSee('<code>organization.name</code>', false);
        $response->assertSee('Plugins mail key')->assertDontSee('>plugins.mail.key</a>', false);
        $response->assertSee('href="http://localhost/admin/settings?cursor=theNextCursor"', false);
        $this->assertMatchesRegularExpression('#<time datetime="\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z">[^<]+ E[SD]T</time>#', (string) $response->getContent());
        $response->assertHeader('Cache-Control', 'no-store, private');
        self::assertNothingInline($response);
    }

    public function test_the_organization_card_shows_the_logo_with_upload_and_remove_behind_its_question_and_the_header_draws_it(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->answer('GET', '/api/v1/organization', 200, A::organization('America/New_York', A::organizationLogo()));
        $this->answer('GET', '/api/v1/settings', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/settings')->assertOk()->getContent();

        $card = InPlace::part($html, 'organizationCard');
        $logo = 'src="http://localhost/organization/logos/'.A::id('logo').'" width="320" height="80" alt="Sample organization"';
        $this->assertStringContainsString('<dt class="col-sm-3">Logo</dt>', $card);
        $this->assertStringContainsString('<img class="mh-organization-logo" '.$logo.'>', $card);
        $this->assertStringContainsString('action="http://localhost/admin/organization/logo" enctype="multipart/form-data"', $card);
        $this->assertStringContainsString('data-mh-target="organizationCard siteBrand"', $card);
        $this->assertMatchesRegularExpression('#<input type="file" class="form-control w-auto" id="organization-logo" name="logo"\s+accept="image/png,image/jpeg,image/webp"#', $card);
        $this->assertStringNotContainsString('data-mh-picture', $card, 'The logo is sent as chosen, never redrawn.');
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary" data-testid="uploadLogo">Upload</button>', $card);
        $this->assertStringContainsString('PNG, JPEG or WebP, up to 1 MB. Shown in every page\'s header and on the sign-in pages.</div>', $card);
        $this->assertStringContainsString('Remove the logo?', $card);
        $this->assertStringNotContainsString('disabled', $card);
        $this->assertStringContainsString('<img class="mh-header__logo" src="http://localhost/organization/logos/'.A::id('logo').'" alt="" width="320" height="80" data-testid="organizationLogo"><span class="mh-header__name">Sample organization</span>', InPlace::part($html, 'siteBrand'));
    }

    public function test_without_a_logo_the_card_says_the_header_shows_the_name_and_offers_no_remove(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $card = InPlace::part((string) $this->get('/admin/settings')->assertOk()->getContent(), 'organizationCard');

        $this->assertStringContainsString('None. The header shows the name.', $card);
        $this->assertStringContainsString('data-testid="uploadLogo">Upload</button>', $card);
        $this->assertStringNotContainsString('removeLogo', $card);
    }

    public function test_a_person_who_may_not_change_the_settings_is_drawn_upload_and_remove_disabled(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->answer('GET', '/api/v1/organization', 200, A::organization('America/New_York', A::organizationLogo()));
        $this->answer('GET', '/api/v1/settings', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $card = InPlace::part((string) $this->get('/admin/settings')->assertOk()->getContent(), 'organizationCard');

        InPlace::assertDisabledIn($card, 'uploadLogo');
        InPlace::assertDisabledIn($card, 'removeLogo');
        $this->assertStringContainsString('<fieldset disabled="">', $card, 'The file field is drawn inside a disabled fieldset.');
        $this->assertControlsDisabledNotLeftOut('/admin/settings', [PermissionKey::SystemSettingView], function (): void {
            $this->answer('GET', '/api/v1/organization', 200, A::organization('America/New_York', A::organizationLogo()));
            $this->answer('GET', '/api/v1/settings', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        });
    }

    public function test_an_upload_sends_the_file_as_chosen_and_redraws_the_card_and_the_brand_in_place(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->answer('PUT', '/api/v1/organization/logo', 200, A::organization('America/New_York', A::organizationLogo()));
        $page = 'http://localhost/admin/settings';
        $bytes = self::tinyPng();

        $this->call('POST', '/admin/organization/logo', [], [], [SetOrganizationLogo::FILE_FIELD => UploadedFile::fake()->createWithContent('logo.png', $bytes)], InPlace::pressed('organizationCard siteBrand', $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);

        $sent = $this->sent('PUT', '/api/v1/organization/logo');
        $this->assertCount(1, $sent);
        $this->assertSame($bytes, $sent[0]->body(), 'The bytes go to the API as they were chosen.');
        $this->assertSame('The logo was set.', session('admin.done'));
    }

    public function test_a_file_the_server_refuses_is_said_in_the_card_in_its_words_and_nothing_else_is_lost(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->refuse('PUT', '/api/v1/organization/logo', 422, 'fileRefused', 'That file is not a PNG, JPEG or WebP picture.');
        $page = 'http://localhost/admin/settings';

        $this->call('POST', '/admin/organization/logo', [], [], [SetOrganizationLogo::FILE_FIELD => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')], InPlace::pressed('organizationCard siteBrand', $page))
            ->assertRedirect($page);
        $html = (string) $this->get($page, InPlace::read('organizationCard siteBrand'))->assertOk()->getContent();

        $card = InPlace::part($html, 'organizationCard');
        $this->assertStringContainsString('That file is not a PNG, JPEG or WebP picture.', $card);
        $this->assertMatchesRegularExpression('#class="form-control w-auto is-invalid" id="organization-logo"#', $card);
        $this->assertStringContainsString('<dt class="col-sm-3">Name</dt>', $card);
        $this->assertStringNotContainsString('For the developer only', $html);
    }

    public function test_remove_sends_the_removal_once_and_says_so(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->answer('DELETE', '/api/v1/organization/logo', 204);
        $page = 'http://localhost/admin/settings';

        $this->call('DELETE', '/admin/organization/logo', [], [], [], InPlace::pressed('organizationCard siteBrand', $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);

        $this->assertCount(1, $this->sent('DELETE', '/api/v1/organization/logo'));
        $this->assertSame('The logo was removed.', session('admin.done'));
    }

    public function test_a_value_reads_in_words_with_the_unit_its_key_names(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings', 200, ['items' => [
            self::setting('incomingWebhookMaxBytes', 1048576, type: 'integer'),
            self::setting('outboundHttpMaxBytes', 1000, type: 'integer'),
            self::setting('keyAddressKeepDays', 1, type: 'integer'),
            self::setting('frontendKeyPasswordChecksPerMinute', 120, type: 'integer'),
            self::setting('keyVolumeFactor', 12000, type: 'integer'),
            self::setting('checkoutPaused', false, type: 'boolean'),
            self::setting('frontAddressHeader', ''),
            self::setting('alertPlace', null, isSet: false),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/settings')->assertOk();

        $response->assertSee('<span>1 MB (1,048,576 bytes)</span>', false)->assertSee('<span>1,000 bytes</span>', false)->assertSee('<span>1 day</span>', false);
        $response->assertSee('<span>120 a minute</span>', false)->assertSee('<span>12,000</span>', false)->assertSee('<span>Off</span>', false);
        $response->assertSee('<span class="text-secondary">Empty</span>', false)->assertSee('<span class="text-secondary">Not set</span>', false);
        $response->assertSee('Frontend key password checks per minute');
    }

    public function test_a_yes_or_no_setting_is_changed_with_two_plain_choices(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/checkoutPaused', 200, self::setting('checkoutPaused', true, type: 'boolean'));

        $response = $this->get('/admin/settings/checkoutPaused')->assertOk();

        $response->assertSee('<legend class="form-label">New value</legend>', false)->assertDontSee('<select', false);
        $this->assertMatchesRegularExpression('#name="value" value="true"\s+checked>#', (string) $response->getContent());
        $this->assertMatchesRegularExpression('#name="value" value="false"\s*>#', (string) $response->getContent());
        self::assertNothingInline($response);
    }

    public function test_counting_expiring_certifications_as_class_demand_reads_in_its_own_words_with_its_line(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings', 200, ['items' => [
            self::setting('classDemandCountsExpiring', false, type: 'boolean'),
            self::setting('classDemandThreshold', 3, type: 'integer'),
        ], 'previousCursor' => null, 'nextCursor' => null]);
        $this->answer('GET', '/api/v1/settings/classDemandCountsExpiring', 200, self::setting('classDemandCountsExpiring', false, type: 'boolean'));

        $this->get('/admin/settings')->assertOk()
            ->assertSeeTextInOrder(['Count expiring certifications as class demand', 'Turn this on when more certifications expire.', 'Class demand threshold']);
        $this->get('/admin/settings/classDemandCountsExpiring')->assertOk()
            ->assertSeeTextInOrder(['Count expiring certifications as class demand', 'Turn this on when more certifications expire.', 'New value']);
    }

    public function test_the_reasons_to_join_read_in_their_own_words_with_their_line_in_a_field_of_several_lines(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings', 200, ['items' => [
            self::setting('organizationPostalAddress', ''),
            self::setting('organizationReasonsToJoin', ''),
        ], 'previousCursor' => null, 'nextCursor' => null]);
        $this->answer('GET', '/api/v1/settings/organizationReasonsToJoin', 200, self::setting('organizationReasonsToJoin', "Tools for members.\nClasses <b>every</b> week."));

        $this->get('/admin/settings')->assertOk()
            ->assertSeeTextInOrder(['Organization postal address', 'Reasons to join', 'Shown to a person who is not signed in and opens something for members.']);
        $page = $this->get('/admin/settings/organizationReasonsToJoin')->assertOk()
            ->assertSeeTextInOrder(['Reasons to join', 'Shown to a person who is not signed in and opens something for members.', 'New value']);
        $page->assertSee("name=\"value\" rows=\"6\" autocomplete=\"off\" required aria-describedby=\"value-hint\">Tools for members.\nClasses &lt;b&gt;every&lt;/b&gt; week.</textarea>", false)
            ->assertDontSee('<b>every</b>', false);
    }

    public function test_the_text_about_teaching_reads_in_its_own_words_with_its_line_in_a_field_of_several_lines(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/organizationAboutTeaching', 200, self::setting('organizationAboutTeaching', "Members teach the classes.\nPick a course below."));

        $this->get('/admin/settings/organizationAboutTeaching')->assertOk()
            ->assertSeeTextInOrder(['About teaching', 'Shown on the Classes page to a member who teaches nothing.', 'New value'])
            ->assertSee(">Members teach the classes.\nPick a course below.</textarea>", false);
    }

    public function test_the_postal_address_is_written_in_a_field_of_several_lines(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/organizationPostalAddress', 200, self::setting('organizationPostalAddress', "12 Example Street\nSpringfield"));

        $this->get('/admin/settings/organizationPostalAddress')->assertOk()
            ->assertSee(">12 Example Street\nSpringfield</textarea>", false);
    }

    public function test_the_reasons_to_join_are_saved_with_each_line_ended_by_a_line_feed(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->answer('PUT', '/api/v1/settings/organizationReasonsToJoin', 200, self::setting('organizationReasonsToJoin', "Tools for members.\nClasses every week."));

        $this->post('/admin/settings/organizationReasonsToJoin', ['type' => 'text', 'value' => "Tools for members.\r\nClasses every week.", 'etag' => self::TAG])
            ->assertRedirect('/admin/settings/organizationReasonsToJoin');

        $this->assertSame(['value' => "Tools for members.\nClasses every week."], self::bodyOf($this->sent('PUT', '/api/v1/settings/organizationReasonsToJoin')[0]));
        $this->assertSame('The setting organizationReasonsToJoin is saved.', session('admin.done'));
    }

    public function test_the_next_page_passes_the_apis_cursor_and_offers_the_first_page(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $this->get('/admin/settings?cursor=theNextCursor')->assertOk()->assertSee('href="http://localhost/admin/settings"', false);

        $this->assertSame('theNextCursor', self::queryOf($this->sent('GET', '/api/v1/settings')[0])['cursor']);
    }

    public function test_a_person_the_api_refuses_sees_its_words_and_no_menu_entry(): void
    {
        $this->signInHolding();
        $this->organizationIn();
        $this->refuse('GET', '/api/v1/settings', 403, 'permissionMissing', 'You may not see the settings.');

        $response = $this->get('/admin/settings')->assertForbidden();

        $response->assertSee('You may not see the settings.')->assertSee('data-code="permissionMissing"', false);
        $response->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Settings</span>', false);
    }

    public function test_the_menu_offers_the_settings_to_a_person_who_may_view_them(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->homeWithNoQueues();
        $response = $this->get('/admin')->assertOk();

        $response->assertSee('<span class="nav-link-title">Settings</span>', false);
        $response->assertSee('href="http://localhost/admin/settings"', false);
        $this->assertCount(1, $this->sent('GET', '/api/v1/tokens/current'));
        $this->assertSame([], $this->sent('GET', '/api/v1/people/'.self::PERSON_ID.'/permissions'));
    }

    public function test_one_setting_shows_a_form_shaped_by_its_declared_type(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600, type: 'integer'));

        $response = $this->get('/admin/settings/signIn.tokenSeconds')->assertOk();
        $response->assertSee('<dt class="col-sm-4">Type of value</dt>', false);

        $response->assertSee('type="number"', false)->assertSee('value="600"', false)->assertSee('name="type" value="integer"', false);
        $response->assertSee('A whole number')->assertSee('<h1 class="page-title">Sign in token seconds</h1>', false)->assertSee('In seconds.');
        $response->assertSee('Key: <code>signIn.tokenSeconds</code>', false)->assertSee('data-testid="settingDetails"', false);
        $response->assertDontSee('data-testid="secretConfirm"', false);
        $response->assertSee('name="_token"', false);
        self::assertNothingInline($response);
    }

    public function test_a_setting_shows_its_default_beside_its_value_and_the_confirm_shows_both_and_its_history_is_one_search(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/backupStaleAfterHours', 200, self::setting('backupStaleAfterHours', 48, type: 'integer', overrides: ['default' => 26]));

        $response = $this->get('/admin/settings/backupStaleAfterHours')->assertOk();

        $html = (string) $response->getContent();
        $this->assertMatchesRegularExpression('#data-testid="settingDefault">\s*<span>26 hours</span>#', $html);
        $this->assertMatchesRegularExpression('#data-testid="unsetValues">\s*<dt[^>]*>Now</dt>\s*<dd[^>]*>\s*<span>2 days \(48 hours\)</span>\s*</dd>\s*<dt[^>]*>The default</dt>\s*<dd[^>]*>\s*<span>26 hours</span>#', $html);
        $response->assertSee('<div class="form-hint" id="value-hint">In hours.</div>', false);
        $response->assertSee('href="http://localhost/admin/audit?settingKey=backupStaleAfterHours"', false);
        self::assertNothingInline($response);
    }

    public function test_a_secrets_default_is_said_never_to_be_given_and_its_field_left_empty_keeps_it(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/mailApiKey', 200, self::setting('mailApiKey', null, secret: true));
        $this->answer('GET', '/api/v1/settings/mailPort', 200, self::setting('mailPort', null, secret: true, type: 'integer'));

        $text = $this->get('/admin/settings/mailApiKey')->assertOk();
        $number = $this->get('/admin/settings/mailPort')->assertOk();

        $text->assertSee('>Not shown</span>', false)->assertSee('Leave the field empty to keep the current value.');
        $text->assertSee('type="checkbox" class="form-check-input" id="clear" name="clear" value="1"', false);
        $number->assertDontSee('name="clear"', false);
    }

    public function test_a_secret_left_empty_is_not_sent_and_its_field_says_to_type_the_new_value(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();

        $this->post('/admin/settings/mailApiKey', ['type' => 'text', 'value' => '', 'wasSecret' => '1', 'etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/settings/mailApiKey');
        $this->answer('GET', '/api/v1/settings/mailApiKey', 200, self::setting('mailApiKey', null, secret: true));
        $page = $this->get('/admin/settings/mailApiKey')->assertOk();

        $this->assertSame([], $this->sent('PUT', '/api/v1/settings/mailApiKey'));
        $page->assertSee('Nothing was changed. The secret is the same as before. Type a new value to replace it.');
        $page->assertSee('id="value-error"', false)->assertSee('is-invalid', false);
    }

    public function test_clearing_a_secret_is_its_own_tick_and_sends_empty_text_whatever_the_field_holds(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->answer('PUT', '/api/v1/settings/mailApiKey', 200, self::setting('mailApiKey', null, secret: true));
        $this->answer('PUT', '/api/v1/settings/organizationName', 200, self::setting('organizationName', 'A sample place'));

        $this->post('/admin/settings/mailApiKey', ['type' => 'text', 'value' => 'typed by mistake', 'wasSecret' => '1', 'clear' => '1', 'etag' => self::TAG]);
        $this->post('/admin/settings/organizationName', ['type' => 'text', 'value' => 'A sample place', 'clear' => '1', 'etag' => self::TAG]);

        $this->assertSame(['value' => ''], self::bodyOf($this->sent('PUT', '/api/v1/settings/mailApiKey')[0]));
        $this->assertSame(['value' => 'A sample place'], self::bodyOf($this->sent('PUT', '/api/v1/settings/organizationName')[0]), 'The tick clears only a secret.');
    }

    public function test_a_whole_number_too_long_to_hold_is_sent_as_typed_for_the_api_to_refuse(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->refuse('PUT', '/api/v1/settings/backupKeepCount', 400, 'malformed', 'Check the value.', ['value' => 'This must be a whole number.']);
        $this->answer('PUT', '/api/v1/settings/backupKeepCount', 200, self::setting('backupKeepCount', 123456789012345678, type: 'integer'));

        $this->post('/admin/settings/backupKeepCount', ['type' => 'integer', 'value' => '12345678901234567890', 'etag' => self::TAG]);
        $this->post('/admin/settings/backupKeepCount', ['type' => 'integer', 'value' => '-123456789012345678', 'etag' => self::TAG]);

        $sent = $this->sent('PUT', '/api/v1/settings/backupKeepCount');
        $this->assertSame('{"value":"12345678901234567890"}', $sent[0]->body());
        $this->assertSame('{"value":-123456789012345678}', $sent[1]->body());
    }

    public function test_a_structured_object_is_replaced_whole_or_changed_part_by_part(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/organization.colors', 200, self::setting('organization.colors', ['primary' => 'blue'], type: 'structured'));

        $response = $this->get('/admin/settings/organization.colors')->assertOk();

        $response->assertSee('action="http://localhost/admin/settings/organization.colors/patch"', false)->assertSee('name="patch"', false);
        $response->assertSee('action="http://localhost/admin/settings/organization.colors"', false)->assertSee('name="type" value="structured"', false);
        $response->assertSee('&quot;primary&quot;: &quot;blue&quot;', false);
        self::assertNothingInline($response);
    }

    public function test_a_structured_list_is_offered_only_to_be_replaced_and_is_sent_as_a_list(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/outboundHttpPrivateHosts', 200, self::setting('outboundHttpPrivateHosts', ['one.example.org'], type: 'structured'));
        $this->answer('PUT', '/api/v1/settings/outboundHttpPrivateHosts', 200, self::setting('outboundHttpPrivateHosts', ['one.example.org', 'two.example.org'], type: 'structured'));

        $response = $this->get('/admin/settings/outboundHttpPrivateHosts')->assertOk();
        $this->post('/admin/settings/outboundHttpPrivateHosts', ['type' => 'structured', 'value' => '["one.example.org", "two.example.org"]', 'etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/settings/outboundHttpPrivateHosts');

        $response->assertDontSee('name="patch"', false)->assertSee('name="value"', false);
        $this->assertSame('{"value":["one.example.org","two.example.org"]}', $this->sent('PUT', '/api/v1/settings/outboundHttpPrivateHosts')[0]->body());
        $this->assertSame('The setting outboundHttpPrivateHosts is saved.', session('admin.done'));
    }

    public function test_a_structured_value_read_and_sent_back_keeps_its_empty_objects_and_its_keys_that_are_numbers(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $value = json_decode('{"1":"one","2":{},"bands":[{"below":13},{}]}', false, 512, JSON_THROW_ON_ERROR);
        $this->answer('GET', '/api/v1/settings/ageBands', 200, self::setting('ageBands', $value, type: 'structured'));
        $this->answer('PUT', '/api/v1/settings/ageBands', 200, self::setting('ageBands', $value, type: 'structured'));

        $page = (string) $this->get('/admin/settings/ageBands')->assertOk()->getContent();
        preg_match('#<textarea[^>]*name="value"[^>]*>([^<]*)</textarea>#', $page, $drawn);
        $this->post('/admin/settings/ageBands', ['type' => 'structured', 'value' => html_entity_decode($drawn[1] ?? '', ENT_QUOTES), 'etag' => self::TAG]);

        $this->assertSame('{"value":{"1":"one","2":{},"bands":[{"below":13},{}]}}', $this->sent('PUT', '/api/v1/settings/ageBands')[0]->body());
    }

    public function test_an_emptied_map_reads_as_an_object_keeps_its_patch_form_and_is_sent_as_one(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/ageBands', 200, self::setting('ageBands', new \stdClass, type: 'structured'));
        $this->answer('PUT', '/api/v1/settings/ageBands', 200, self::setting('ageBands', new \stdClass, type: 'structured'));
        $this->answer('PUT', '/api/v1/settings/ageBands', 200, self::setting('ageBands', json_decode('{"0":1}', false, 512, JSON_THROW_ON_ERROR), type: 'structured'));

        $this->get('/admin/settings/ageBands')->assertOk()->assertSee('data-testid="settingPatch"', false)->assertSee('>{}</textarea>', false);
        $this->post('/admin/settings/ageBands', ['type' => 'structured', 'value' => '{}', 'etag' => self::TAG]);
        $this->post('/admin/settings/ageBands', ['type' => 'structured', 'value' => '{"0": 1}', 'etag' => self::TAG]);

        $sent = $this->sent('PUT', '/api/v1/settings/ageBands');
        $this->assertSame('{"value":{}}', $sent[0]->body());
        $this->assertSame('{"value":{"0":1}}', $sent[1]->body());
    }

    public function test_a_setting_kept_by_key_is_offered_only_its_change_in_place(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/shellAccessPersonIds', 200, self::setting('shellAccessPersonIds', (object) ['h4Tq9ZsLw2RxK7nVb5McJp' => true], type: 'structured', overrides: ['keyed' => true, 'default' => new \stdClass]));

        $response = $this->get('/admin/settings/shellAccessPersonIds')->assertOk();

        $response->assertSee('data-testid="settingPatch"', false)->assertSee('name="patch"', false)->assertSee('data-testid="keyedHint"', false);
        $response->assertDontSee('data-testid="settingSet"', false)->assertDontSee('name="value"', false);
        $response->assertDontSee('Make secret')->assertDontSee('data-testid="secretConfirm"', false);
        $response->assertDontSee('Reset to default')->assertDontSee('data-testid="unsetConfirm"', false);
        self::assertNothingInline($response);
    }

    public function test_a_setting_kept_by_key_and_stored_encrypted_is_still_offered_its_change_in_place(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/importChatTransport', 200, self::setting('importChatTransport', null, secret: true, type: 'structured', overrides: ['keyed' => true]));
        $this->reauthenticationNeededFor('PATCH', '/api/v1/settings/importChatTransport');
        $this->answer('PATCH', '/api/v1/settings/importChatTransport', 200, self::setting('importChatTransport', null, secret: true, type: 'structured', overrides: ['keyed' => true]));

        $response = $this->get('/admin/settings/importChatTransport')->assertOk();
        $this->from('/admin/settings/importChatTransport')->post('/admin/settings/importChatTransport/patch', ['patch' => '{"source": null}', 'etag' => self::TAG])
            ->assertRedirect('/admin/settings/importChatTransport');
        $asked = self::bodyOf($this->sent('POST', '/api/v1/frontendReauthentications')[0]);
        $this->sendAgainAfterTheReauthentication('/admin/settings/importChatTransport/patch')->assertRedirect('http://localhost/admin/settings/importChatTransport');

        $response->assertSee('data-testid="settingPatch"', false)->assertDontSee('data-testid="settingSet"', false);
        $response->assertDontSee('Reset to default')->assertDontSee('Make secret');
        $this->assertSame('changeSetting', $asked['operationId']);
        $this->assertSame(['settingKey' => 'importChatTransport'], $asked['pathParameters']);
        $patches = $this->sent('PATCH', '/api/v1/settings/importChatTransport');
        $this->assertCount(2, $patches);
        $this->assertSame('{"patch":{"source":null}}', $patches[1]->body());
        $this->assertEmpty(session(Reauthentications::SESSION_KEY), 'The form is sent once.');
    }

    public function test_a_structured_value_that_is_not_json_is_not_sent_and_its_field_is_marked(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/ageBands', 200, self::setting('ageBands', [], type: 'structured'));

        $this->post('/admin/settings/ageBands', ['type' => 'structured', 'value' => '{"young": ', 'etag' => self::TAG])->assertRedirect('http://localhost/admin/settings/ageBands');
        $response = $this->get('/admin/settings/ageBands')->assertOk();

        $this->assertSame([], $this->sent('PUT', '/api/v1/settings/ageBands'));
        $response->assertSee('is-invalid', false)->assertSee('{&quot;young&quot;: ', false)->assertSee('Write it in JSON');
    }

    public function test_a_secret_whole_number_is_drawn_as_a_number_never_filled_and_sent_as_a_number(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/plugins.mail.port', 200, self::setting('plugins.mail.port', null, secret: true, type: 'integer'));
        $this->answer('PUT', '/api/v1/settings/plugins.mail.port', 200, self::setting('plugins.mail.port', null, secret: true, type: 'integer'));

        $response = $this->get('/admin/settings/plugins.mail.port')->assertOk();
        $this->post('/admin/settings/plugins.mail.port', ['type' => 'integer', 'value' => '2525', 'wasSecret' => '1', 'etag' => self::TAG]);

        $response->assertSee('type="number"', false)->assertSee('name="type" value="integer"', false)->assertSee('autocomplete="new-password"', false);
        $response->assertSee('value=""', false)->assertDontSee('data-testid="secretConfirm"', false);
        $this->assertSame(['value' => 2525], self::bodyOf($this->sent('PUT', '/api/v1/settings/plugins.mail.port')[0]));
        $this->assertNull(old('value'));
    }

    public function test_keeping_a_value_a_secret_is_a_confirm_that_says_it_is_never_shown_again_and_how_it_becomes_plain(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/organization.name', 200, self::setting('organization.name', 'A sample place'));

        $response = $this->get('/admin/settings/organization.name')->assertOk();

        $response->assertDontSee('type="checkbox" name="secret"', false);
        $html = (string) $response->getContent();
        $this->assertMatchesRegularExpression('#<form [^>]*id="settingSet"[^>]*>.*<details class="mh-confirm-action" id="secretConfirm" data-mh-confirm-action\s+data-testid="secretConfirm"\s*>\s*<summary class="btn btn-outline-primary">Make secret</summary>.*<button type="submit" class="btn btn-primary" name="secret" value="1" form="settingSet">Make secret</button>.*</details>.*</form>#s', $html, 'The box that asks first is inside the form, so it works with script off.');
        $response->assertSee('<button type="submit" class="btn btn-primary" name="secret" value="1" form="settingSet">Make secret</button>', false);
        $response->assertSee('Make Organization name a secret?')->assertSee('never shown again')->assertSee('Only resetting the setting to its default makes it visible again.');
        $response->assertSee('data-mh-modal-close>Go back</a>', false);
        self::assertNothingInline($response);
    }

    public function test_a_setting_that_is_set_offers_its_default_behind_a_confirm_and_one_that_is_not_does_not(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/organization.name', 200, self::setting('organization.name', 'A sample place'));
        $this->answer('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600, isSet: false, type: 'integer'));

        $set = $this->get('/admin/settings/organization.name')->assertOk();
        $notSet = $this->get('/admin/settings/signIn.tokenSeconds')->assertOk();

        $set->assertSee('data-testid="unsetConfirm"', false)->assertSee('<summary class="btn btn-outline-danger">Reset to default</summary>', false);
        $set->assertSee('action="http://localhost/admin/settings/organization.name/unset"', false)->assertSee('The current value is removed and the setting uses its default.');
        $notSet->assertDontSee('unsetConfirm', false)->assertDontSee('/unset"', false);
    }

    public function test_a_person_who_may_not_change_settings_is_drawn_every_control_disabled_with_the_value(): void
    {
        $text = function (): void {
            $this->organizationIn();
            $this->answer('GET', '/api/v1/settings/organization.name', 200, self::setting('organization.name', 'A sample place'));
        };
        $this->signInHolding(PermissionKey::SystemSettingView);
        $text();

        $response = $this->get('/admin/settings/organization.name')->assertOk();

        $words = NoPermission::WORDS;
        $response->assertSee('<button type="button" class="btn btn-outline-secondary" disabled title="'.$words.'" data-testid="unsetConfirm">Reset to default', false);
        $response->assertSee('<button type="button" class="btn btn-outline-secondary" disabled title="'.$words.'" data-testid="secretConfirm">Make secret', false);
        $response->assertSee('<button type="button" class="btn btn-outline-secondary" disabled title="'.$words.'" data-testid="saveValue">Save', false);
        $this->assertMatchesRegularExpression('#id="settingSet"[^>]*>\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="etag" value="'.preg_quote(e(self::TAG), '#').'">\s*<fieldset disabled>#', (string) $response->getContent(), 'The tag stands outside the disabled fieldset.');
        $response->assertSee('value="A sample place"', false)->assertDontSee('/unset"', false)->assertDontSee('<details class="mh-confirm-action" id="secretConfirm"', false);
        $this->assertControlsDisabledNotLeftOut('/admin/settings/organization.name', [PermissionKey::SystemSettingView], $text);
        $this->assertControlsDisabledNotLeftOut('/admin/settings/organization.colors', [PermissionKey::SystemSettingView], function (): void {
            $this->organizationIn();
            $this->answer('GET', '/api/v1/settings/organization.colors', 200, self::setting('organization.colors', ['primary' => 'blue'], type: 'structured'));
        });
    }

    public function test_putting_a_setting_back_to_its_default_goes_through_the_reauthentication_and_is_sent_once(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->reauthenticationNeededFor('DELETE', '/api/v1/settings/organization.name');
        $this->answer('DELETE', '/api/v1/settings/organization.name', 200, self::setting('organization.name', null, isSet: false));

        $this->from('/admin/settings/organization.name')->post('/admin/settings/organization.name/unset', ['etag' => self::TAG])->assertRedirect('/admin/settings/organization.name');
        $asked = self::bodyOf($this->sent('POST', '/api/v1/frontendReauthentications')[0]);
        $this->sendAgainAfterTheReauthentication('/admin/settings/organization.name/unset')->assertRedirect('http://localhost/admin/settings/organization.name');

        $this->assertSame('clearSetting', $asked['operationId']);
        $this->assertSame(['settingKey' => 'organization.name'], $asked['pathParameters']);
        $this->assertCount(2, $this->sent('DELETE', '/api/v1/settings/organization.name'));
        $this->assertSame('', $this->sent('DELETE', '/api/v1/settings/organization.name')[1]->body());
        $this->assertSame('The setting organization.name is back to its default.', session('admin.done'));
    }

    public function test_a_refused_return_to_the_default_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->refuse('DELETE', '/api/v1/settings/organization.name', 404, 'notFound', 'There is no such setting.');

        $this->post('/admin/settings/organization.name/unset', ['etag' => self::TAG])->assertRedirect('http://localhost/admin/settings/organization.name');

        $this->assertSame(['code' => 'notFound', 'message' => 'There is no such setting.', 'fields' => []], session('admin.refusal'));
    }

    public function test_saving_a_value_goes_through_the_reauthentication_and_is_sent_again_once_it_is_given(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->reauthenticationNeededFor('PUT', '/api/v1/settings/signIn.tokenSeconds');
        $this->answer('PUT', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 900));

        $this->from('/admin/settings/signIn.tokenSeconds')->post('/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '900', 'etag' => self::TAG])
            ->assertRedirect('/admin/settings/signIn.tokenSeconds');

        $asked = self::bodyOf($this->sent('POST', '/api/v1/frontendReauthentications')[0]);
        $this->assertSame('setSetting', $asked['operationId']);
        $this->assertSame(['settingKey' => 'signIn.tokenSeconds'], $asked['pathParameters']);
        $this->assertSame(['operationId', 'pathParameters'], array_keys($asked), 'Beginning a reauthentication names no address to come back to and no state.');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{32}$/', (string) session(Reauthentications::DIALOG_KEY.'.state'));

        $this->sendAgainAfterTheReauthentication('/admin/settings/signIn.tokenSeconds')->assertRedirect('http://localhost/admin/settings/signIn.tokenSeconds');

        $sets = $this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds');
        $this->assertCount(2, $sets);
        $this->assertSame(['value' => 900], self::bodyOf($sets[1]));
        $this->assertSame('The setting signIn.tokenSeconds is saved.', session('admin.done'));
        $this->assertEmpty(session(Reauthentications::SESSION_KEY), 'The form is sent once.');
        $this->assertCount(1, $this->sent('POST', '/api/v1/frontendReauthentications/Proof0000000000000000001/answers'), 'The reauthentication is given once.');
    }

    public function test_a_value_marked_secret_is_sent_as_one_and_never_put_back_into_the_form(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->refuse('PUT', '/api/v1/settings/plugins.mail.key', 400, 'malformed', 'Check the value.', ['value' => 'This is too short.']);

        $this->post('/admin/settings/plugins.mail.key', ['type' => 'text', 'value' => 'theSecretValue', 'secret' => '1', 'etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/settings/plugins.mail.key');

        $this->assertSame(['value' => 'theSecretValue', 'secret' => true], self::bodyOf($this->sent('PUT', '/api/v1/settings/plugins.mail.key')[0]));
        $this->assertNull(old('value'));
    }

    public function test_a_field_the_api_finds_at_fault_is_marked_on_the_form_with_what_was_typed(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $this->refuse('PUT', '/api/v1/settings/signIn.tokenSeconds', 400, 'malformed', 'Check the value.', ['value' => 'This must be at least 60.']);
        $this->answer('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600, type: 'integer'));

        $this->post('/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '5', 'etag' => self::TAG])->assertRedirect('http://localhost/admin/settings/signIn.tokenSeconds');
        $this->assertSame(['value' => 5], self::bodyOf($this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds')[0]));

        $response = $this->get('/admin/settings/signIn.tokenSeconds')->assertOk();
        $response->assertSee('Check the value.')->assertSee('This must be at least 60.')->assertSee('is-invalid', false)->assertSee('value="5"', false);
        self::assertNothingInline($response);
    }

    public function test_a_change_in_place_sends_the_parts_typed(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->answer('PATCH', '/api/v1/settings/organization.colors', 200, self::setting('organization.colors', ['primary' => 'green'], type: 'structured'));

        $this->post('/admin/settings/organization.colors/patch', ['patch' => '{"primary": "green", "accent": null, "shades": {}, "7": "seven"}', 'etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/settings/organization.colors');

        $this->assertSame('{"patch":{"primary":"green","accent":null,"shades":{},"7":"seven"}}', $this->sent('PATCH', '/api/v1/settings/organization.colors')[0]->body());
        $this->assertSame('The setting organization.colors is changed.', session('admin.done'));
    }

    public function test_a_change_in_place_that_is_not_a_json_object_is_not_sent(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);

        $this->post('/admin/settings/organization.colors/patch', ['patch' => '["primary"]', 'etag' => self::TAG])->assertRedirect('http://localhost/admin/settings/organization.colors');

        $this->assertSame([], $this->sent('PATCH', '/api/v1/settings/organization.colors'));
        $this->assertSame('["primary"]', old('patch'));
    }

    public function test_the_apis_refusal_of_a_change_in_place_is_shown_in_its_own_words(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->refuse('PATCH', '/api/v1/settings/organization.name', 422, 'notStructured', 'This setting is not changed part by part.');

        $this->post('/admin/settings/organization.name/patch', ['patch' => '{"a": 1}', 'etag' => self::TAG]);

        $this->assertSame(['code' => 'notStructured', 'message' => 'This setting is not changed part by part.', 'fields' => []], session('admin.refusal'));
    }

    public function test_an_answer_with_another_state_does_nothing(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->reauthenticationNeededFor('PUT', '/api/v1/settings/signIn.tokenSeconds');
        $this->post('/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '900', 'etag' => self::TAG]);

        $this->post('/admin/settings/signIn.tokenSeconds', [Reauthentications::STATE_FIELD => 'notTheState', Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertNotFound()->assertSee('data-testid="nothingWaits"', false);
        $this->assertSame([], $this->sent('POST', '/api/v1/frontendReauthentications/Proof0000000000000000001/answers'));

        $this->assertCount(1, $this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds'));
    }

    public function test_a_refused_request_for_a_reauthentication_is_shown_and_nothing_waits(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->refuse('PUT', '/api/v1/settings/signIn.tokenSeconds', 403, 'reauthenticationNeeded');
        $this->refuse('POST', '/api/v1/frontendReauthentications', 422, 'noReauthenticationAsked', 'This action does not ask you to prove it is you.');

        $this->post('/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '900', 'etag' => self::TAG])->assertRedirect('http://localhost/admin/settings/signIn.tokenSeconds');

        $this->assertSame('noReauthenticationAsked', session('admin.refusal')['code'] ?? null);
        $this->assertEmpty(session(Reauthentications::SESSION_KEY));
    }

    /**
     * A picture of one clear pixel, a whole PNG made here, so no picture file is kept with the tests.
     */
    private static function tinyPng(): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0)).$chunk('IDAT', (string) gzcompress("\0\0\0\0\0")).$chunk('IEND', '');
    }

    /**
     * A setting as the API answers it.
     *
     * @param  string  $key  Its key.
     * @param  string|int|bool|array<array-key, mixed>|\stdClass|null  $value  Its value, as JSON writes it.
     * @param  bool  $secret  Whether it is a secret.
     * @param  bool  $isSet  Whether it is set.
     * @param  string  $type  The type it is declared with.
     * @param  array<string, mixed>  $overrides  Fields to change, such as a default that is not the value.
     * @return array<string, mixed>
     */
    private static function setting(string $key, string|int|bool|array|\stdClass|null $value, bool $secret = false, bool $isSet = true, string $type = 'text', array $overrides = []): array
    {
        return ['etag' => '"r9eea4b9bb0ba3900c44bf53df6c5e28f"', ...['key' => $key, 'secret' => $secret, 'isSet' => $isSet, 'type' => $type, 'keyed' => false, 'value' => $value, 'updatedAt' => $isSet ? gmdate('Y-m-d\TH:i:s\Z', time() - 3600) : null, 'default' => $secret ? null : $value], ...$overrides];
    }

    public function test_saving_a_value_in_place_redraws_the_head_the_card_and_the_details_and_a_refusal_stands_beside_the_form(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $page = 'http://localhost/admin/settings/signIn.tokenSeconds';
        $this->refuse('PUT', '/api/v1/settings/signIn.tokenSeconds', 400, 'malformed', 'Check the value.', ['value' => 'This must be at least 60.']);
        $this->answer('PUT', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 900, type: 'integer'));
        $this->answer('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600, isSet: false, type: 'integer'));
        $this->answer('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 900, type: 'integer'));

        $this->call('POST', '/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '5', 'etag' => self::TAG], [], [], InPlace::pressed(ShowSetting::PARTS, $page))->assertRedirect($page);
        $refused = InPlace::parts((string) $this->get($page, InPlace::read(ShowSetting::PARTS))->assertOk()->getContent(), ShowSetting::PARTS);
        $this->call('POST', '/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '900', 'etag' => self::TAG], [], [], InPlace::pressed(ShowSetting::PARTS, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowSetting::PARTS))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#Check the value\..*This must be at least 60\..*data-testid="settingSet"#s', $refused['settingChange'], 'The refusal stands above the form, in its card.');
        $this->assertStringContainsString('value="5"', $refused['settingChange']);
        $this->assertStringNotContainsString('unsetConfirm', $refused['settingHead']);
        $parts = InPlace::parts($html, ShowSetting::PARTS);
        $this->assertStringContainsString('data-mh-target="'.ShowSetting::PARTS.'"', $parts['settingHead']);
        $this->assertStringContainsString('Yes, changed from the default', $parts['settingChange']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The setting signIn.tokenSeconds is saved.</div>', $html);
        $this->assertCount(2, $this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds'));
    }

    public function test_a_save_goes_with_the_tag_its_form_was_drawn_with_and_a_change_made_since_is_drawn_in_place_with_the_setting_as_it_stands(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $page = 'http://localhost/admin/settings/signIn.tokenSeconds';
        $newer = '"r4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c"';
        $this->answer('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600, type: 'integer'));
        $this->refuse('PUT', '/api/v1/settings/signIn.tokenSeconds', 412, 'changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.');
        $this->answer('GET', '/api/v1/settings/signIn.tokenSeconds', 200, [...self::setting('signIn.tokenSeconds', 1200, type: 'integer'), 'etag' => $newer]);

        $drawn = (string) $this->get($page)->assertOk()->getContent();
        $this->call('POST', '/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '900', 'etag' => self::TAG], [], [], InPlace::pressed(ShowSetting::PARTS, $page))->assertRedirect($page);
        $parts = InPlace::parts((string) $this->get($page, InPlace::read(ShowSetting::PARTS))->assertOk()->getContent(), ShowSetting::PARTS);

        $this->assertSame(2, substr_count($drawn, '<input type="hidden" name="etag" value="'.e(self::TAG).'">'), 'The form and the box that resets it carry the setting\'s tag.');
        $this->assertSame(self::TAG, $this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds')[0]->header('If-Match')[0] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $parts['settingChange']);
        $this->assertStringContainsString('value="900"', $parts['settingChange'], 'What was typed is put back.');
        $this->assertStringContainsString('20 minutes (1,200 seconds)', $parts['settingChange'], 'The card is drawn from the setting as it now stands.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $parts['settingChange'], 'The form keeps the tag it was sent with.');
        $this->assertStringNotContainsString(e($newer), $parts['settingChange']);
    }

    public function test_a_save_in_place_that_asks_for_a_reauthentication_answers_the_page_that_holds_the_dialog(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $this->organizationIn();
        $page = 'http://localhost/admin/settings/signIn.tokenSeconds';
        $this->reauthenticationNeededFor('PUT', '/api/v1/settings/signIn.tokenSeconds');

        $this->call('POST', '/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '900', 'etag' => self::TAG], [], [], InPlace::pressed(ShowSetting::PARTS, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, '/admin/settings/signIn.tokenSeconds');
        $this->answer('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600, type: 'integer'));
        $html = (string) $this->get($page, InPlace::read(ShowSetting::PARTS))->assertOk()->getContent();

        $this->assertStringContainsString('dialog', $html);
        $this->assertMatchesRegularExpression('#<dialog[^>]*data-mh-confirm#', $html, 'The script goes to the page that holds the one dialog.');
        $this->assertCount(1, $this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds'));
    }

    public function test_reset_in_place_redraws_the_head_without_reset_and_the_card_with_the_default(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit);
        $page = 'http://localhost/admin/settings/organization.name';
        $this->answer('DELETE', '/api/v1/settings/organization.name', 200, self::setting('organization.name', null, isSet: false));

        $this->call('POST', '/admin/settings/organization.name/unset', ['etag' => self::TAG], [], [], InPlace::pressed(ShowSetting::PARTS, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/organization.name', 200, self::setting('organization.name', 'A sample place', isSet: false));
        $html = (string) $this->get($page, InPlace::read(ShowSetting::PARTS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowSetting::PARTS);
        $this->assertStringNotContainsString('unsetConfirm', $parts['settingHead']);
        $this->assertStringContainsString('No, the default is used', $parts['settingChange']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The setting organization.name is back to its default.</div>', $html);
    }

    public function test_a_person_who_may_not_change_settings_is_drawn_reset_and_save_disabled_inside_their_parts(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->answer('GET', '/api/v1/settings/organization.name', 200, self::setting('organization.name', 'A sample place'));

        $html = (string) $this->get('/admin/settings/organization.name')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="unsetConfirm">/', InPlace::part($html, 'settingHead'));
        $this->assertMatchesRegularExpression('/disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="saveValue">/', InPlace::part($html, 'settingChange'));
    }
}
