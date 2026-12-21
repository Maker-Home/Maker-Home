<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Plugins;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Plugins\ChangePluginSettings;
use App\Http\Controllers\Admin\Plugins\ShowPlugin;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Illuminate\Contracts\Session\Session;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\DefaultButton;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * A plugin's page as its form (docs/design.md ADM-1, INT-6, SEC-4): under the record head, stepping through the
 * list of plugins as it was filtered, its settings open and saved by the head's Save to the page's own address
 * with the body and the tag of the old form, a key never drawn, kept or put back, Enable, Disable and Test the
 * connection in More as presses of their own, and where the page was opened from carried by every form.
 */
final class PluginPageTest extends IntegrationScreenTestCase
{
    private const string PLUGIN_ID = 'Plug000T';

    private const string PLUGIN_PATH = '/api/v1/plugins/'.self::PLUGIN_ID;

    private const string PAGE = '/admin/plugins/'.self::PLUGIN_ID;

    /** The version tag the plugin is read with. */
    private const string TAG = '"r00000000000000000000000000000071"';

    /** Every permission of the plugins' screens. */
    private const array MANAGES = [
        PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit,
        PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginDisable,
    ];

    /** The list's address, as the page's query carries it. */
    private const string FROM = '/admin/plugins?state=inUse';

    public function test_the_page_is_its_form_under_the_head_and_steps_through_the_list_as_it_was_filtered(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->respond('GET', '/api/v1/plugins', 200, ['items' => [self::plugin()], 'previousCursor' => null, 'nextCursor' => null]);
        $this->scriptPage();
        $this->api->respond('GET', self::PLUGIN_PATH.'/neighbors', 200, self::neighbors());
        $kept = ListUrl::FIELD.'='.rawurlencode(self::FROM);

        $list = (string) $this->get('/admin/plugins?state=inUse')->assertOk()->getContent();
        $response = $this->get(self::PAGE.'?'.$kept)->assertOk();
        $html = (string) $response->getContent();

        self::assertAnAdminPage($response);
        $this->assertStringContainsString('href="'.url(self::PAGE).'?'.$kept.'">Test plugin</a>', $list, 'A row leads to the page with the list\'s address.');
        $this->assertSame(['state' => 'inUse'], $this->onlyCallTo('GET', self::PLUGIN_PATH.'/neighbors')['query'], 'The neighbors are asked under the list\'s filter.');
        $head = InPlace::part($html, 'pluginHead');
        $this->assertStringContainsString('href="'.url('/admin/plugins/Plug000A').'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/plugins/Plug000Z').'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertStringContainsString('data-mh-record-form="'.ShowPlugin::FORM_ID.'"', $head);
        $this->assertSame(1, substr_count($html, 'data-testid="pluginState"'), 'The status is said once, in the head.');
        $this->assertSeeInOrderOf($head, ['data-testid="sectionLinks"', '#pluginManifest', '#pluginSettingsSection', '#faultsList']);
        $form = InPlace::part($html, ShowPlugin::FORM_PART);
        $this->assertMatchesRegularExpression('#<form id="'.ShowPlugin::FORM_ID.'" class="mh-record__form" method="post" action="'.preg_quote(url(self::PAGE).'?'.$kept, '#').'"\s+data-mh-target="'.ShowPlugin::STATE.'"#', $form, 'Save is sent to the page\'s own address, keeping where it was opened from.');
        $this->assertStringContainsString('<input type="hidden" name="'.ListUrl::FIELD.'" value="'.self::FROM.'">', $form, 'The form carries where it was opened from, for the dialog.');
        $this->assertStringContainsString('name="etag" value="'.e(self::TAG).'"', $form);
        $this->assertSeeInOrderOf($form, ['data-testid="sectionSettings"', 'name="settings[senderAddress]"', 'name="settings[apiKey]" value=""', 'You will be asked to confirm it is you.']);
        $this->assertSeeInOrderOf($html, ['data-testid="sectionManifest"', 'id="'.ShowPlugin::FORM_ID.'"', 'data-testid="sectionSettings"', '</form>', 'data-testid="sectionFaults"']);
        $this->assertDoesNotMatchRegularExpression('#>\s*Edit\b#', $html, 'No Edit: the page is the form.');
        $this->assertStringNotContainsString('data-testid="settingsRead"', $html, 'No read-only copy of the fields.');
        foreach (['testForm', 'switchOffForm'] as $press) {
            $this->assertMatchesRegularExpression('#action="[^"]*\?'.preg_quote(e($kept), '#').'"#', $head, $press.' keeps where the page was opened from.');
        }
        $this->assertSame(2, substr_count($head, '<input type="hidden" name="'.ListUrl::FIELD.'" value="'.self::FROM.'">'), 'Test and Disable carry it across the dialog.');
    }

    public function test_opened_with_an_address_off_the_admin_screens_back_alone_leads_to_the_plugins(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptPage();

        $head = InPlace::part((string) $this->get(self::PAGE.'?'.ListUrl::FIELD.'='.rawurlencode('https://elsewhere.example/admin/plugins'))->assertOk()->getContent(), 'pluginHead');

        $this->assertStringContainsString('href="'.url('/admin/plugins').'"', $head, 'Back leads to the list, not to a place the page does not believe.');
        $this->assertStringNotContainsString('href="https://elsewhere.example', $head);
        $this->assertSame([], $this->api->callsTo('GET', self::PLUGIN_PATH.'/neighbors'));
    }

    public function test_save_sends_the_old_body_with_the_pages_tag_keeping_where_it_was_opened_from_and_the_page_sent_as_drawn_sends_nothing(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptPage();
        $this->api->always('GET', self::PLUGIN_PATH.'/neighbors', 200, self::neighbors());
        $page = url(self::PAGE).'?'.ListUrl::FIELD.'='.rawurlencode(self::FROM);
        $html = (string) $this->get($page)->assertOk()->getContent();
        $drawn = self::sentAsDrawn($html);
        $this->api->always('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, self::plugin());

        $this->from($page)->patch(self::PAGE, $drawn)->assertRedirect($page)->assertSessionHas('admin.done', 'Nothing changed');
        $this->assertSame([], $this->api->callsTo('PATCH', self::PLUGIN_PATH.'/settings'), 'The page sent as drawn sends nothing.');
        $changed = $drawn;
        $changed['settings']['batchSize'] = '25';
        $this->from($page)->patch(self::PAGE, $changed)->assertRedirect($page)->assertSessionHas('admin.done', 'Settings saved');

        $sent = $this->onlyCallTo('PATCH', self::PLUGIN_PATH.'/settings');
        $this->assertSame(['settings' => ['batchSize' => 25]], $sent['body']);
        $this->assertSame(self::TAG, $sent['headers']['If-Match'] ?? null);
        $this->assertArrayNotHasKey('clear', $drawn, 'A key\'s tick is drawn unticked.');
        $this->assertSame('', $drawn['settings']['apiKey'] ?? null, 'A key\'s field is drawn empty.');
    }

    public function test_a_key_typed_is_sent_once_and_is_in_no_refusal_page_session_or_answer_after_it(): void
    {
        $key = 'Key'.bin2hex(random_bytes(12));
        $this->holding(...self::MANAGES);
        $this->api->always('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->always('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 400, self::refusal('invalidArgument', 'Some settings need another look.', ['settings.senderAddress' => 'This is not an email address.']));
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, self::plugin());
        $page = url(self::PAGE);
        $form = ['etag' => self::TAG, 'settings' => ['senderAddress' => 'not an address', 'apiKey' => $key], 'drawn' => ['senderAddress' => 'sender@example.org']];

        $this->from($page)->patch(self::PAGE, $form)->assertRedirect($page);
        $refusedSession = (string) json_encode($this->sessionNow());
        $refusedPage = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $inPlace = (string) $this->call('PATCH', self::PAGE, $form, [], [], InPlace::pressed(ShowPlugin::STATE, $page))->getContent();
        $redrawn = (string) $this->get($page, InPlace::read(ShowPlugin::STATE))->assertOk()->getContent();
        $after = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertFalse(str_contains($refusedSession, $key), 'The refusal keeps nothing of the key.');
        $this->assertStringContainsString('"form":"'.ChangePluginSettings::FORM.'"', $refusedSession, 'The refusal is the form\'s, drawn beside it.');
        $this->assertFalse(str_contains($refusedPage, $key), 'The page drawn after the refusal puts nothing of the key back.');
        $this->assertTrue(str_contains($refusedPage, 'value="not an address"') && str_contains($refusedPage, 'This is not an email address.'), 'What else was typed is put back, the field marked.');
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($refusedPage, 'pluginHead'), 'The head says the form holds changes not saved.');
        $this->assertFalse(str_contains($inPlace.$redrawn.$after, $key), 'The key is in no answer after it is saved.');
        $sent = array_map(static fn (array $call): mixed => $call['body'], $this->api->callsTo('PATCH', self::PLUGIN_PATH.'/settings'));
        $this->assertCount(2, $sent);
        $this->assertTrue(($sent[1]['settings']['apiKey'] ?? null) === $key, 'The key typed is sent, once for each Save.');
    }

    public function test_the_dialog_is_drawn_over_the_page_its_cancel_puts_no_key_back_and_the_settings_are_sent_once_after_it_keeping_where_it_was_opened_from(): void
    {
        $key = 'Key'.bin2hex(random_bytes(12));
        $this->holding(...self::MANAGES);
        $page = url(self::PAGE).'?'.ListUrl::FIELD.'='.rawurlencode(self::FROM);
        $this->api->always('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 403, self::reauthenticationNeeded());
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $form = ['etag' => self::TAG, 'settings' => ['apiKey' => $key], ListUrl::FIELD => self::FROM];

        // A browser sends the page's own address, with the list's, as the Referer of its Save.
        $this->from($page)->patch(self::PAGE, $form)->assertRedirect($page);
        $waiting = (string) json_encode($this->sessionNow());
        $this->get('/confirm/cancel?state='.urlencode($this->askedState()))->assertRedirect($page);
        $cancelled = (string) json_encode($this->sessionNow());
        $this->reauthenticationAddressAnswered();
        $this->from($page)->patch(self::PAGE, $form)->assertRedirect($page);
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, self::plugin());
        $this->sendAgainAfterTheReauthentication('PATCH', self::PAGE)->assertRedirect($page)->assertSessionHas('admin.done', 'Settings saved');

        $this->assertFalse(str_contains($waiting, $key), 'The form waits for the dialog with nothing of the key in the clear.');
        $this->assertFalse(str_contains($cancelled, $key), 'Cancel puts nothing of the key back.');
        $sent = $this->api->callsTo('PATCH', self::PLUGIN_PATH.'/settings');
        $this->assertCount(3, $sent, 'Two refused, the one after the dialog sent once.');
        $this->assertTrue(($sent[2]['body']['settings']['apiKey'] ?? null) === $key);
    }

    public function test_a_form_that_holds_a_key_is_sent_as_a_page_and_one_without_in_place(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptPage();
        $withKey = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowPlugin::FORM_PART);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['settings' => [self::setting('batchSize', 'integer', 10)]]));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $withoutKey = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowPlugin::FORM_PART);

        $this->assertMatchesRegularExpression('#<input type="password"[^>]*name="settings\[apiKey\]" value="" autocomplete="new-password"#', $withKey, 'The script sends a form with a password field as a page.');
        $this->assertStringContainsString('name="clear[apiKey]" value="1"', $withKey, 'A key set is removed by its tick.');
        $this->assertStringNotContainsString('name="drawn[apiKey]"', $withKey, 'A key has no drawn value.');
        $this->assertStringNotContainsString('type="password"', $withoutKey);
        $this->assertStringContainsString('data-mh-target="'.ShowPlugin::STATE.'"', $withoutKey, 'A form with no key is sent in place.');
    }

    public function test_enable_acts_at_once_and_disable_asks_first_each_from_more_redrawing_the_form_and_keeping_where_the_page_was_opened_from(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['state' => 'off']));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', self::PLUGIN_PATH.'/neighbors', 200, self::neighbors());
        $kept = ListUrl::FIELD.'='.rawurlencode(self::FROM);
        $off = InPlace::part((string) $this->get(self::PAGE.'?'.$kept)->assertOk()->getContent(), 'pluginHead');
        $this->scriptPage();
        $onPage = (string) $this->get(self::PAGE.'?'.$kept)->assertOk()->getContent();
        $on = InPlace::part($onPage, 'pluginHead');
        $this->api->respond('POST', self::PLUGIN_PATH.'/enable', 200, self::plugin());
        $this->api->respond('POST', self::PLUGIN_PATH.'/disable', 200, self::plugin(['state' => 'off']));
        $page = url(self::PAGE).'?'.$kept;
        $untrusted = url(self::PAGE).'?'.ListUrl::FIELD.'='.rawurlencode('https://elsewhere.example/admin/plugins');

        $this->from($page)->post(self::PAGE.'/enable', ['etag' => self::TAG, ListUrl::FIELD => self::FROM])->assertRedirect($page);
        $this->from(url(self::PAGE))->post(self::PAGE.'/disable', ['etag' => self::TAG, ListUrl::FIELD => 'https://elsewhere.example/admin/plugins'])->assertRedirect($untrusted);

        $this->assertMatchesRegularExpression('#<form method="post" action="[^"]*/enable\?[^"]*" data-mh-target="'.ShowPlugin::STATE.'" data-testid="switchOnForm">#', $off, 'Enable is a form of its own that acts at the first press.');
        $this->assertStringContainsString('class="dropdown-item"', $off);
        $this->assertStringNotContainsString('Disable', $off, 'One plain switch.');
        $this->assertStringContainsString('data-testid="switchOffForm"', $on);
        $this->assertStringContainsString('Disable Test plugin?', $on, 'Disable asks first.');
        $this->assertStringContainsString('data-mh-target="'.ShowPlugin::STATE.'"', $on);
        $this->assertStringContainsString('<form id="'.ShowPlugin::FORM_ID.'"', InPlace::part($onPage, ShowPlugin::FORM_PART), 'A change of state redraws the part that holds the form, with the plugin\'s new tag.');
        $this->assertSame(self::TAG, $this->onlyCallTo('POST', self::PLUGIN_PATH.'/enable')['headers']['If-Match'] ?? null);
        $this->assertSame(self::TAG, $this->onlyCallTo('POST', self::PLUGIN_PATH.'/disable')['headers']['If-Match'] ?? null);
        $this->assertSame([], $this->api->callsTo('PATCH', self::PLUGIN_PATH.'/settings'), 'A switch sends no setting.');
    }

    public function test_the_test_keeps_where_the_page_was_opened_from(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->always('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('POST', self::PLUGIN_PATH.'/test', 200, ['passed' => true, 'detail' => 'The key can send.']);
        $page = url(self::PAGE).'?'.ListUrl::FIELD.'='.rawurlencode(self::FROM);

        $this->from($page)->post(self::PAGE.'/tests', ['idempotencyKey' => 'pageDrawnKey', ListUrl::FIELD => self::FROM])->assertRedirect($page);

        $this->assertCount(1, $this->api->callsTo('POST', self::PLUGIN_PATH.'/test'));
    }

    public function test_enter_in_a_field_presses_the_heads_twin_of_save_and_on_a_page_with_no_save_presses_no_act(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptPage();
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['settings' => [[...self::setting('sandbox', 'boolean', true), 'changeable' => false]]]));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $none = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertSame('saveOnEnter', DefaultButton::of($html, ShowPlugin::FORM_ID)?->getAttribute('data-testid'), 'Enter presses Save\'s twin, not Test, Enable or Disable in More.');
        $this->assertNull(DefaultButton::of($none, ShowPlugin::FORM_ID), 'No Save, no form for Enter to send.');
        $this->assertDoesNotMatchRegularExpression('#<(input(?![^>]*type="hidden")|select|textarea)\b#', InPlace::part($none, 'pluginHead'), 'No act holds a field Enter could be pressed in.');
    }

    public function test_the_sections_are_drawn_and_linked_in_the_order_the_read_gives_them_after_about_this_plugin_and_the_form(): void
    {
        $this->holding(...[...self::MANAGES, PermissionKey::SystemImportRunView]);
        $answer = self::plugin();
        $answer['sections'] = [
            PluginAnswers::section('importRuns', ['pluginId' => self::PLUGIN_ID, 'mayStartRuns' => false, 'mayLinkRecords' => false, 'mayUnlinkRecords' => false, 'maySettleGoneRecords' => false, 'mayRefreshPeople' => false, 'waitingForAPerson' => 0]),
            PluginAnswers::section('details', ['lines' => [['label' => 'Account', 'value' => 'Number 4711', 'at' => null, 'tone' => null]]]),
            ...$answer['sections'],
        ];
        $this->api->respond('GET', self::PLUGIN_PATH, 200, $answer);
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('GET', '/api/v1/importRuns', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertSeeInOrderOf(InPlace::part($html, 'pluginHead'), ['data-testid="sectionLinks"', '#pluginManifest', '#pluginSettingsSection', '#pluginImportRuns', '#pluginDetails', '#faultsList']);
        $this->assertSeeInOrderOf($html, ['data-testid="sectionManifest"', 'data-testid="sectionSettings"', '</form>', 'data-testid="sectionImportRuns"', 'data-testid="sectionFacts"', 'data-testid="sectionFaults"']);
    }

    public function test_a_plugin_with_no_setting_to_change_and_a_person_shown_no_settings_have_no_form_and_no_save(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['settings' => [[...self::setting('sandbox', 'boolean', true), 'changeable' => false]]]));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $none = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->holding(PermissionKey::SystemImportRunView);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, PluginAnswers::without(self::PLUGIN_ID, 'Test plugin', 'importSourceInterface', [
            PluginAnswers::section('importRuns', ['pluginId' => self::PLUGIN_ID, 'mayStartRuns' => false, 'mayLinkRecords' => false, 'mayUnlinkRecords' => false, 'maySettleGoneRecords' => false, 'mayRefreshPeople' => false, 'waitingForAPerson' => 0]),
        ]));
        $this->api->respond('GET', '/api/v1/importRuns', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $runsOnly = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('This plugin has no settings.', $none);
        foreach ([$none, $runsOnly] as $html) {
            $head = InPlace::part($html, 'pluginHead');
            $this->assertStringNotContainsString('<form id="'.ShowPlugin::FORM_ID.'"', $html);
            $this->assertStringNotContainsString('data-testid="save"', $head);
            $this->assertStringNotContainsString('data-mh-record-form', $head);
        }
        $this->assertStringContainsString('data-testid="testForm"', InPlace::part($none, 'pluginHead'), 'Test the connection stays in More.');
        $this->assertStringNotContainsString('data-testid="more"', InPlace::part($runsOnly, 'pluginHead'), 'A person shown no settings is offered no act.');
        $this->assertStringNotContainsString('data-testid="sectionLinks"', InPlace::part($runsOnly, 'pluginHead'), 'One section: no links.');
    }

    public function test_without_each_permission_the_fields_save_and_the_presses_are_drawn_disabled_with_the_kits_words(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->scriptPage();
        $on = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['state' => 'off']));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $off = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $words = preg_quote(NoPermission::WORDS, '#');

        $this->assertStringContainsString('<fieldset disabled data-testid="settingsFields">', $on);
        $this->assertStringContainsString('data-testid="settingsNoPermission">'.NoPermission::WORDS, $on);
        $this->assertMatchesRegularExpression('#<button type="button" [^>]*disabled(="")? title="'.$words.'" data-testid="save">#', InPlace::part($on, 'pluginHead'));
        foreach (['testForm' => $on, 'switchOffForm' => $on, 'switchOnForm' => $off] as $press => $html) {
            $this->assertMatchesRegularExpression('#<button type="button" class="dropdown-item mh-dropdown__off" disabled(="")? title="'.$words.'" data-testid="'.$press.'">#', InPlace::part($html, 'pluginHead'), $press);
        }
        $this->assertStringNotContainsString('data-testid="discard"', $on, 'Discard applies only once a field can change.');
    }

    public function test_a_message_transport_s_channels_are_drawn_in_their_card_with_the_line_on_a_private_one_and_where_more_are_held(): void
    {
        $this->holding(...[...self::MANAGES, PermissionKey::MessagesMessageTransportView]);
        $answer = self::plugin();
        $answer['sections'] = [...$answer['sections'], PluginAnswers::section('destinations', ['pluginId' => self::PLUGIN_ID])];
        $this->api->respond('GET', self::PLUGIN_PATH, 200, $answer);
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('GET', '/api/v1/messageTransports/'.self::PLUGIN_ID.'/destinations', 200, ['items' => [
            ['etag' => '"r3b2a1908f7e6d5c4b3a29180f7e6d5c4"', 'destination' => 'C0001', 'name' => 'general', 'private' => false, 'pinMaxLength' => 250],
            ['etag' => '"r3b2a1908f7e6d5c4b3a29180f7e6d5c5"', 'destination' => 'G0002', 'name' => 'admins', 'private' => true, 'pinMaxLength' => 250],
        ], 'previousCursor' => null, 'nextCursor' => null, 'totalSize' => 2, 'totalSizeIsMore' => true]);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('#pluginDestinations', InPlace::part($html, 'pluginHead'));
        $this->assertStringContainsString('To post to a private channel, invite the app to it in Test plugin.', $html);
        $this->assertStringContainsString('data-testid="destinationsMore">Showing the first 2,000 channels.', $html);
        $this->assertSame(2, substr_count($html, 'data-testid="destination"'));
        $this->assertMatchesRegularExpression('#<td[^>]*>admins</td>\s*<td[^>]*>Yes</td>\s*<td[^>]*>250 characters</td>#', $html);
    }

    public function test_without_the_permission_to_list_them_the_channels_card_is_drawn_with_the_kits_words_and_nothing_is_read(): void
    {
        $this->holding(...self::MANAGES);
        $answer = self::plugin();
        $answer['sections'] = [...$answer['sections'], PluginAnswers::section('destinations', ['pluginId' => self::PLUGIN_ID])];
        $this->api->respond('GET', self::PLUGIN_PATH, 200, $answer);
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="sectionDestinations"', $html);
        $this->assertStringContainsString('data-testid="destinationsNoPermission"', $html);
        $this->assertStringContainsString(NoPermission::WORDS, $html);
        $this->assertStringNotContainsString('data-testid="destination"', $html);
    }

    /**
     * The test plugin's place in the list of plugins as the API answers it: second of three.
     *
     * @return array<string, mixed>
     */
    private static function neighbors(): array
    {
        return [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => 'Plug000A', 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'A sample before'],
            'next' => ['id' => 'Plug000Z', 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'A sample after'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ];
    }

    /**
     * Everything the session holds now.
     *
     * @return array<string, mixed>
     */
    private function sessionNow(): array
    {
        return $this->app->make(Session::class)->all();
    }

    /**
     * Script the plugin's page as it reads the plugin and its faults.
     */
    private function scriptPage(): void
    {
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
    }

    /**
     * Assert that a piece of markup holds each of these, in this order.
     *
     * @param  string  $html  The markup.
     * @param  list<string>  $parts  What it holds, in order.
     */
    private function assertSeeInOrderOf(string $html, array $parts): void
    {
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($html, $part, $at);
            $this->assertNotFalse($found, 'In order: '.$part);
            $at = $found + strlen($part);
        }
    }

    /**
     * One setting as the plugin's settings section answers it.
     *
     * @param  string  $key  Its key.
     * @param  string  $type  Its declared type.
     * @param  string|int|bool|null  $value  Its value; null for a key, which is never answered.
     * @param  bool  $secret  Whether it is a key.
     * @return array<string, mixed>
     */
    private static function setting(string $key, string $type, string|int|bool|null $value, bool $secret = false): array
    {
        return ['key' => $key, 'etag' => '"r'.substr(hash('sha256', $key), 0, 32).'"', 'type' => $type, 'description' => 'The '.$key.'.', 'secret' => $secret, 'isSet' => true, 'value' => $secret ? null : $value, 'changeable' => true];
    }

    /**
     * The test plugin as readPlugin answers it to a person who may see its settings: an address, a key, a
     * whole number and a yes or no.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function plugin(array $overrides = []): array
    {
        return PluginAnswers::withSettings([...[
            'id' => self::PLUGIN_ID,
            'etag' => self::TAG,
            'name' => 'Test plugin',
            'capability' => 'messageTransportInterface',
            'interfaceVersion' => '1.0',
            'accessRuleVersion' => null,
            'state' => 'inUse',
            'fits' => true,
            'unfitReason' => null,
            'noDevelopmentMode' => false, 'devMode' => false, 'devModeCredentials' => null,
            'abilities' => [],
            'settings' => [
                self::setting('senderAddress', 'text', 'sender@example.org'),
                self::setting('apiKey', 'text', null, true),
                self::setting('batchSize', 'integer', 10),
                self::setting('sandbox', 'boolean', true),
            ],
            'leastAuthority' => null,
            'incomingWebhookUrl' => null,
            'listensTo' => [],
            'recentFaultCount' => 0,
        ], ...$overrides]);
    }

    /**
     * What a browser sends of the page's form as it is drawn: every control that is not disabled, a box only
     * where it is ticked, by name, as the server reads it.
     *
     * @param  string  $html  The page.
     * @return array<array-key, mixed>
     */
    private static function sentAsDrawn(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById(ShowPlugin::FORM_ID);
        self::assertNotNull($form, 'The page draws its form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input[name], select[name], textarea[name]') as $control) {
            $type = strtolower((string) $control->getAttribute('type'));
            if ($control->hasAttribute('disabled') || $control->closest('fieldset[disabled]') !== null || in_array($type, ['file', 'submit', 'button'], true)
                || (in_array($type, ['checkbox', 'radio'], true) && ! $control->hasAttribute('checked'))) {
                continue;
            }
            $pairs[] = rawurlencode((string) $control->getAttribute('name')).'='.rawurlencode((string) ($control->getAttribute('value') ?? ''));
        }
        parse_str(implode('&', $pairs), $sent);

        return $sent;
    }
}
