<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Settings\ShowSetting;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Illuminate\Contracts\Session\Session;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\DefaultButton;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * A setting's page, which is its form, through the whole frontend with the API answering as the contract describes the
 * settings' operations: the page steps through the list by key, draws its whole value and its entries as two groups of
 * one form, Save sends the whole value first with the setting's tag and nothing for a form sent as drawn, a secret's
 * value is never drawn, put back or answered, Make secret and Reset to default send once, and without the permissions
 * the controls are disabled (OPS-16, SEC-4, SEC-59, ADM-1).
 */
final class SettingPageTest extends SystemScreenTestCase
{
    /** The version tag of a setting as {@see setting()} gives it, which a form drawn from it sends back. */
    private const string TAG = '"r9eea4b9bb0ba3900c44bf53df6c5e28f"';

    /** The tag a save answers. */
    private const string SAVED_TAG = '"r1111111111111111111111111111111a"';

    /** The list's address, as a row's link carries it. */
    private const string FROM = 'from=%2Fadmin%2Fsettings';

    /** Everything a person who runs the settings holds. */
    private const array ADMIN = [PermissionKey::SystemSettingView, PermissionKey::SystemSettingDelete, PermissionKey::SystemSettingEdit];

    public function test_the_list_leads_to_each_setting_with_its_address_and_the_page_steps_through_it_by_key(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings', 200, ['items' => [self::setting('backupTransferSeconds', 7, type: 'integer'), self::setting('organization.name', 'A sample place'), self::setting('signIn.tokenSeconds', 600, type: 'integer')], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('GET', '/api/v1/settings/organization.name', 200, self::setting('organization.name', 'A sample place'));
        $this->respond('GET', '/api/v1/settings/organization.name/neighbors', 200, [
            'etag' => '"r5e3a163a961535d1bce369dbf44b351d"',
            'previous' => ['id' => 'backupTransferSeconds', 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'backupTransferSeconds'],
            'next' => ['id' => 'signIn.tokenSeconds', 'etag' => '"r03f4a0144b079cfb7598764456e29694"', 'name' => 'signIn.tokenSeconds'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);

        $list = (string) $this->get('/admin/settings')->assertOk()->getContent();
        $page = $this->get('/admin/settings/organization.name?'.self::FROM)->assertOk();

        $this->assertStringContainsString('<a href="http://localhost/admin/settings/organization.name?'.self::FROM.'">Organization name', $list, 'A row\'s name leads to the setting\'s page with the list\'s address.');
        $html = (string) $page->getContent();
        $head = InPlace::part($html, ShowSetting::HEAD);
        $this->assertStringContainsString('href="http://localhost/admin/settings/backupTransferSeconds?'.self::FROM.'" rel="prev"', $head);
        $this->assertStringContainsString('href="http://localhost/admin/settings/signIn.tokenSeconds?'.self::FROM.'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertStringContainsString('data-mh-record-form="'.ShowSetting::FORM_ID.'"', $head);
        $this->assertStringContainsString('action="http://localhost/admin/settings/organization.name?'.self::FROM.'"', $head, 'Reset to default keeps where the page was opened from.');
        $this->assertStringContainsString('<input type="hidden" name="from" value="/admin/settings">', $head, 'Reset to default carries it across the dialog that confirms it is you.');
        $form = InPlace::part($html, ShowSetting::FORM_PART);
        $this->assertStringContainsString('action="http://localhost/admin/settings/organization.name?'.self::FROM.'" data-mh-target="'.ShowSetting::DETAILS.'"', $form, 'Save keeps where the page was opened from.');
        $this->assertStringContainsString('<input type="hidden" name="from" value="/admin/settings">', $form);
        $this->assertStringNotContainsString('mh-record-section__title', $html, 'One section, drawn as its card, with no second heading over it.');
        $page->assertDontSee('<details class="card', false);
        $this->assertCount(1, $this->sent('GET', '/api/v1/settings/organization.name/neighbors'));
        self::assertNothingInline($page);
    }

    public function test_opened_from_elsewhere_back_alone_leads_there_and_an_address_off_the_admin_screens_is_not_followed(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/organization.name', 200, self::setting('organization.name', 'A sample place'));

        $this->from('http://localhost/admin/audit')->get('/admin/settings/organization.name')->assertRedirect('http://localhost/admin/settings/organization.name?from=%2Fadmin%2Faudit');
        $audit = InPlace::part((string) $this->get('/admin/settings/organization.name?from=%2Fadmin%2Faudit')->assertOk()->getContent(), ShowSetting::HEAD);
        $foreign = InPlace::part((string) $this->get('/admin/settings/organization.name?from=https%3A%2F%2Felsewhere.example.org%2F')->assertOk()->getContent(), ShowSetting::HEAD);

        $this->assertStringContainsString('href="/admin/audit" title="Back to the page you came from"', $audit);
        $this->assertStringContainsString('href="http://localhost/admin/settings"', $foreign, 'Back leads to Settings.');
        $this->assertStringNotContainsString('href="https://elsewhere.example.org/"', $foreign, 'An address off the admin screens is never a way back.');
        $this->assertStringNotContainsString('rel="prev"', $foreign);
        $this->assertSame([], $this->sent('GET', '/api/v1/settings/organization.name/neighbors'), 'No list opened the page, so no neighbors are read.');
    }

    public function test_the_page_draws_a_whole_number_with_its_unit_and_what_it_is_as_text(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600, type: 'integer'));

        $response = $this->get('/admin/settings/signIn.tokenSeconds')->assertOk();

        $response->assertSee('type="number"', false)->assertSee('value="600"', false)->assertSee('name="type" value="integer"', false)->assertSee('name="drawnValue" value="600"', false);
        $response->assertSee('A whole number')->assertSee('In seconds.')->assertSee('<code data-testid="settingKey">signIn.tokenSeconds</code>', false);
        $response->assertSee('Sign in token seconds</h1>', false)->assertDontSee('data-testid="secretConfirm"', false);
        $response->assertDontSee('data-testid="settingPatch"', false);
        self::assertNothingInline($response);
    }

    public function test_a_yes_or_no_setting_is_drawn_as_two_plain_choices(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/checkoutPaused', 200, self::setting('checkoutPaused', true, type: 'boolean'));

        $response = $this->get('/admin/settings/checkoutPaused')->assertOk();

        $response->assertSee('<legend class="form-label">New value</legend>', false)->assertDontSee('<select', false);
        $this->assertMatchesRegularExpression('#name="value" value="true"\s+checked>#', (string) $response->getContent());
        $this->assertMatchesRegularExpression('#name="value" value="false"\s*>#', (string) $response->getContent());
    }

    public function test_text_of_several_lines_is_drawn_in_a_field_of_several_lines_with_its_line_under_the_name(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/organizationReasonsToJoin', 200, self::setting('organizationReasonsToJoin', "Tools for members.\nClasses <b>every</b> week."));
        $this->respond('GET', '/api/v1/settings/organizationAboutTeaching', 200, self::setting('organizationAboutTeaching', "Members teach the classes.\nPick a program below."));
        $this->respond('GET', '/api/v1/settings/organizationPostalAddress', 200, self::setting('organizationPostalAddress', "12 Example Street\nSpringfield"));
        $this->respond('GET', '/api/v1/settings/demandCountsExpiring', 200, self::setting('demandCountsExpiring', false, type: 'boolean'));

        $reasons = $this->get('/admin/settings/organizationReasonsToJoin')->assertOk()
            ->assertSeeTextInOrder(['Reasons to join', 'Shown on the Become a member page under What membership includes, and to a person who is not signed in and opens something for members.', 'New value']);
        $reasons->assertSee("name=\"value\" rows=\"6\" autocomplete=\"off\" required aria-describedby=\"value-hint\">Tools for members.\nClasses &lt;b&gt;every&lt;/b&gt; week.</textarea>", false)
            ->assertDontSee('<b>every</b>', false);
        $about = $this->get('/admin/settings/organizationAboutTeaching')->assertOk()
            ->assertSeeTextInOrder(['About teaching', 'Shown on the Teaching page to a person who teaches nothing.', 'New value'])
            ->assertSee(">Members teach the classes.\nPick a program below.</textarea>", false);
        $this->assertMatchesRegularExpression('#<textarea[^>]*name="value"[^>]*data-mh-document-editor[^>]*data-mh-document-files="\[\]"#', (string) $about->getContent(), 'About teaching is Markdown, written in the documents\' editor.');
        $about->assertSee('<script src="/assets/documentEditor.js?v=', false);
        $reasons->assertDontSee('data-mh-document-editor', false)->assertDontSee('documentEditor.js', false);
        $this->get('/admin/settings/organizationPostalAddress')->assertOk()->assertSee(">12 Example Street\nSpringfield</textarea>", false);
        $this->get('/admin/settings/demandCountsExpiring')->assertOk()
            ->assertSeeTextInOrder(['Count expiring certifications as class demand', 'Turn this on when more certifications expire.', 'New value']);
    }

    public function test_a_setting_that_names_a_channels_transport_says_which_plugin_sends_it_or_that_none_does(): void
    {
        $this->signInHolding(PermissionKey::SystemSettingView);
        $this->respond('GET', '/api/v1/organization', 200, ['etag' => '"r7ec87d1fd295c01f777a5ff1ca060b13"', 'name' => 'Sample organization', 'timeZone' => 'America/New_York', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesSecondsBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization', 'emailTransportName' => 'SampleMail']);
        $this->respond('GET', '/api/v1/settings/notificationEmailTransport', 200, self::setting('notificationEmailTransport', ''));
        $this->respond('GET', '/api/v1/settings/notificationTextTransport', 200, self::setting('notificationTextTransport', ''));

        $this->get('/admin/settings/notificationEmailTransport')->assertOk()
            ->assertSee('<p class="text-secondary" data-testid="settingTransport">Email is sent by SampleMail.</p>', false);
        $this->get('/admin/settings/notificationTextTransport')->assertOk()
            ->assertSee('<p class="text-secondary" data-testid="settingTransport">No plugin that is on sends texts. No text is sent until one is.</p>', false);
    }

    public function test_a_structured_object_draws_the_whole_value_and_the_entries_as_two_groups_of_one_form_and_a_list_the_whole_value_alone(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/organization.colors', 200, self::setting('organization.colors', ['primary' => 'blue'], type: 'structured'));
        $this->respond('GET', '/api/v1/settings/outboundHttpPrivateHosts', 200, self::setting('outboundHttpPrivateHosts', ['one.example.org'], type: 'structured'));
        $this->respond('GET', '/api/v1/settings/ageBands', 200, self::setting('ageBands', new \stdClass, type: 'structured'));

        $object = InPlace::part((string) $this->get('/admin/settings/organization.colors')->assertOk()->getContent(), ShowSetting::FORM_PART);
        $list = $this->get('/admin/settings/outboundHttpPrivateHosts')->assertOk();
        $this->get('/admin/settings/ageBands')->assertOk()->assertSee('data-testid="settingPatch"', false)->assertSee('>{}</textarea>', false);

        $this->assertSame(1, substr_count($object, '<form '), 'One form.');
        $this->assertMatchesRegularExpression('#data-testid="settingSet">.*name="type" value="structured".*&quot;primary&quot;: &quot;blue&quot;.*</fieldset>.*data-testid="settingPatch">.*name="patch"#s', $object, 'The whole value, then the entries.');
        $list->assertDontSee('name="patch"', false)->assertSee('name="value"', false);
    }

    public function test_a_setting_kept_by_key_draws_its_entries_alone(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/shellAccessPersonIds', 200, self::setting('shellAccessPersonIds', (object) ['h4Tq9ZsL' => true], type: 'structured', overrides: ['keyed' => true, 'default' => new \stdClass]));

        $response = $this->get('/admin/settings/shellAccessPersonIds')->assertOk();

        $response->assertSee('data-testid="settingPatch"', false)->assertSee('name="patch"', false)->assertSee('data-testid="keyedHint"', false);
        $response->assertDontSee('data-testid="settingSet"', false)->assertDontSee('name="value"', false);
        $response->assertDontSee('Make secret')->assertDontSee('Reset to default');
    }

    public function test_a_setting_shows_its_default_beside_its_value_and_the_reset_shows_both_and_history_is_one_search(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/backupStaleAfterHours', 200, self::setting('backupStaleAfterHours', 48, type: 'integer', overrides: ['default' => 26]));
        $this->respond('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600, hasValue: false, type: 'integer'));

        $html = (string) $this->get('/admin/settings/backupStaleAfterHours')->assertOk()->getContent();
        $notSet = InPlace::part((string) $this->get('/admin/settings/signIn.tokenSeconds')->assertOk()->getContent(), ShowSetting::HEAD);

        $this->assertMatchesRegularExpression('#data-testid="settingDefault">\s*<span>26 hours</span>#', $html);
        $this->assertStringContainsString('placeholder="26"', $html, 'The field shows the default as its placeholder.');
        $head = InPlace::part($html, ShowSetting::HEAD);
        $this->assertMatchesRegularExpression('#data-testid="unsetValues">\s*<dt[^>]*>Now</dt>\s*<dd[^>]*>\s*<span>2 days \(48 hours\)</span>\s*</dd>\s*<dt[^>]*>The default</dt>\s*<dd[^>]*>\s*<span>26 hours</span>#', $head);
        $this->assertStringContainsString('The current value is removed and the setting uses its default.', $head);
        $this->assertStringContainsString('href="http://localhost/admin/audit?settingKey=backupStaleAfterHours"', $head, 'History is in More.');
        $this->assertStringNotContainsString('unsetConfirm', $notSet, 'A setting that is not set offers no reset.');
    }

    public function test_save_sends_the_body_with_the_tag_and_a_form_sent_as_drawn_sends_nothing(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/organizationReasonsToJoin', 200, self::setting('organizationReasonsToJoin', "Tools for members.\nClasses every week."));
        $this->respond('GET', '/api/v1/settings/organization.colors', 200, self::setting('organization.colors', ['primary' => 'blue'], type: 'structured'));
        $this->respond('GET', '/api/v1/settings/checkoutPaused', 200, self::setting('checkoutPaused', false, type: 'boolean'));
        $this->respond('PUT', '/api/v1/settings/organizationReasonsToJoin', 200, self::setting('organizationReasonsToJoin', "Tools for members.\nClasses every week."));

        foreach (['organizationReasonsToJoin', 'organization.colors', 'checkoutPaused'] as $key) {
            $drawn = self::sentAsDrawn((string) $this->get('/admin/settings/'.$key)->assertOk()->getContent());
            $this->patch('/admin/settings/'.$key, $drawn)->assertRedirect('http://localhost/admin/settings/'.$key);
            $this->assertSame('Nothing changed', session('admin.done'), "{$key}: a form sent as drawn says so.");
        }
        $this->assertSame([], $this->sent('PUT', '/api/v1/settings/organization.colors'));
        $this->assertSame([], $this->sent('PATCH', '/api/v1/settings/organization.colors'));
        $this->assertSame([], $this->sent('PUT', '/api/v1/settings/checkoutPaused'));

        $this->patch('/admin/settings/organizationReasonsToJoin', ['type' => 'text', 'value' => "Tools for members.\r\nClasses every week.\r\nOpen nights.", 'drawnValue' => "Tools for members.\nClasses every week.", 'etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/settings/organizationReasonsToJoin');

        $sent = $this->sent('PUT', '/api/v1/settings/organizationReasonsToJoin');
        $this->assertCount(1, $sent, 'The form sent as drawn sent nothing, so this is the one call.');
        $this->assertSame(['value' => "Tools for members.\nClasses every week.\nOpen nights."], self::bodyOf($sent[0]), 'Each line ended by a line feed alone.');
        $this->assertSame(self::TAG, $sent[0]->header('If-Match')[0] ?? null);
        $this->assertSame('Setting saved', session('admin.done'));
    }

    public function test_the_review_questions_are_edited_as_rows_and_save_sends_them_as_the_whole_value_in_order(): void
    {
        $questions = [['key' => 'overall', 'text' => 'Overall, how was the class?', 'type' => 'scale'], ['key' => 'comments', 'text' => 'What stood out?', 'type' => 'text']];
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/reviewQuestions', 200, self::setting('reviewQuestions', $questions, type: 'structured'));
        $this->respond('GET', '/api/v1/settings/reviewQuestions', 200, self::setting('reviewQuestions', $questions, type: 'structured'));
        $this->respond('PUT', '/api/v1/settings/reviewQuestions', 200, [...self::setting('reviewQuestions', $questions, type: 'structured'), 'etag' => self::SAVED_TAG]);
        $this->refuse('PUT', '/api/v1/settings/reviewQuestions', 400, 'invalidArgument', 'Check the value.', ['value' => 'Question 1\'s key is used by another question.']);

        $html = (string) $this->get('/admin/settings/reviewQuestions')->assertOk()->getContent();
        $form = InPlace::part($html, ShowSetting::FORM_PART);
        $this->assertStringNotContainsString('name="value"', $form, 'No field of JSON.');
        $this->assertSame(3, substr_count($form, 'data-testid="settingRow"'), 'Its two rows, and the empty row Add copies.');
        $this->assertMatchesRegularExpression('#name="rows\[0\]\[key\]"\s+value="overall".*name="rows\[0\]\[text\]"\s+value="Overall, how was the class\?".*<option value="scale" selected(="")?>Scale of 1 to 5</option>.*name="rows\[1\]\[key\]"\s+value="comments".*<option value="text" selected(="")?>Words</option>#s', $form);
        $this->assertStringContainsString('+ Add question', $form);
        $this->assertStringContainsString('data-mh-repeater-most="10"', $form);

        $rows = [['key' => 'comments', 'text' => 'What stood out?', 'type' => 'text', 'position' => '2'], ['key' => '', 'text' => '', 'type' => '', 'position' => ''], ['key' => 'overall', 'text' => 'Overall?', 'type' => 'scale', 'position' => '1']];
        $this->patch('/admin/settings/reviewQuestions', ['type' => 'structured', 'rows' => $rows, 'drawnValue' => (string) json_encode($questions), 'etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/settings/reviewQuestions');
        $this->patch('/admin/settings/reviewQuestions', ['type' => 'structured', 'rows' => [...$rows, ['key' => 'overall', 'text' => 'Again', 'type' => 'scale', 'position' => '3']], 'drawnValue' => (string) json_encode($questions), 'etag' => self::TAG]);

        $put = $this->sent('PUT', '/api/v1/settings/reviewQuestions');
        $this->assertSame('{"value":[{"key":"overall","text":"Overall?","type":"scale"},{"key":"comments","text":"What stood out?","type":"text"}]}', $put[0]->body(), 'In the order of their positions, the empty row left out.');
        $this->assertSame(self::TAG, $put[0]->header('If-Match')[0] ?? null);
        $refused = InPlace::part((string) $this->get('/admin/settings/reviewQuestions')->assertOk()->getContent(), ShowSetting::FORM_PART);
        $this->assertStringContainsString('Question 1\'s key is used by another question.', $refused);
        $this->assertSame(5, substr_count($refused, 'data-testid="settingRow"'), 'The four rows sent are drawn again, with the empty row Add copies.');
    }

    public function test_a_list_of_plain_values_is_edited_as_a_table_of_rows_and_saved_as_the_same_list(): void
    {
        $bands = self::setting('ageBands', [0, 16, 18], type: 'structured', overrides: ['itemType' => 'integer']);
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/ageBands', 200, $bands);
        $this->respond('GET', '/api/v1/settings/ageBands', 200, $bands);
        $this->respond('PUT', '/api/v1/settings/ageBands', 200, [...$bands, 'etag' => self::SAVED_TAG]);

        $html = (string) $this->get('/admin/settings/ageBands')->assertOk()->getContent();
        $form = InPlace::part($html, ShowSetting::FORM_PART);
        $this->assertStringNotContainsString('name="value"', $form, 'No field of JSON.');
        $this->assertStringContainsString('mh-repeater--table', $form, 'The rows are a table.');
        $this->assertMatchesRegularExpression('#name="items\[0\]\[value\]"\s+value="0".*name="items\[1\]\[value\]"\s+value="16".*name="items\[2\]\[value\]"\s+value="18"#s', $form);
        $this->assertStringContainsString('+ Add value', $form);
        $drawn = self::sentAsDrawn($html);
        $this->patch('/admin/settings/ageBands', $drawn)->assertRedirect('http://localhost/admin/settings/ageBands');
        $this->assertSame('Nothing changed', session('admin.done'), 'The list sent as drawn is the same list.');

        $this->patch('/admin/settings/ageBands', ['type' => 'structured', 'itemType' => 'integer', 'items' => [['value' => '0'], ['value' => ' '], ['value' => '21'], ['value' => '16']], 'drawnValue' => $drawn['drawnValue'], 'etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/settings/ageBands');

        $put = $this->sent('PUT', '/api/v1/settings/ageBands');
        $this->assertCount(1, $put);
        $this->assertSame('{"value":[0,21,16]}', $put[0]->body(), 'Whole numbers, in the order they stand, the empty row left out.');
    }

    public function test_the_default_lines_of_the_age_bands_are_a_table_of_rows_saved_with_whole_numbers(): void
    {
        $lines = [['fromAge' => 16, 'line' => 'withGuardian']];
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/ageBandDefaultLines', 200, self::setting('ageBandDefaultLines', $lines, type: 'structured'));
        $this->respond('PUT', '/api/v1/settings/ageBandDefaultLines', 200, [...self::setting('ageBandDefaultLines', $lines, type: 'structured'), 'etag' => self::SAVED_TAG]);

        $form = InPlace::part((string) $this->get('/admin/settings/ageBandDefaultLines')->assertOk()->getContent(), ShowSetting::FORM_PART);
        $this->assertStringNotContainsString('name="value"', $form, 'No field of JSON.');
        $this->assertStringContainsString('mh-repeater--table', $form);
        $this->assertMatchesRegularExpression('#name="rows\[0\]\[fromAge\]"\s+value="16".*<option value="withGuardian" selected(="")?>#s', $form);

        $this->patch('/admin/settings/ageBandDefaultLines', ['type' => 'structured', 'rows' => [['fromAge' => '16', 'line' => 'withGuardian'], ['fromAge' => '', 'line' => ''], ['fromAge' => '0', 'line' => 'notAtAll']], 'drawnValue' => (string) json_encode($lines), 'etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/settings/ageBandDefaultLines');

        $this->assertSame('{"value":[{"fromAge":16,"line":"withGuardian"},{"fromAge":0,"line":"notAtAll"}]}', $this->sent('PUT', '/api/v1/settings/ageBandDefaultLines')[0]->body());
    }

    public function test_a_plugins_id_is_chosen_from_the_plugins_of_its_capability_and_shown_by_name(): void
    {
        $this->signInHolding(...[...self::ADMIN, PermissionKey::SystemPluginView]);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/alertTransport', 200, self::setting('alertTransport', A::id('chat'), overrides: ['pluginCapability' => 'messageTransportInterface']));
        $this->respond('GET', '/api/v1/plugins', 200, A::list([self::transport(A::id('mail'), 'Sample mail'), self::transport(A::id('chat'), 'Sample chat')]));

        $form = InPlace::part((string) $this->get('/admin/settings/alertTransport')->assertOk()->getContent(), ShowSetting::FORM_PART);

        $this->assertSame(['capability' => 'messageTransportInterface', 'limit' => '200'], self::queryOf($this->sent('GET', '/api/v1/plugins')[0]));
        $this->assertMatchesRegularExpression('#<select[^>]*name="value"[^>]*>\s*<option value="">None</option>\s*<option value="'.A::id('mail').'">Sample mail</option>\s*<option value="'.A::id('chat').'" selected(="")?>Sample chat</option>#', $form);
        $this->assertStringContainsString('<span data-testid="settingNamed">Sample chat</span>', $form);
    }

    public function test_a_destination_is_chosen_from_what_its_transport_lists_and_shown_by_its_name_beside_its_id(): void
    {
        $this->signInHolding(...[...self::ADMIN, PermissionKey::MessagesMessageTransportView]);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/alertDestination', 200, self::setting('alertDestination', 'C0002', overrides: ['transportSetting' => 'alertTransport']));
        $this->respond('GET', '/api/v1/settings/alertTransport', 200, self::setting('alertTransport', A::id('chat'), overrides: ['pluginCapability' => 'messageTransportInterface']));
        $this->respond('GET', '/api/v1/messageTransports/'.A::id('chat').'/destinations', 200, A::list([
            ['etag' => '"r3b2a1908f7e6d5c4b3a29180f7e6d5c4"', 'destination' => 'C0001', 'name' => '#general', 'private' => false, 'pinMaxLength' => null],
            ['etag' => '"r3b2a1908f7e6d5c4b3a29180f7e6d5c5"', 'destination' => 'C0002', 'name' => '#alerts', 'private' => false, 'pinMaxLength' => null],
        ]));

        $form = InPlace::part((string) $this->get('/admin/settings/alertDestination')->assertOk()->getContent(), ShowSetting::FORM_PART);

        $this->assertMatchesRegularExpression('#<select[^>]*name="value"[^>]*>\s*<option value="">None</option>\s*<option value="C0001">\#general</option>\s*<option value="C0002" selected(="")?>\#alerts</option>#', $form);
        $this->assertStringContainsString('<span data-testid="settingNamed">#alerts (C0002)</span>', $form);
    }

    public function test_one_save_sends_the_whole_value_then_the_entries_each_with_the_tag_the_one_before_answered(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->respond('PUT', '/api/v1/settings/organization.colors', 200, [...self::setting('organization.colors', ['primary' => 'green'], type: 'structured'), 'etag' => self::SAVED_TAG]);
        $this->respond('PATCH', '/api/v1/settings/organization.colors', 200, self::setting('organization.colors', ['primary' => 'green', '7' => 'seven'], type: 'structured'));

        $this->patch('/admin/settings/organization.colors', ['type' => 'structured', 'value' => '{"primary": "green", "shades": {}}', 'drawnValue' => '{"primary": "blue"}', 'patch' => '{"accent": null, "shades": {}, "7": "seven"}', 'etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/settings/organization.colors');

        $put = $this->sent('PUT', '/api/v1/settings/organization.colors');
        $patch = $this->sent('PATCH', '/api/v1/settings/organization.colors');
        $this->assertSame('{"value":{"primary":"green","shades":{}}}', $put[0]->body());
        $this->assertSame('{"patch":{"accent":null,"shades":{},"7":"seven"}}', $patch[0]->body(), 'Objects stay objects, and a key that is a number stays a key.');
        $this->assertSame([self::TAG, self::SAVED_TAG], [$put[0]->header('If-Match')[0] ?? null, $patch[0]->header('If-Match')[0] ?? null]);
        $this->assertSame('Setting saved', session('admin.done'));
    }

    public function test_entries_refused_after_the_whole_value_saved_come_back_with_what_was_typed_and_the_line_that_the_other_changes_were_saved(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('PUT', '/api/v1/settings/organization.colors', 200, [...self::setting('organization.colors', ['primary' => 'green'], type: 'structured'), 'etag' => self::SAVED_TAG]);
        $this->refuse('PATCH', '/api/v1/settings/organization.colors', 400, 'invalidArgument', 'Check the entries.', ['patch' => 'A color is a name.']);
        $this->respond('GET', '/api/v1/settings/organization.colors', 200, [...self::setting('organization.colors', ['primary' => 'green'], type: 'structured'), 'etag' => self::SAVED_TAG]);

        $this->patch('/admin/settings/organization.colors', ['type' => 'structured', 'value' => '{"primary": "green"}', 'drawnValue' => '{"primary": "blue"}', 'patch' => '{"accent": 7}', 'etag' => self::TAG]);
        $form = InPlace::part((string) $this->get('/admin/settings/organization.colors')->assertOk()->getContent(), ShowSetting::FORM_PART);

        $this->assertStringContainsString(SeveralCallSave::OTHERS_SAVED, $form);
        $this->assertStringContainsString('A color is a name.', $form);
        $this->assertMatchesRegularExpression('#name="patch"[^>]*>\{(&quot;|")accent(&quot;|"): 7\}</textarea>#', $form, 'What was typed is kept.');
        $this->assertStringContainsString('name="etag" value="'.e(self::SAVED_TAG).'"', $form, 'The tag is read afresh.');
    }

    public function test_entries_refused_after_a_secret_saved_say_the_other_changes_were_saved_with_the_new_tag_and_nothing_typed_put_back(): void
    {
        $value = 'Secret'.bin2hex(random_bytes(10));
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('PUT', '/api/v1/settings/plugins.mail.key', 200, [...self::setting('plugins.mail.key', null, secret: true), 'etag' => self::SAVED_TAG]);
        $this->refuse('PATCH', '/api/v1/settings/plugins.mail.key', 400, 'invalidArgument', 'Check the entries.', ['patch' => 'This setting has no entries.']);
        $this->respond('GET', '/api/v1/settings/plugins.mail.key', 200, [...self::setting('plugins.mail.key', null, secret: true), 'etag' => self::SAVED_TAG]);

        // Only a form posted by hand sends a secret with entries: the page never draws both for a secret.
        $this->patch('/admin/settings/plugins.mail.key', ['type' => 'text', 'value' => $value, 'wasSecret' => '1', 'patch' => '{"a": 1}', 'etag' => self::TAG])->assertRedirect('http://localhost/admin/settings/plugins.mail.key');
        $flashed = $this->sessionNow();
        $form = InPlace::part((string) $this->get('/admin/settings/plugins.mail.key')->assertOk()->getContent(), ShowSetting::FORM_PART);

        $this->assertSame(self::SAVED_TAG, $this->sent('PATCH', '/api/v1/settings/plugins.mail.key')[0]->header('If-Match')[0] ?? null);
        $this->assertArrayNotHasKey('_old_input', $flashed, 'Nothing typed is put back.');
        $this->assertFalse(str_contains((string) json_encode($flashed), $value));
        $this->assertStringContainsString(SeveralCallSave::OTHERS_SAVED, $form);
        $this->assertStringContainsString('Check the entries.', $form);
        $this->assertStringContainsString('name="etag" value="'.e(self::SAVED_TAG).'"', $form, 'The form is drawn with the tag the save answered, so the next Save is not refused.');
    }

    public function test_values_are_sent_as_the_type_declared(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->refuse('PUT', '/api/v1/settings/backupTransferSeconds', 400, 'invalidArgument', 'Check the value.', ['value' => 'This must be a whole number.']);
        $this->respond('PUT', '/api/v1/settings/backupTransferSeconds', 200, self::setting('backupTransferSeconds', 123456789012345678, type: 'integer'));
        $this->respond('PUT', '/api/v1/settings/outboundHttpPrivateHosts', 200, self::setting('outboundHttpPrivateHosts', ['one.example.org', 'two.example.org'], type: 'structured'));
        $this->respond('PUT', '/api/v1/settings/ageBands', 200, self::setting('ageBands', new \stdClass, type: 'structured'));
        $this->respond('PUT', '/api/v1/settings/checkoutPaused', 200, self::setting('checkoutPaused', true, type: 'boolean'));

        $this->patch('/admin/settings/backupTransferSeconds', ['type' => 'integer', 'value' => '12345678901234567890', 'drawnValue' => '7', 'etag' => self::TAG]);
        $this->patch('/admin/settings/backupTransferSeconds', ['type' => 'integer', 'value' => '-123456789012345678', 'drawnValue' => '7', 'etag' => self::TAG]);
        $this->patch('/admin/settings/outboundHttpPrivateHosts', ['type' => 'structured', 'value' => '["one.example.org", "two.example.org"]', 'drawnValue' => '[]', 'etag' => self::TAG]);
        $this->patch('/admin/settings/ageBands', ['type' => 'structured', 'value' => '{"1":"one","2":{},"bands":[{"below":13},{}]}', 'drawnValue' => '{}', 'etag' => self::TAG]);
        $this->patch('/admin/settings/checkoutPaused', ['type' => 'boolean', 'value' => 'true', 'drawnValue' => 'false', 'etag' => self::TAG]);

        $numbers = $this->sent('PUT', '/api/v1/settings/backupTransferSeconds');
        $this->assertSame('{"value":"12345678901234567890"}', $numbers[0]->body(), 'Too long to hold, sent as typed for the API to refuse.');
        $this->assertSame('{"value":-123456789012345678}', $numbers[1]->body());
        $this->assertSame('{"value":["one.example.org","two.example.org"]}', $this->sent('PUT', '/api/v1/settings/outboundHttpPrivateHosts')[0]->body());
        $this->assertSame('{"value":{"1":"one","2":{},"bands":[{"below":13},{}]}}', $this->sent('PUT', '/api/v1/settings/ageBands')[0]->body());
        $this->assertSame('{"value":true}', $this->sent('PUT', '/api/v1/settings/checkoutPaused')[0]->body());
    }

    public function test_what_is_not_json_is_not_sent_and_its_field_is_marked_with_what_was_typed(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/organization.colors', 200, self::setting('organization.colors', ['primary' => 'blue'], type: 'structured'));

        $this->patch('/admin/settings/organization.colors', ['type' => 'structured', 'value' => '{"young": ', 'drawnValue' => '{}', 'etag' => self::TAG])->assertRedirect('http://localhost/admin/settings/organization.colors');
        $value = $this->get('/admin/settings/organization.colors')->assertOk();
        $this->patch('/admin/settings/organization.colors', ['patch' => '["primary"]', 'etag' => self::TAG]);
        $patch = $this->get('/admin/settings/organization.colors')->assertOk();

        $this->assertSame([], $this->sent('PUT', '/api/v1/settings/organization.colors'));
        $this->assertSame([], $this->sent('PATCH', '/api/v1/settings/organization.colors'));
        $value->assertSee('is-invalid', false)->assertSee('{&quot;young&quot;: ', false)->assertSee('Write it in JSON');
        $patch->assertSee('&quot;primary&quot;]</textarea>', false)->assertSee('Write at least one entry in JSON');
    }

    public function test_a_refusal_of_an_ordinary_setting_is_marked_at_its_field_with_what_was_typed(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->refuse('PUT', '/api/v1/settings/signIn.tokenSeconds', 400, 'invalidArgument', 'Check the value.', ['value' => 'This must be at least 60.']);
        $this->refuse('PATCH', '/api/v1/settings/organization.name', 422, 'notStructured', 'This setting is not changed part by part.');
        $this->respond('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600, type: 'integer'));

        $this->patch('/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '5', 'drawnValue' => '600', 'etag' => self::TAG])->assertRedirect('http://localhost/admin/settings/signIn.tokenSeconds');
        $response = $this->get('/admin/settings/signIn.tokenSeconds')->assertOk();
        $this->patch('/admin/settings/organization.name', ['patch' => '{"a": 1}', 'etag' => self::TAG]);

        $this->assertSame(['value' => 5], self::bodyOf($this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds')[0]));
        $response->assertSee('Check the value.')->assertSee('This must be at least 60.')->assertSee('is-invalid', false)->assertSee('value="5"', false);
        $this->assertSame('This setting is not changed part by part.', session('admin.refusal')['message'] ?? null);
    }

    public function test_a_secret_is_drawn_empty_never_shown_and_left_empty_is_not_sent(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/mailApiKey', 200, self::setting('mailApiKey', null, secret: true));
        $this->respond('GET', '/api/v1/settings/plugins.mail.port', 200, self::setting('plugins.mail.port', null, secret: true, hasValue: false, type: 'integer'));

        $text = $this->get('/admin/settings/mailApiKey')->assertOk();
        $number = $this->get('/admin/settings/plugins.mail.port')->assertOk();
        $this->patch('/admin/settings/mailApiKey', self::sentAsDrawn((string) $text->getContent()))->assertRedirect('http://localhost/admin/settings/mailApiKey');
        $again = $this->get('/admin/settings/mailApiKey')->assertOk();

        $text->assertSee('>Not shown</span>', false)->assertSee('Secret, set')->assertSee('Saved. Type a new one to replace it, or leave it to keep it.');
        $text->assertSee('value="" autocomplete="new-password" placeholder="••••••••"', false);
        $number->assertSee('Not set yet.')->assertSee('value="" step="1" autocomplete="new-password" spellcheck="false"', false);
        $text->assertSee('type="checkbox" class="form-check-input" id="clear" name="clear" value="1"', false)->assertDontSee('name="drawnValue"', false);
        $text->assertDontSee('data-testid="secretConfirm"', false);
        $number->assertSee('type="number"', false)->assertSee('name="type" value="integer"', false)->assertSee('autocomplete="new-password"', false)->assertDontSee('name="clear"', false);
        $this->assertSame([], $this->sent('PUT', '/api/v1/settings/mailApiKey'));
        $again->assertSee('Nothing was changed. The secret is the same as before. Type a new value to replace it.')->assertSee('id="value-error"', false);
    }

    public function test_a_secret_saved_is_in_no_answer_and_a_refusal_puts_nothing_of_it_back(): void
    {
        $value = 'Secret'.bin2hex(random_bytes(10));
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->refuse('PUT', '/api/v1/settings/plugins.mail.key', 400, 'invalidArgument', 'Check the value.', ['value' => 'This is too short.']);
        $this->respond('PUT', '/api/v1/settings/plugins.mail.key', 200, self::setting('plugins.mail.key', null, secret: true));
        $this->respond('GET', '/api/v1/settings/plugins.mail.key', 200, self::setting('plugins.mail.key', null, secret: true));
        $this->respond('PUT', '/api/v1/settings/plugins.mail.port', 200, self::setting('plugins.mail.port', null, secret: true, type: 'integer'));

        $this->patch('/admin/settings/plugins.mail.key', ['type' => 'text', 'value' => $value, 'wasSecret' => '1', 'etag' => self::TAG])->assertRedirect('http://localhost/admin/settings/plugins.mail.key');
        $flashed = $this->sessionNow();
        $page = (string) $this->get('/admin/settings/plugins.mail.key')->assertOk()->getContent();
        $this->patch('/admin/settings/plugins.mail.port', ['type' => 'integer', 'value' => '2525', 'wasSecret' => '1', 'etag' => self::TAG]);
        $after = (string) $this->followingRedirects()->patch('/admin/settings/plugins.mail.key', ['type' => 'text', 'value' => $value, 'wasSecret' => '1', 'etag' => self::TAG])->assertOk()->getContent();

        $sent = $this->sent('PUT', '/api/v1/settings/plugins.mail.key');
        $this->assertSame(['value' => $value], self::bodyOf($sent[0]), 'A secret is sent as typed, and is still a secret.');
        $this->assertSame(['value' => $value], self::bodyOf($sent[1]));
        $this->assertSame(['value' => 2525], self::bodyOf($this->sent('PUT', '/api/v1/settings/plugins.mail.port')[0]), 'A secret whole number goes as a number.');
        $this->assertStringContainsString('This is too short.', $page, 'The refusal is shown at its field.');
        $this->assertSame(['type' => 'text', 'etag' => self::TAG], $flashed['_old_input'] ?? null, 'Read before it is spent: what the refusal puts back is the type and the tag, never the value.');
        $this->assertStringContainsString('data-testid="done">Setting saved</div>', $after, 'The page the save leads to is the one drawn after it.');
        foreach (['the session after the refusal' => (string) json_encode($flashed), 'the page drawn again' => $page, 'the page the save leads to' => $after] as $where => $content) {
            $this->assertFalse(str_contains($content, $value), "The secret is not in {$where}.");
        }
    }

    public function test_clearing_a_secret_is_its_own_tick_and_sends_empty_text_whatever_the_field_holds(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->respond('PUT', '/api/v1/settings/mailApiKey', 200, self::setting('mailApiKey', null, secret: true));
        $this->respond('PUT', '/api/v1/settings/organizationName', 200, self::setting('organizationName', 'A sample place'));

        $this->patch('/admin/settings/mailApiKey', ['type' => 'text', 'value' => 'typed by mistake', 'wasSecret' => '1', 'clear' => '1', 'etag' => self::TAG]);
        $this->patch('/admin/settings/organizationName', ['type' => 'text', 'value' => 'A sample place', 'drawnValue' => 'Another place', 'clear' => '1', 'etag' => self::TAG]);

        $this->assertSame(['value' => ''], self::bodyOf($this->sent('PUT', '/api/v1/settings/mailApiKey')[0]));
        $this->assertSame(['value' => 'A sample place'], self::bodyOf($this->sent('PUT', '/api/v1/settings/organizationName')[0]), 'The tick clears only a secret.');
    }

    public function test_make_secret_is_its_own_form_in_more_behind_a_confirm_and_save_never_makes_a_value_secret(): void
    {
        $value = 'Secret'.bin2hex(random_bytes(10));
        $page = 'http://localhost/admin/settings/organization.name';
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/organization.name', 200, self::setting('organization.name', 'A sample place'));
        $this->respond('GET', '/api/v1/settings/organization.name/neighbors', 200, ['etag' => '"r5e3a163a961535d1bce369dbf44b351d"', 'previous' => null, 'next' => null, 'place' => 1, 'totalSize' => 1, 'totalSizeIsMore' => false, 'inList' => true]);
        $this->refuse('PUT', '/api/v1/settings/organization.name', 400, 'invalidArgument', 'Check the value.', ['value' => 'This is too short.']);
        $this->respond('PUT', '/api/v1/settings/organization.name', 200, self::setting('organization.name', null, secret: true));
        $this->respond('PUT', '/api/v1/settings/organization.name', 200, self::setting('organization.name', 'A sample place'));

        $html = (string) $this->get('/admin/settings/organization.name?'.self::FROM)->assertOk()->getContent();
        $this->post('/admin/settings/organization.name/secret', ['value' => $value, 'etag' => self::TAG, 'from' => '/admin/settings'])->assertRedirect($page.'?'.self::FROM);
        $flashed = (string) json_encode($this->sessionNow());
        $refusal = session('admin.refusal');
        $this->post('/admin/settings/organization.name/secret', ['value' => "{$value}\r\nmore", 'etag' => self::TAG, 'from' => 'https://elsewhere.example.org/'])->assertRedirect($page.'?from=https%3A%2F%2Felsewhere.example.org%2F');
        $saved = session('admin.done');
        $this->patch('/admin/settings/organization.name', ['type' => 'text', 'value' => 'Typed with Enter', 'drawnValue' => 'A sample place', 'secret' => '1', 'etag' => self::TAG])->assertRedirect($page);

        $head = InPlace::part($html, ShowSetting::HEAD);
        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="secretConfirm" data-mh-confirm-action(="")?\s+data-testid="secretConfirm"\s*>\s*<summary class="dropdown-item">Make secret</summary>#', $head);
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="'.preg_quote($page.'/secret?'.self::FROM, '#').'" data-mh-target="'.ShowSetting::DETAILS.'">\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="etag" value="'.preg_quote(e(self::TAG), '#').'">\s*<input type="hidden" name="from" value="/admin/settings">#', $head, 'Its confirm is a form of its own, with the setting\'s tag and where the page was opened from.');
        $this->assertMatchesRegularExpression('#<input type="text" class="form-control" id="secretValue" name="value" value="A sample place"#', $head, 'The value to keep secret is typed in the confirm, filled with the value now.');
        $this->assertStringContainsString('You can\'t undo this.', $head);
        $this->assertMatchesRegularExpression('#data-mh-modal-close(="")?>Go back</a>#', $head);
        $this->assertStringNotContainsString('name="secret"', $html, 'No button or field of the page sends the form as a secret.');
        $this->assertSame('saveOnEnter', DefaultButton::of($html, ShowSetting::FORM_ID)?->getAttribute('data-testid'), 'Enter in a field of the form presses Save\'s twin.');
        $sent = $this->sent('PUT', '/api/v1/settings/organization.name');
        $this->assertSame(['value' => $value, 'secret' => true], self::bodyOf($sent[0]));
        $this->assertSame(self::TAG, $sent[0]->header('If-Match')[0] ?? null);
        $this->assertSame(['value' => "{$value}\nmore", 'secret' => true], self::bodyOf($sent[1]), 'Text is sent with each line ended by a line feed alone.');
        $this->assertSame('Setting saved', $saved, 'An address off the admin screens posted as where the page was opened from leads back to the setting\'s own page, passed on only as a query value its Back does not follow.');
        $this->assertSame(['value' => 'Typed with Enter'], self::bodyOf($sent[2]), 'Save sends no secret, whatever is posted to it.');
        $this->assertFalse(str_contains($flashed, $value), 'What was typed to be kept secret is not put back after a refusal.');
        $this->assertSame('Check the value.', $refusal['message'] ?? null, 'A refusal is the page\'s notice.');
    }

    public function test_make_secret_goes_through_the_dialog_that_confirms_it_is_you_and_its_cancel_puts_nothing_back(): void
    {
        $value = 'Secret'.bin2hex(random_bytes(10));
        $page = 'http://localhost/admin/settings/organization.name';
        $this->signInHolding(...self::ADMIN);
        $this->reauthenticationNeededFor('PUT', '/api/v1/settings/organization.name');
        $this->reauthenticationNeededFor('PUT', '/api/v1/settings/organization.name');
        $this->respond('PUT', '/api/v1/settings/organization.name', 200, self::setting('organization.name', null, secret: true));

        $this->from($page)->post('/admin/settings/organization.name/secret', ['value' => $value, 'etag' => self::TAG])->assertRedirect($page);
        $this->get('/confirm/cancel?state='.urlencode((string) session(Reauthentications::DIALOG_KEY.'.state')))->assertRedirect($page);
        $cancelled = (string) json_encode($this->sessionNow());
        $this->from($page)->post('/admin/settings/organization.name/secret', ['value' => $value, 'etag' => self::TAG])->assertRedirect($page);
        $asked = self::bodyOf($this->sent('POST', '/api/v1/frontendReauthentications')[1]);
        $this->sendAgainAfterTheReauthentication('/admin/settings/organization.name/secret', 'POST')->assertRedirect($page);

        $this->assertFalse(str_contains($cancelled, $value), 'Nothing of the secret is put back after Cancel.');
        $this->assertSame('setSetting', $asked['operationId']);
        $this->assertSame(['settingKey' => 'organization.name'], $asked['pathParameters']);
        $sets = $this->sent('PUT', '/api/v1/settings/organization.name');
        $this->assertCount(3, $sets);
        $this->assertSame(['value' => $value, 'secret' => true], self::bodyOf($sets[2]));
        $this->assertSame('Setting saved', session('admin.done'));
        $this->assertEmpty(session(Reauthentications::SESSION_KEY), 'The form is sent once.');
    }

    public function test_saving_goes_through_the_dialog_that_confirms_it_is_you_and_is_sent_again_once(): void
    {
        $this->signInHolding(...self::ADMIN);
        $page = 'http://localhost/admin/settings/signIn.tokenSeconds';
        $this->reauthenticationNeededFor('PUT', '/api/v1/settings/signIn.tokenSeconds');
        $this->respond('PUT', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 900, type: 'integer'));

        // A browser sends the page's own address, with the list's, as the Referer of its Save.
        $this->from($page.'?'.self::FROM)->patch('/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '900', 'drawnValue' => '600', 'from' => '/admin/settings', 'etag' => self::TAG])
            ->assertRedirect($page.'?'.self::FROM);
        $asked = self::bodyOf($this->sent('POST', '/api/v1/frontendReauthentications')[0]);
        $this->sendAgainAfterTheReauthentication('/admin/settings/signIn.tokenSeconds', 'PATCH')->assertRedirect($page.'?'.self::FROM);

        $this->assertSame('setSetting', $asked['operationId']);
        $this->assertSame(['settingKey' => 'signIn.tokenSeconds'], $asked['pathParameters']);
        $sets = $this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds');
        $this->assertCount(2, $sets);
        $this->assertSame(['value' => 900], self::bodyOf($sets[1]));
        $this->assertSame('Setting saved', session('admin.done'));
        $this->assertEmpty(session(Reauthentications::SESSION_KEY), 'The form is sent once.');
        $this->assertCount(1, $this->sent('POST', '/api/v1/frontendReauthentications/Proo0001/answers'), 'The reauthentication is given once.');
    }

    public function test_cancel_of_the_dialog_puts_what_was_typed_back_for_an_ordinary_setting_and_nothing_for_a_secret(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $this->reauthenticationNeededFor('PUT', '/api/v1/settings/signIn.tokenSeconds');
        $this->reauthenticationNeededFor('PUT', '/api/v1/settings/mailApiKey');
        $this->respond('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600, type: 'integer'));
        $plain = 'http://localhost/admin/settings/signIn.tokenSeconds';
        $hidden = 'http://localhost/admin/settings/mailApiKey';
        $value = 'Secret'.bin2hex(random_bytes(10));

        $this->from($plain)->patch($plain, ['type' => 'integer', 'value' => '900', 'drawnValue' => '600', 'etag' => self::TAG])->assertRedirect($plain);
        $this->get('/confirm/cancel?state='.urlencode((string) session(Reauthentications::DIALOG_KEY.'.state')))->assertRedirect($plain);
        $typedBack = InPlace::part((string) $this->get($plain)->assertOk()->getContent(), ShowSetting::FORM_PART);
        $this->from($hidden)->patch($hidden, ['type' => 'text', 'value' => $value, 'wasSecret' => '1', 'etag' => self::TAG])->assertRedirect($hidden);
        $this->get('/confirm/cancel?state='.urlencode((string) session(Reauthentications::DIALOG_KEY.'.state')))->assertRedirect($hidden);

        $this->assertStringContainsString('value="900"', $typedBack);
        $this->assertFalse(str_contains((string) json_encode($this->sessionNow()), $value), 'Nothing of the secret is put back.');
        $this->assertCount(1, $this->sent('PUT', '/api/v1/settings/mailApiKey'), 'Nothing is sent again.');
    }

    public function test_entries_of_a_setting_kept_by_key_and_stored_encrypted_go_through_the_dialog(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $page = 'http://localhost/admin/settings/importChatTransport';
        $this->respond('GET', '/api/v1/settings/importChatTransport', 200, self::setting('importChatTransport', null, secret: true, type: 'structured', overrides: ['keyed' => true]));
        $this->reauthenticationNeededFor('PATCH', '/api/v1/settings/importChatTransport');
        $this->respond('PATCH', '/api/v1/settings/importChatTransport', 200, self::setting('importChatTransport', null, secret: true, type: 'structured', overrides: ['keyed' => true]));

        $response = $this->get($page)->assertOk();
        $this->from($page)->patch($page, ['patch' => '{"source": null}', 'etag' => self::TAG])->assertRedirect($page);
        $asked = self::bodyOf($this->sent('POST', '/api/v1/frontendReauthentications')[0]);
        $this->sendAgainAfterTheReauthentication('/admin/settings/importChatTransport', 'PATCH')->assertRedirect($page);

        $response->assertSee('data-testid="settingPatch"', false)->assertDontSee('data-testid="settingSet"', false)->assertDontSee('Reset to default')->assertDontSee('Make secret');
        $this->assertSame('changeSetting', $asked['operationId']);
        $patches = $this->sent('PATCH', '/api/v1/settings/importChatTransport');
        $this->assertCount(2, $patches);
        $this->assertSame('{"patch":{"source":null}}', $patches[1]->body());
        $this->assertSame('Setting saved', session('admin.done'));
    }

    public function test_reset_to_default_goes_through_the_dialog_is_sent_once_and_a_refusal_is_the_pages_notice(): void
    {
        $this->signInHolding(...self::ADMIN);
        $page = 'http://localhost/admin/settings/organization.name';
        $this->reauthenticationNeededFor('DELETE', '/api/v1/settings/organization.name');
        $this->respond('DELETE', '/api/v1/settings/organization.name', 200, self::setting('organization.name', null, hasValue: false));
        $this->refuse('DELETE', '/api/v1/settings/backupTransferSeconds', 404, 'notFound', 'There is no such setting.');

        $this->from($page.'?'.self::FROM)->delete($page, ['etag' => self::TAG, 'from' => '/admin/settings'])->assertRedirect($page.'?'.self::FROM);
        $asked = self::bodyOf($this->sent('POST', '/api/v1/frontendReauthentications')[0]);
        $this->sendAgainAfterTheReauthentication('/admin/settings/organization.name', 'DELETE')->assertRedirect($page.'?'.self::FROM);
        // An address off the admin screens posted as where the page was opened from is never gone to: it is passed on only as a query value.
        $this->delete('/admin/settings/backupTransferSeconds', ['etag' => self::TAG, 'from' => 'https://elsewhere.example.org/'])->assertRedirect('http://localhost/admin/settings/backupTransferSeconds?from=https%3A%2F%2Felsewhere.example.org%2F');

        $this->assertSame('clearSetting', $asked['operationId']);
        $this->assertSame(['settingKey' => 'organization.name'], $asked['pathParameters']);
        $this->assertCount(2, $this->sent('DELETE', '/api/v1/settings/organization.name'));
        $this->assertSame('', $this->sent('DELETE', '/api/v1/settings/organization.name')[1]->body());
        $this->assertSame(['code' => 'notFound', 'message' => 'There is no such setting.', 'fields' => []], session('admin.refusal'));
    }

    public function test_an_answer_with_another_state_does_nothing_and_a_refused_request_for_the_dialog_is_shown(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->reauthenticationNeededFor('PUT', '/api/v1/settings/signIn.tokenSeconds');
        $this->refuse('PUT', '/api/v1/settings/backupTransferSeconds', 403, 'reauthenticationNeeded');
        $this->refuse('POST', '/api/v1/frontendReauthentications', 422, 'noReauthenticationAsked', 'This action does not ask you to prove it is you.');

        $this->patch('/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '900', 'drawnValue' => '600', 'etag' => self::TAG]);
        $this->patch('/admin/settings/signIn.tokenSeconds', [Reauthentications::STATE_FIELD => 'notTheState', Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertNotFound()->assertSee('data-testid="nothingWaits"', false);
        $this->assertSame([], $this->sent('POST', '/api/v1/frontendReauthentications/Proo0001/answers'));
        $this->assertCount(1, $this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds'));
        $this->app->make(Session::class)->forget(Reauthentications::SESSION_KEY);

        $this->patch('/admin/settings/backupTransferSeconds', ['type' => 'integer', 'value' => '9', 'drawnValue' => '7', 'etag' => self::TAG])->assertRedirect('http://localhost/admin/settings/backupTransferSeconds');

        $this->assertSame('noReauthenticationAsked', session('admin.refusal')['code'] ?? null);
        $this->assertEmpty(session(Reauthentications::SESSION_KEY));
    }

    public function test_save_in_place_redraws_the_head_and_the_form_and_a_change_made_since_comes_back_with_what_was_typed(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $page = 'http://localhost/admin/settings/signIn.tokenSeconds';
        $newer = '"r4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c"';
        $this->respond('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600, type: 'integer'));
        $this->respond('GET', '/api/v1/settings/signIn.tokenSeconds', 200, [...self::setting('signIn.tokenSeconds', 1200, type: 'integer'), 'etag' => $newer]);
        $this->respond('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 900, type: 'integer'));
        $this->refuse('PUT', '/api/v1/settings/signIn.tokenSeconds', 412, 'changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.');
        $this->respond('PUT', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 900, type: 'integer'));

        $drawn = (string) $this->get($page)->assertOk()->getContent();
        $this->call('PATCH', '/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '900', 'drawnValue' => '600', 'etag' => self::TAG], [], [], InPlace::pressed(ShowSetting::DETAILS, $page))->assertRedirect($page);
        $refused = InPlace::parts((string) $this->get($page, InPlace::read(ShowSetting::DETAILS))->assertOk()->getContent(), ShowSetting::DETAILS);
        $this->call('PATCH', '/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '900', 'drawnValue' => '1200', 'etag' => $newer], [], [], InPlace::pressed(ShowSetting::DETAILS, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ShowSetting::DETAILS))->assertOk()->getContent();

        $this->assertSame(2, substr_count($drawn, '<input type="hidden" name="etag" value="'.e(self::TAG).'">'), 'The form and the box that resets it carry the setting\'s tag.');
        $this->assertSame(self::TAG, $this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds')[0]->header('If-Match')[0] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it.', $refused[ShowSetting::FORM_PART]);
        $this->assertStringContainsString('value="900"', $refused[ShowSetting::FORM_PART], 'What was typed is put back.');
        $this->assertStringContainsString('20 minutes (1,200 seconds)', $refused[ShowSetting::FORM_PART], 'The value now is the setting as it stands.');
        $this->assertStringContainsString('data-mh-record-changed', $refused[ShowSetting::HEAD], 'The head starts with its changes not saved.');
        $parts = InPlace::parts($html, ShowSetting::DETAILS);
        $this->assertStringContainsString('Yes, changed from the default', $parts[ShowSetting::FORM_PART]);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Setting saved</div>', $html);
    }

    public function test_a_save_in_place_that_asks_for_the_dialog_answers_the_page_that_holds_it(): void
    {
        $this->signInHolding(...self::ADMIN);
        $this->organizationIn();
        $page = 'http://localhost/admin/settings/signIn.tokenSeconds';
        $this->reauthenticationNeededFor('PUT', '/api/v1/settings/signIn.tokenSeconds');

        $this->call('PATCH', '/admin/settings/signIn.tokenSeconds', ['type' => 'integer', 'value' => '900', 'drawnValue' => '600', 'etag' => self::TAG], [], [], InPlace::pressed(ShowSetting::DETAILS, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, '/admin/settings/signIn.tokenSeconds');
        $this->respond('GET', '/api/v1/settings/signIn.tokenSeconds', 200, self::setting('signIn.tokenSeconds', 600, type: 'integer'));
        $html = (string) $this->get($page, InPlace::read(ShowSetting::DETAILS))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<dialog[^>]*data-mh-confirm#', $html, 'The script goes to the page that holds the one dialog.');
        $this->assertCount(1, $this->sent('PUT', '/api/v1/settings/signIn.tokenSeconds'));
    }

    public function test_reset_in_place_redraws_the_head_without_reset_and_the_form_with_the_default(): void
    {
        $this->signInHolding(...self::ADMIN);
        $page = 'http://localhost/admin/settings/organization.name';
        $this->respond('DELETE', '/api/v1/settings/organization.name', 200, self::setting('organization.name', null, hasValue: false));

        $this->call('DELETE', '/admin/settings/organization.name', ['etag' => self::TAG], [], [], InPlace::pressed(ShowSetting::DETAILS, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->organizationIn();
        $this->respond('GET', '/api/v1/settings/organization.name', 200, self::setting('organization.name', 'A sample place', hasValue: false));
        $html = (string) $this->get($page, InPlace::read(ShowSetting::DETAILS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowSetting::DETAILS);
        $this->assertStringNotContainsString('unsetConfirm', $parts[ShowSetting::HEAD]);
        $this->assertStringContainsString('No, the default is used', $parts[ShowSetting::FORM_PART]);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Setting cleared</div>', $html);
    }

    public function test_without_the_permission_to_change_settings_save_make_secret_reset_and_the_fields_are_disabled_with_the_kits_words(): void
    {
        $text = function (): void {
            $this->organizationIn();
            $this->respond('GET', '/api/v1/settings/organization.name', 200, self::setting('organization.name', 'A sample place'));
        };
        $this->signInHolding(PermissionKey::SystemSettingView);
        $text();

        $html = (string) $this->get('/admin/settings/organization.name')->assertOk()->getContent();

        $words = preg_quote(NoPermission::WORDS, '#');
        $head = InPlace::part($html, ShowSetting::HEAD);
        $form = InPlace::part($html, ShowSetting::FORM_PART);
        $this->assertMatchesRegularExpression('#<button type="button"[^>]*disabled(="")? title="'.$words.'" data-testid="save">Save#', $head, 'Save is disabled with the kit\'s words.');
        $this->assertMatchesRegularExpression('#disabled[^>]*data-testid="unsetConfirm"[^>]*>.*Reset to default.*'.$words.'#s', $head);
        $this->assertMatchesRegularExpression('#disabled[^>]*data-testid="secretConfirm"[^>]*>.*Make secret.*'.$words.'#s', $head);
        $this->assertStringNotContainsString('<details class="mh-confirm-action" id="secretConfirm"', $head);
        $this->assertMatchesRegularExpression('#<fieldset disabled(="")? class="mb-3" data-testid="settingSet">\s*<div class="form-hint mb-3" id="setNoPermission" data-testid="setNoPermission">'.$words.'</div>#', $form);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="etag" value="[^"]*r9eea4b9bb0ba3900c44bf53df6c5e28f[^"]*">.*<fieldset disabled#s', $form, 'The tag stands outside the disabled fieldset.');
        $this->assertStringContainsString('value="A sample place"', $form);
        // Discard applies only once a field changes, so the kit draws none where the person may change nothing.
        $this->assertControlsDisabledNotLeftOut('/admin/settings/organization.name', [PermissionKey::SystemSettingView], $text, ['discard', 'discardItem']);
        $this->assertControlsDisabledNotLeftOut('/admin/settings/organization.colors', [PermissionKey::SystemSettingView], function (): void {
            $this->organizationIn();
            $this->respond('GET', '/api/v1/settings/organization.colors', 200, self::setting('organization.colors', ['primary' => 'blue'], type: 'structured'));
        }, ['discard', 'discardItem']);
    }

    /**
     * Everything the browser's session holds now, flashed values included.
     *
     * @return array<string, mixed>
     */
    private function sessionNow(): array
    {
        return $this->app->make(Session::class)->all();
    }

    /**
     * A setting as the API answers it.
     *
     * @param  string  $key  Its key.
     * @param  string|int|bool|array<array-key, mixed>|\stdClass|null  $value  Its value, as JSON writes it.
     * @param  bool  $secret  Whether it is a secret.
     * @param  bool  $hasValue  Whether it is set.
     * @param  string  $type  The type it is declared with.
     * @param  array<string, mixed>  $overrides  Fields to change, such as a default that is not the value.
     * @return array<string, mixed>
     */
    private static function setting(string $key, string|int|bool|array|\stdClass|null $value, bool $secret = false, bool $hasValue = true, string $type = 'text', array $overrides = []): array
    {
        return ['etag' => self::TAG, ...['key' => $key, 'secret' => $secret, 'hasValue' => $hasValue, 'type' => $type, 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => $value, 'updatedAt' => $hasValue ? gmdate('Y-m-d\TH:i:s\Z', time() - 3600) : null, 'default' => $secret ? null : $value], ...$overrides];
    }

    /**
     * A message transport as listPlugins answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function transport(string $id, string $name): array
    {
        return PluginAnswers::withSettings([
            'id' => $id,
            'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"', 'name' => $name, 'capability' => 'messageTransportInterface', 'interfaceVersion' => '1', 'accessRuleVersion' => null, 'state' => 'inUse', 'fits' => true, 'unfitReason' => null, 'noDevelopmentMode' => false, 'devMode' => false, 'devModeCredentials' => null,
            'abilities' => ['carriesChat', 'postsToDestinations'], 'settings' => [], 'leastAuthority' => null, 'incomingWebhookUrl' => null, 'listensTo' => [], 'recentFaultCount' => 0,
        ]);
    }

    /**
     * What a browser sends of the page's form as it is drawn: every control that is not disabled, a box only
     * where it is ticked, a text area's line breaks as two characters, by name, as the server reads it.
     *
     * @param  string  $html  The page.
     * @return array<array-key, mixed>
     */
    private static function sentAsDrawn(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById(ShowSetting::FORM_ID);
        self::assertNotNull($form, 'The page draws its form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input[name], select[name], textarea[name]') as $control) {
            $type = strtolower((string) $control->getAttribute('type'));
            if ($control->hasAttribute('disabled') || $control->closest('fieldset[disabled]') !== null || in_array($type, ['file', 'submit', 'button'], true)
                || (in_array($type, ['checkbox', 'radio'], true) && ! $control->hasAttribute('checked'))) {
                continue;
            }
            $value = match (strtolower($control->tagName)) {
                'textarea' => str_replace("\n", "\r\n", (string) $control->textContent),
                'select' => ($control->querySelector('option[selected]') ?? $control->querySelector('option'))?->getAttribute('value') ?? '',
                default => $control->getAttribute('value') ?? '',
            };
            $pairs[] = rawurlencode((string) $control->getAttribute('name')).'='.rawurlencode((string) $value);
        }
        parse_str(implode('&', $pairs), $sent);

        return $sent;
    }
}
