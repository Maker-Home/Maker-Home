<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Plugins;

use App\ApiClient\PermissionKey;
use App\ApiClient\Plugin;
use App\Http\Controllers\Admin\Plugins\ChangePluginSettings;
use App\Http\Controllers\Admin\Plugins\ShowPlugin;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\Reauthentications;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\InPlace;
use Tests\Support\PageCells;
use Tests\Support\PluginAnswers;

/**
 * The plugins screens: the list with its filters and pages, one plugin with its manifest, settings and faults, each
 * form sent as the operation takes it, a secret never drawn back, the dialog that confirms it is you, each refusal in
 * the API's words, and nothing offered to a person without the permission (ADM-4, INT-2, INT-4, INT-6, INT-11, INT-15).
 */
final class PluginsScreenTest extends IntegrationScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    private const string PLUGIN_ID = 'PluginId';

    /** The plugin's fields as its page draws them, for a form sent from that page. */
    private const array DRAWN = ['senderAddress' => 'sender@example.org', 'batchSize' => '10', 'sandbox' => '1'];

    private const string PLUGIN_PATH = '/api/v1/plugins/'.self::PLUGIN_ID;

    public function test_the_list_shows_each_plugin_with_its_capability_state_and_faults_and_pages_on(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->respond('GET', '/api/v1/plugins', 200, ['items' => [self::plugin(), self::plugin(['id' => 'Plug0002', 'etag' => '"r324aea2f4b31bbc320fd8198c156eac1"', 'name' => 'Second sample', 'state' => 'off', 'recentFaultCount' => 3])], 'previousCursor' => null, 'nextCursor' => 'nextPageCursor']);

        $response = $this->get('/admin/plugins?capability=messageTransportInterface&state=inUse');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Plugins', true);
        $response->assertSeeInOrder(['Sample mail', 'Messages', 'bg-success-lt">On</span>', 'Second sample', 'bg-secondary-lt">Off</span>', '3'], false);
        PageCells::assertNoneHolds($response, '1.2');
        $response->assertDontSee('inUse</', false);
        $response->assertSee('href="http://localhost/admin/plugins/'.self::PLUGIN_ID.'?from=%2Fadmin%2Fplugins%3Fcapability%3DmessageTransportInterface%26state%3DinUse"', false);
        $response->assertSee('href="http://localhost/admin/plugins?capability=messageTransportInterface&amp;state=inUse&amp;cursor=nextPageCursor"', false);
        $this->assertSame(['capability' => 'messageTransportInterface', 'state' => 'inUse', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', '/api/v1/plugins')['query']);
    }

    public function test_a_person_who_may_see_only_an_imports_runs_is_offered_plugins_and_listed_the_one_plugin_without_its_status(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemImportRunView);
        $this->api->respond('GET', '/api/v1/plugins', 200, ['items' => [PluginAnswers::without('Plug0009', 'Sample source', 'importSourceInterface', [
            PluginAnswers::section('importRuns', ['pluginId' => 'Plug0009', 'mayStartRuns' => false, 'mayLinkRecords' => false, 'mayUnlinkRecords' => false, 'mayRefreshPeople' => false, 'waitingForAPerson' => 0]),
        ])], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins');

        $response->assertOk();
        self::assertMenuOffers($response, 'Plugins', true);
        $response->assertSee('href="http://localhost/admin/plugins/Plug0009?from=%2Fadmin%2Fplugins"', false)->assertSee('Sample source');
        $response->assertDontSee('data-testid="pluginUnfit"', false)->assertSee('<span class="text-secondary">—</span>', false);
        $this->assertSame(1, substr_count((string) $response->getContent(), 'data-testid="plugin"'));
    }

    public function test_a_plugins_facts_are_drawn_as_a_short_list_after_its_settings(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, PluginAnswers::withSettings(self::flat(), [
            PluginAnswers::section('facts', ['lines' => [
                ['label' => 'Account', 'value' => 'Number 4711', 'at' => null, 'tone' => null],
                ['label' => 'Key', 'value' => 'Not saved yet', 'at' => null, 'tone' => 'warning'],
            ]]),
        ]));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk();

        $response->assertSeeInOrder(['data-testid="sectionManifest"', 'data-testid="sectionSettings"', 'data-testid="sectionFaults"', 'data-testid="sectionFacts"', 'Account', 'Number 4711', 'Key', 'Not saved yet'], false);
        $response->assertSee('<dd class="mb-0 text-warning" data-testid="pluginFact">Not saved yet</dd>', false);
        $response->assertDontSee('Import runs');
    }

    public function test_a_problem_the_plugin_reports_with_its_settings_is_drawn_first_in_its_own_words(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $answer = PluginAnswers::withSettings(self::flat());
        array_unshift($answer['sections'], PluginAnswers::section('problems', ['problems' => [
            ['title' => 'Payouts can\'t be read', 'detail' => 'Turn on Transaction search for the account\'s REST app.', 'since' => null],
        ]]));
        $this->api->respond('GET', self::PLUGIN_PATH, 200, $answer);
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk();

        $response->assertSee('<strong>Payouts can&#039;t be read.</strong> Turn on Transaction search for the account&#039;s REST app.', false);
        $response->assertSeeInOrder(['data-testid="pluginProblem"', 'data-testid="sectionSettings"'], false);
    }

    public function test_a_plugin_whose_files_are_missing_is_listed_with_those_words_and_disable_back_to_the_list(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginDisable);
        $missing = ['id' => 'Plug000M', 'etag' => '"r3923233f9a23cf562450e49f6138696a"', 'name' => 'Gone plugin', 'capability' => null, 'sections' => [], 'filesMissing' => true];
        $this->api->respond('GET', '/api/v1/plugins', 200, ['items' => [$missing], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins')->assertOk();

        $response->assertSee('Its files are missing, so it is not used.')->assertDontSee('href="http://localhost/admin/plugins/Plug000M"', false);
        $response->assertSee('action="http://localhost/admin/plugins/Plug000M/disable"', false)->assertSee('<input type="hidden" name="from" value="list">', false);
    }

    public function test_the_next_page_sends_the_apis_cursor(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->respond('GET', '/api/v1/plugins', 200, ['items' => [self::plugin()], 'previousCursor' => 'previousPageCursor', 'nextCursor' => null]);

        $response = $this->get('/admin/plugins?cursor=nextPageCursor');

        $response->assertOk()->assertSee('<span class="page-link">Next page</span>', false);
        $this->assertSame(['cursor' => 'nextPageCursor', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', '/api/v1/plugins')['query']);
    }

    public function test_a_person_without_the_permission_is_not_offered_the_screen_and_is_shown_the_apis_refusal(): void
    {
        $this->holding();
        $this->api->respond('GET', '/api/v1/plugins', 403, self::refusal('permissionMissing', 'You may not see the plugins.'));

        $response = $this->get('/admin/plugins');

        $response->assertForbidden()->assertSee('You may not see the plugins.')->assertSee('data-testid="refusal"', false);
        self::assertMenuOffers($response, 'Plugins', false);
        self::assertAnAdminPage($response);
    }

    public function test_one_plugin_shows_its_manifest_its_settings_without_a_secret_and_its_faults(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable, PermissionKey::SystemLogEntryView);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [[
            'id' => 'FaultId0',
            'etag' => '"r2761e0f5f9f6a3f8fc32d8e5f0e66a6b"', 'at' => self::at('-1 day'), 'type' => 'timedOut', 'action' => 'messageTransportInterface.selfTest', 'summary' => 'The outside system did not answer in time.', 'detail' => "App\\Contracts\\Capabilities\\PluginTimedOut: The outside system did not answer in time.\nLimit: 30 seconds", 'requestId' => 'request-1',
        ]], 'previousCursor' => null, 'nextCursor' => 'faultsCursor']);

        $response = $this->get('/admin/plugins/'.self::PLUGIN_ID);

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSee('A key that can only send mail.');
        $response->assertSee('https://server.mh.test/api/v1/plugins/'.self::PLUGIN_ID.'/incomingWebhooks');
        $response->assertSee('Bounce reports')->assertDontSee('message.bounced')->assertDontSee('bounceReports<', false);
        $response->assertSee('name="settings[senderAddress]" value="sender@example.org"', false);
        $response->assertSee('name="settings[apiKey]" value=""', false)->assertDontSee('data-mh-modal-body', false);
        $response->assertSee('Saved. Type a new one to replace it, or leave it to keep it.');
        $response->assertSee('<label class="form-label" for="setting0">Sender address</label>', false);
        $response->assertSeeInOrder([self::shown('-1 day'), 'Timed out', 'The outside system did not answer in time.', 'Messages, self test', '<summary>Show</summary>', 'App\Contracts\Capabilities\PluginTimedOut: The outside system did not answer in time.', 'request-1'], false);
        $response->assertSee('href="http://localhost/admin/log?requestId=request-1"', false);
        $response->assertSee('href="http://localhost/admin/plugins/'.self::PLUGIN_ID.'?cursor=faultsCursor"', false);
        $response->assertSee('data-testid="switchOffForm"', false)->assertSee('data-testid="testForm"', false);
    }

    public function test_a_fault_and_the_abilities_are_drawn_in_plain_words_and_the_page_never_names_an_interface(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['abilities' => ['carriesChat', 'postsToDestinations']]));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [
            ['id' => 'Faul0002', 'etag' => '"r9d216a47ee7434b1242aacd013c1ac7f"', 'at' => self::at('-2 hours'), 'type' => 'threw', 'action' => 'messageTransportInterface.send', 'summary' => 'It threw RuntimeException.', 'detail' => 'RuntimeException: The scripted plugin was told to throw.', 'requestId' => 'request-2'],
            ['id' => 'Faul0003', 'etag' => '"r0314293694ec19d415136f48bf9180c1"', 'at' => self::at('-3 hours'), 'type' => 'nonsense', 'action' => 'calendarInterface.publishListing', 'summary' => 'A value it answered breaks its contract.', 'detail' => null, 'requestId' => null],
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::PLUGIN_ID);

        $response->assertOk()->assertSeeInOrder(['Sends chat messages', 'Posts to a shared channel or a mailing list']);
        $response->assertSeeInOrder(['It threw RuntimeException.', 'Messages, send', '<summary>Show</summary>', 'RuntimeException: The scripted plugin was told to throw.', 'request-2'], false);
        $rows = explode('<tr', (string) $response->getContent());
        $second = (string) array_values(array_filter($rows, static fn (string $row): bool => str_contains($row, 'A value it answered breaks its contract.')))[0];
        $first = (string) array_values(array_filter($rows, static fn (string $row): bool => str_contains($row, 'It threw RuntimeException.')))[0];
        $this->assertStringContainsString('<summary>Show</summary>', $first);
        $this->assertStringNotContainsString('<summary>Show</summary>', $second, 'A problem with no detail has nothing behind Show.');
        $this->assertMatchesRegularExpression('#Invalid response<div class="small text-secondary text-break">A value it answered breaks its contract.</div></td>\s*<td[^>]*>Calendar, publish listing</td>\s*<td[^>]*>\s*<span class="text-secondary">None</span>\s*</td>\s*<td[^>]*>\s*<span class="text-secondary">None</span>#', $second);
        $this->assertStringNotContainsString('Interface', str_replace(route('admin.pluginInterfaces'), '', (string) $response->getContent()), 'No screen shows the word interface (D204), but the menu\'s way to the Plugin interfaces page (`docs/reference/pluginsAndHooks.md`).');
    }

    public function test_a_plugin_that_does_not_fit_says_so_with_the_apis_reason_on_its_page_and_in_the_list(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $unfit = self::plugin(['fits' => false, 'unfitReason' => 'It was built for another version of this server, and cannot be used until it is updated.']);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, $unfit);
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('GET', '/api/v1/plugins', 200, ['items' => [$unfit, self::plugin(['id' => 'Plug0002', 'etag' => '"r324aea2f4b31bbc320fd8198c156eac1"', 'name' => 'Second sample'])], 'previousCursor' => null, 'nextCursor' => null]);

        $page = $this->get('/admin/plugins/'.self::PLUGIN_ID);
        $list = $this->get('/admin/plugins');

        $page->assertOk()->assertSee('data-testid="pluginUnfit"', false)->assertSee('Not used')->assertDontSee('No dev mode')->assertDontSee('data-testid="pluginState"', false);
        $page->assertSeeInOrder(['data-testid="unfitReason">', 'This plugin is not being used here.', 'It was built for another version of this server, and cannot be used until it is updated.</div>'], false);
        $page->assertDontSee('Does not fit')->assertDontSee('handed to nothing');
        $list->assertOk();
        $this->assertSame(1, substr_count((string) $list->getContent(), 'data-testid="pluginUnfit"'), 'Only the plugin that does not fit is marked.');
        $list->assertSee('title="It was built for another version of this server, and cannot be used until it is updated."', false);
        foreach ([$page, $list] as $shown) {
            foreach (['handed to nothing', 'does not fit', 'Does not fit', 'whatever its state says', 'fake plugins'] as $jargon) {
                $shown->assertDontSee($jargon);
            }
        }
    }

    public function test_a_plugin_held_back_on_a_development_site_says_it_has_no_dev_mode_on_its_page_and_in_the_list(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $reason = 'No dev mode available. This plugin\'s developer did not give it a mode for development sites, so it is not used on this one. On a real server it is used as its state says.';
        $held = self::plugin(['fits' => false, 'unfitReason' => $reason, 'noDevelopmentMode' => true]);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, $held);
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('GET', '/api/v1/plugins', 200, ['items' => [$held], 'previousCursor' => null, 'nextCursor' => null]);

        $page = $this->get('/admin/plugins/'.self::PLUGIN_ID);
        $list = $this->get('/admin/plugins');

        $page->assertOk()->assertSeeInOrder(['data-testid="pluginUnfit"', 'No dev mode', 'data-testid="unfitReason"', 'This plugin is not being used here.', 'No dev mode available.'], false);
        $list->assertOk()->assertSeeInOrder(['data-testid="pluginUnfit"', 'No dev mode'], false)->assertDontSee('Not used');
    }

    public function test_a_plugin_in_its_dev_mode_says_so_and_its_form_does_not_offer_the_setting_the_site_decides(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $settings = self::flat()['settings'];
        $settings[3] = [...$settings[3], 'description' => 'Every call goes to the company\'s sandbox.', 'changeable' => false];
        $plugin = self::plugin(['devMode' => true, 'settings' => $settings]);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, $plugin);
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('GET', '/api/v1/plugins', 200, ['items' => [$plugin], 'previousCursor' => null, 'nextCursor' => null]);

        $page = $this->get('/admin/plugins/'.self::PLUGIN_ID);
        $list = $this->get('/admin/plugins');

        $page->assertOk()->assertSee('data-testid="settingsFields"', false)
            ->assertSeeInOrder(['data-testid="pluginDevMode"', '<strong>Dev mode:</strong> Every call goes to the company&#039;s sandbox.', 'data-testid="settingsFields"'], false)->assertDontSee('test account')
            ->assertSee('data-key="batchSize"', false)->assertDontSee('data-key="sandbox"', false)->assertDontSee('No dev mode');
        $list->assertOk()->assertSeeInOrder(['data-testid="pluginSiteUse"', 'Dev mode'], false)->assertDontSee('No dev mode');
    }

    public function test_an_import_source_in_its_dev_mode_says_it_only_reads(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $plugin = self::plugin(['capability' => 'importSourceInterface', 'devMode' => true]);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, $plugin);
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('GET', '/api/v1/plugins', 200, ['items' => [$plugin], 'previousCursor' => null, 'nextCursor' => null]);

        $page = $this->get('/admin/plugins/'.self::PLUGIN_ID);
        $list = $this->get('/admin/plugins');

        $page->assertOk()->assertSeeInOrder(['data-testid="pluginDevMode"', '<strong>Dev mode:</strong> It only reads, and changes nothing at the outside system.'], false)->assertDontSee('test account');
        $list->assertOk()->assertSeeInOrder(['data-testid="pluginSiteUse"', 'Dev mode'], false);
    }

    public function test_a_plugin_kept_by_the_credentials_given_shows_its_manifests_words_above_the_form(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $words = 'Give this plugin only the bot token and the signing secret of a workspace kept for testing.';
        $plugin = self::plugin(['devMode' => true, 'devModeCredentials' => $words]);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, $plugin);
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('GET', '/api/v1/plugins', 200, ['items' => [$plugin], 'previousCursor' => null, 'nextCursor' => null]);

        $page = $this->get('/admin/plugins/'.self::PLUGIN_ID);
        $list = $this->get('/admin/plugins');

        $page->assertOk()->assertSeeInOrder(['data-testid="pluginDevMode"', '<strong>Dev mode:</strong> '.$words, 'data-testid="settingsFields"', 'data-key="sandbox"'], false)->assertDontSee('test account');
        $list->assertOk()->assertSeeInOrder(['data-testid="pluginSiteUse"', 'Dev mode'], false);
    }

    public function test_a_plugin_used_as_on_any_site_says_nothing_of_the_site(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk()->assertDontSee('pluginSiteUse', false)->assertDontSee('pluginDevMode', false)->assertSeeInOrder(['data-testid="settingsFields"', 'Sandbox'], false);
    }

    public function test_a_setting_the_site_decides_is_never_sent_even_if_a_form_carries_it(): void
    {
        $settings = self::flat()['settings'];
        $settings[3] = [...$settings[3], 'value' => true, 'changeable' => false];
        $plugin = Plugin::fromArray(self::plugin(['devMode' => true, 'settings' => $settings]));

        $this->assertSame(['batchSize' => 12], ChangePluginSettings::changes($plugin, ['batchSize' => '12', 'sandbox' => '0'], ['batchSize' => '10', 'sandbox' => '1']));
    }

    public function test_a_plugin_that_fits_is_not_marked(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::PLUGIN_ID);

        $response->assertOk()->assertDontSee('data-testid="pluginUnfit"', false)->assertDontSee('data-testid="unfitReason"', false);
    }

    public function test_a_person_who_may_only_look_is_drawn_the_settings_and_save_and_the_actions_disabled(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::PLUGIN_ID);
        $html = (string) $response->getContent();

        $response->assertOk()->assertSee('<fieldset disabled data-testid="settingsFields">', false)->assertSee('data-testid="settingsNoPermission">'.NoPermission::WORDS, false);
        $this->assertMatchesRegularExpression('/<input type="password"[^>]*name="settings\[apiKey\]" value=""/', $html);
        $this->assertDoesNotMatchRegularExpression('/<(form|details) [^>]*data-testid="(testForm|switchOffForm)"/', $html);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="save">/', $html);
        foreach (['switchOffForm', 'testForm'] as $control) {
            $this->assertMatchesRegularExpression(self::disabledItem($control), InPlace::part($html, 'pluginHead'), $control);
        }
    }

    public function test_the_pages_of_the_plugins_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        $script = function (): void {
            $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
            $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [[
                'id' => 'FaultId0',
                'etag' => '"r2761e0f5f9f6a3f8fc32d8e5f0e66a6b"', 'at' => self::at('-1 day'), 'type' => 'timedOut', 'action' => 'messageTransportInterface.selfTest', 'summary' => 'The outside system did not answer in time.', 'detail' => null, 'requestId' => 'request-1',
            ]], 'previousCursor' => null, 'nextCursor' => null]);
        };

        $this->assertControlsDisabledNotLeftOut('/admin/plugins/'.self::PLUGIN_ID, [PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView], $script, ['discard', 'discardItem']);

        $script();
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="faultRequest">request-1/', (string) $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk()->getContent(), 'Without the permission to read the log, the request is drawn disabled with the kit\'s sentence.');
    }

    public function test_a_plugin_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->respond('GET', self::PLUGIN_PATH, 404, self::refusal('notFound', 'There is no such plugin.'));

        $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertNotFound()->assertSee('There is no such plugin.');
    }

    public function test_saving_sends_only_what_changed_and_a_secret_only_when_typed(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, self::plugin());

        $response = $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['senderAddress' => 'sender@example.org', 'apiKey' => 'a new secret', 'batchSize' => '25', 'sandbox' => '0'], 'drawn' => self::DRAWN]);

        $response->assertRedirect('http://localhost/admin/plugins/'.self::PLUGIN_ID)->assertSessionMissing('_old_input');
        $this->assertSame(['settings' => ['apiKey' => 'a new secret', 'batchSize' => 25, 'sandbox' => false]], $this->onlyCallTo('PATCH', self::PLUGIN_PATH.'/settings')['body']);
    }

    public function test_a_setting_with_no_value_yet_is_drawn_and_sent_in_its_type_with_its_description(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $unset = self::plugin(['settings' => [
            ['key' => 'accountId', 'etag' => '"rbda7f572a20a69e0dc496c6ab0e4fd46"', 'type' => 'integer', 'description' => 'The number of the account at the outside system.', 'secret' => false, 'hasValue' => false, 'value' => null, 'default' => null, 'changeable' => true],
            ['key' => 'sandbox', 'etag' => '"rf9bc6c038f2b852ecdc81bf6cdf987d9"', 'type' => 'boolean', 'description' => 'Whether calls go to the test sandbox.', 'secret' => false, 'hasValue' => false, 'value' => null, 'default' => null, 'changeable' => true],
        ]]);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, $unset);
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, $unset);

        $page = $this->get('/admin/plugins/'.self::PLUGIN_ID);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, $unset);
        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['accountId' => '271828', 'sandbox' => '1'], 'drawn' => ['accountId' => '', 'sandbox' => '']]);

        $page->assertOk()->assertSee('The number of the account at the outside system.')->assertSee('Whether calls go to the test sandbox.');
        $page->assertSee('<input type="number" class="form-control" id="setting0" name="settings[accountId]" value="" step="1"', false)->assertSee('<input type="hidden" name="drawn[sandbox]" value="">', false);
        $this->assertSame(['settings' => ['accountId' => 271828, 'sandbox' => true]], $this->onlyCallTo('PATCH', self::PLUGIN_PATH.'/settings')['body']);
    }

    public function test_each_field_is_drawn_by_its_declared_type_with_its_description_and_a_secret_stays_out_of_the_password_store(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['settings' => self::unsetSettings()]));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk();

        $page = (string) $response->getContent();
        $this->assertMatchesRegularExpression('#<input type="number" class="form-control" id="setting0" name="settings\[accountId\]" value="" step="1"#', $page);
        $this->assertMatchesRegularExpression('#<input type="hidden" name="drawn\[sandbox\]" value="">\s*<fieldset class="mh-choices mb-3">\s*<legend class="form-label">Sandbox</legend>#', $page);
        $this->assertMatchesRegularExpression('#<input type="radio" id="setting1-0" name="settings\[sandbox\]" value=""\s+checked[^>]*>\s*<span>Not set</span>#', $page);
        $this->assertMatchesRegularExpression('#<input type="radio" id="setting1-1" name="settings\[sandbox\]" value="1"[^>]*>\s*<span>Yes</span>#', $page);
        $this->assertMatchesRegularExpression('#<input type="radio" id="setting1-2" name="settings\[sandbox\]" value="0"[^>]*>\s*<span>No</span>#', $page);
        $this->assertStringNotContainsString('<select', $page, 'A yes or no is plain choices, not a dropdown.');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="drawn\[accountId\]" value="">#', $page);
        $this->assertDoesNotMatchRegularExpression('#name="drawn\[apiKey\]"#', $page, 'A secret is never drawn.');
        $this->assertMatchesRegularExpression('#<input type="number" class="form-control" id="setting2" name="settings\[rate\]" value="" step="any"#', $page);
        $response->assertSee('type="url"', false)->assertSee('The account at the source.')->assertSee('Whether calls go to the sandbox.');
        $response->assertSee('name="settings[apiKey]" value="" autocomplete="new-password"', false)->assertSee('name="clear[apiKey]" value="1"', false);
        self::assertAnAdminPage($response);
    }

    public function test_an_integer_and_a_boolean_with_no_value_yet_are_given_their_first_as_their_declared_types(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['settings' => self::unsetSettings()]));
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, self::plugin());

        $drawn = ['accountId' => '', 'sandbox' => '', 'rate' => '', 'webhookUrl' => ''];
        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['accountId' => '12345', 'sandbox' => '1', 'rate' => '2.5', 'webhookUrl' => 'https://source.example.org/', 'apiKey' => ''], 'drawn' => $drawn]);
        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['accountId' => '', 'sandbox' => '', 'rate' => '', 'webhookUrl' => '', 'apiKey' => ''], 'drawn' => $drawn]);

        $sent = $this->api->callsTo('PATCH', self::PLUGIN_PATH.'/settings');
        $this->assertCount(1, $sent, 'A form left as it is sends nothing, and a yes or no left not set stays unset.');
        $this->assertSame(['settings' => ['accountId' => 12345, 'sandbox' => true, 'rate' => 2.5, 'webhookUrl' => 'https://source.example.org/']], $sent[0]['body']);
    }

    public function test_a_value_changed_by_someone_else_since_the_page_was_drawn_is_not_put_back(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $changedMeanwhile = self::plugin(['settings' => [
            ['key' => 'senderAddress', 'etag' => '"rdf8e4aaf1c853fcf6e635e328cc6fb8b"', 'type' => 'text', 'description' => 'The address mail is sent from.', 'secret' => false, 'hasValue' => true, 'value' => 'another@example.org', 'default' => null, 'changeable' => true],
            ['key' => 'apiKey', 'etag' => '"r67cdd8d17de8fb60d18b904e4d5741e7"', 'type' => 'text', 'description' => 'The key the outside system gave.', 'secret' => true, 'hasValue' => true, 'value' => null, 'default' => null, 'changeable' => true],
            ['key' => 'batchSize', 'etag' => '"rd4edd2d0d9b2b8e68bf230c7cd9308b5"', 'type' => 'integer', 'description' => 'How many messages go in one call.', 'secret' => false, 'hasValue' => true, 'value' => 10, 'default' => null, 'changeable' => true],
            ['key' => 'sandbox', 'etag' => '"rf9bc6c038f2b852ecdc81bf6cdf987d9"', 'type' => 'boolean', 'description' => 'Whether mail goes to the outside system\'s test sandbox.', 'secret' => false, 'hasValue' => true, 'value' => false, 'default' => null, 'changeable' => true],
        ]]);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, $changedMeanwhile);
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, $changedMeanwhile);

        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['senderAddress' => 'sender@example.org', 'apiKey' => '', 'batchSize' => '20', 'sandbox' => '1'], 'drawn' => self::DRAWN]);

        $this->assertSame(['settings' => ['batchSize' => 20]], $this->onlyCallTo('PATCH', self::PLUGIN_PATH.'/settings')['body']);
    }

    public function test_a_yes_or_no_never_set_can_be_given_no_and_one_set_can_be_put_back_to_not_set(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['settings' => self::unsetSettings()]));
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, self::plugin());
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, self::plugin());

        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['sandbox' => '0'], 'drawn' => ['sandbox' => '']]);
        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['sandbox' => ''], 'drawn' => ['sandbox' => '1']]);

        $sent = array_map(static fn (array $call): mixed => $call['body'], $this->api->callsTo('PATCH', self::PLUGIN_PATH.'/settings'));
        $this->assertSame([['settings' => ['sandbox' => false]], ['settings' => ['sandbox' => null]]], $sent);
    }

    public function test_a_secret_is_sent_as_its_declared_type_and_a_whole_number_too_long_to_hold_as_typed(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $settings = [
            ['key' => 'pin', 'etag' => '"r3648233ac41e7b147350314bf8b7da34"', 'type' => 'integer', 'description' => 'The account\'s number, kept secret.', 'secret' => true, 'hasValue' => false, 'value' => null, 'default' => null, 'changeable' => true],
            ['key' => 'batchSize', 'etag' => '"rd4edd2d0d9b2b8e68bf230c7cd9308b5"', 'type' => 'integer', 'description' => 'How many messages go in one call.', 'secret' => false, 'hasValue' => true, 'value' => 10, 'default' => null, 'changeable' => true],
        ];
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['settings' => $settings]));
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, self::plugin(['settings' => $settings]));
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['settings' => $settings]));
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 400, self::refusal('invalidArgument', 'Some settings need another look.', ['settings.batchSize' => 'This must be a whole number.']));

        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['pin' => '4711', 'batchSize' => '10'], 'drawn' => ['batchSize' => '10']]);
        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['pin' => '', 'batchSize' => '12345678901234567890'], 'drawn' => ['batchSize' => '10']]);

        $sent = $this->api->callsTo('PATCH', self::PLUGIN_PATH.'/settings');
        $this->assertSame(['settings' => ['pin' => 4711]], $sent[0]['body']);
        $this->assertSame(['settings' => ['batchSize' => '12345678901234567890']], $sent[1]['body']);
    }

    public function test_a_saved_secret_is_drawn_empty_behind_a_masked_placeholder_and_an_unset_one_with_none(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['settings' => [
            ['key' => 'apiKey', 'etag' => '"r67cdd8d17de8fb60d18b904e4d5741e7"', 'type' => 'text', 'description' => 'The key the outside system gave.', 'secret' => true, 'hasValue' => true, 'value' => null, 'default' => null, 'changeable' => true],
            ['key' => 'pin', 'etag' => '"r3648233ac41e7b147350314bf8b7da34"', 'type' => 'integer', 'description' => 'The account\'s number, kept secret.', 'secret' => true, 'hasValue' => false, 'value' => null, 'default' => null, 'changeable' => true],
        ]]));

        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::PLUGIN_ID);

        $response->assertOk();
        $response->assertSee('name="settings[apiKey]" value="" autocomplete="new-password" placeholder="••••••••"', false);
        $response->assertSee('The key the outside system gave. Saved. Type a new one to replace it, or leave it to keep it.');
        $response->assertSee('name="settings[pin]" value="" autocomplete="new-password" aria-describedby', false);
        $response->assertSee('The account&#039;s number, kept secret. Not set yet.', false);
    }

    public function test_a_declared_default_is_drawn_as_the_fields_placeholder_and_as_a_yes_or_nos_empty_choice(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['settings' => [
            ['key' => 'batchSize', 'etag' => '"rd4edd2d0d9b2b8e68bf230c7cd9308b5"', 'type' => 'integer', 'description' => 'How many messages go in one call.', 'secret' => false, 'hasValue' => false, 'value' => null, 'default' => 7, 'changeable' => true],
            ['key' => 'senderAddress', 'etag' => '"rdf8e4aaf1c853fcf6e635e328cc6fb8b"', 'type' => 'text', 'description' => 'The address mail is sent from.', 'secret' => false, 'hasValue' => false, 'value' => null, 'default' => null, 'changeable' => true],
            ['key' => 'sandbox', 'etag' => '"rf9bc6c038f2b852ecdc81bf6cdf987d9"', 'type' => 'boolean', 'description' => 'Whether calls go to the sandbox.', 'secret' => false, 'hasValue' => false, 'value' => null, 'default' => true, 'changeable' => true],
        ]]));

        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::PLUGIN_ID);

        $response->assertOk();
        $response->assertSee('placeholder="7"', false);
        $response->assertSee('How many messages go in one call.')->assertDontSee('How many messages go in one call. Not set yet.');
        $response->assertSee('The address mail is sent from. Not set yet.');
        $response->assertSee('Default (Yes)')->assertDontSee('>Not set<', false);
    }

    public function test_a_secret_is_cleared_only_by_its_tick_and_an_emptied_field_leaves_it_as_it_is(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, self::plugin());

        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['apiKey' => ''], 'clear' => ['apiKey' => '1']]);

        $this->assertSame(['settings' => ['apiKey' => null]], $this->onlyCallTo('PATCH', self::PLUGIN_PATH.'/settings')['body']);
    }

    public function test_an_empty_secret_is_left_as_it_is_and_nothing_changed_sends_nothing(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());

        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['senderAddress' => 'sender@example.org', 'apiKey' => '', 'batchSize' => '10', 'sandbox' => '1'], 'drawn' => self::DRAWN])
            ->assertRedirect('http://localhost/admin/plugins/'.self::PLUGIN_ID)
            ->assertSessionHas('admin.done', 'Nothing changed');
        $this->assertSame([], $this->api->callsTo('PATCH', self::PLUGIN_PATH.'/settings'));
    }

    public function test_a_refused_setting_is_marked_on_its_field_and_the_secret_is_not_kept(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 400, self::refusal('invalidArgument', 'Some settings need another look.', ['settings.senderAddress' => 'This is not an email address.']));

        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['senderAddress' => 'not an address', 'apiKey' => 'typed secret'], 'drawn' => self::DRAWN])
            ->assertRedirect('http://localhost/admin/plugins/'.self::PLUGIN_ID)
            ->assertSessionHas('_old_input', ['settings' => ['senderAddress' => 'not an address'], 'etag' => self::TAG])
            ->assertSessionHas('admin.refusal.form', ChangePluginSettings::FORM);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $page = $this->get('/admin/plugins/'.self::PLUGIN_ID);

        $page->assertSee('Some settings need another look.')->assertSee('This is not an email address.');
        $page->assertSee('class="form-control is-invalid" id="setting0" name="settings[senderAddress]" value="not an address"', false);
        $page->assertDontSee('typed secret');
    }

    public function test_saving_that_asks_for_a_reauthentication_draws_the_dialog_and_sends_the_kept_settings_once_it_is_given(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();

        $asked = $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, 'settings' => ['apiKey' => 'a new secret']]);

        $asked->assertRedirect();
        $state = $this->askedState();
        $this->assertSame([
            'operationId' => 'changePluginSettings',
            'pathParameters' => ['pluginId' => self::PLUGIN_ID],
        ], $this->onlyCallTo('POST', '/api/v1/frontendReauthentications')['body']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{32}$/', $state);
        $this->assertStringNotContainsString('a new secret', (string) json_encode(session(Reauthentications::DIALOG_KEY)), 'The typed secret is never in the dialog.');
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, self::plugin());

        $this->sendAgainAfterTheReauthentication('PATCH', '/admin/plugins/'.self::PLUGIN_ID)
            ->assertRedirect('http://localhost/admin/plugins/'.self::PLUGIN_ID)
            ->assertSessionHas('admin.done', 'Settings saved');
        $sent = $this->api->callsTo('PATCH', self::PLUGIN_PATH.'/settings');
        $this->assertCount(2, $sent);
        $this->assertSame(['settings' => ['apiKey' => 'a new secret']], $sent[1]['body']);

        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, Reauthentications::STATE_FIELD => $state])
            ->assertStatus(409);
        $this->assertCount(2, $this->api->callsTo('PATCH', self::PLUGIN_PATH.'/settings'));
    }

    public function test_an_answer_this_browser_did_not_ask_for_is_not_found(): void
    {
        $this->holding(PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable);

        $this->patch('/admin/plugins/'.self::PLUGIN_ID, ['etag' => self::TAG, Reauthentications::STATE_FIELD => str_repeat('ab', 16), Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])->assertNotFound();
        $this->assertSame([], $this->api->callsTo('PATCH', self::PLUGIN_PATH.'/settings'));
    }

    public function test_changing_the_state_asks_for_a_reauthentication_and_finishes_with_the_kept_state(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH.'/enable', 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();

        $this->post('/admin/plugins/'.self::PLUGIN_ID.'/enable', ['etag' => self::TAG])
            ->assertRedirect();
        $this->api->respond('POST', self::PLUGIN_PATH.'/enable', 200, self::plugin(['state' => 'inUse']));

        $this->sendAgainAfterTheReauthentication('POST', '/admin/plugins/'.self::PLUGIN_ID.'/enable')
            ->assertSessionMissing('admin.done');
        $this->assertCount(2, $this->api->callsTo('POST', self::PLUGIN_PATH.'/enable'));
        $this->assertSame([], $this->api->callsTo('POST', self::PLUGIN_PATH.'/disable'));
    }

    public function test_a_state_the_api_refuses_is_shown_in_its_words(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH.'/disable', 409, self::refusal('stillDependedOn', 'Something still depends on this plugin.'));

        $this->post('/admin/plugins/'.self::PLUGIN_ID.'/disable', ['etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/plugins/'.self::PLUGIN_ID)
            ->assertSessionHas('admin.refusal', ['code' => 'stillDependedOn', 'message' => 'Something still depends on this plugin.', 'fields' => []]);
    }

    public function test_the_self_test_sends_the_pages_idempotency_key_and_says_what_it_found(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH.'/test', 200, ['passed' => false, 'detail' => 'The outside system refused the key.']);

        $this->post('/admin/plugins/'.self::PLUGIN_ID.'/tests', ['idempotencyKey' => 'pageDrawnKey'])
            ->assertSessionHas('admin.refusal', ['code' => 'testNotPassed', 'message' => 'The test did not pass. The outside system refused the key.', 'fields' => []]);
        $this->assertSame('pageDrawnKey', $this->onlyCallTo('POST', self::PLUGIN_PATH.'/test')['headers']['Idempotency-Key'] ?? null);

        $this->api->respond('POST', self::PLUGIN_PATH.'/test', 200, ['passed' => true, 'detail' => 'The key can send.']);
        $this->post('/admin/plugins/'.self::PLUGIN_ID.'/tests', ['idempotencyKey' => 'anotherKey'])
            ->assertSessionHas('admin.done', 'Test passed');
    }

    public function test_after_a_self_test_whose_outcome_is_not_known_the_page_draws_the_key_that_was_sent(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $this->api->always('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->always('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->cutOff('POST', self::PLUGIN_PATH.'/test');
        $this->api->respond('POST', self::PLUGIN_PATH.'/test', 200, ['passed' => true, 'detail' => 'The key can send.']);

        $first = (string) $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', $first, $found), 'The self-test carries a key the page drew.');
        $key = $found[1] ?? '';
        $this->from('/admin/plugins/'.self::PLUGIN_ID)->post('/admin/plugins/'.self::PLUGIN_ID.'/tests', ['idempotencyKey' => $key])->assertRedirect('http://localhost/admin/plugins/'.self::PLUGIN_ID);
        $again = $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk();
        $this->post('/admin/plugins/'.self::PLUGIN_ID.'/tests', ['idempotencyKey' => $key])->assertSessionHas('admin.done', 'Test passed');
        $after = $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk();

        $again->assertSee('may have gone through')->assertSee('name="idempotencyKey" value="'.$key.'"', false);
        $after->assertDontSee('value="'.$key.'"', false);
        $keys = array_map(static fn (array $call): mixed => $call['headers']['Idempotency-Key'] ?? null, $this->api->callsTo('POST', self::PLUGIN_PATH.'/test'));
        $this->assertSame([$key, $key], $keys, 'The press after the unsure answer repeats the first sending.');
    }

    public function test_more_holds_the_test_and_one_plain_switch_that_asks_first_and_nothing_between_on_and_off(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk();

        $response->assertSeeInOrder(['data-testid="more"', 'data-testid="testForm"', 'Test the connection', 'data-testid="switchOffForm"', 'Disable', 'Disable Sample mail?', 'It stops at once: nothing is sent to it and it takes no calls. Its settings and records are kept.', 'You will be asked to confirm it is you.', 'data-testid="save"', 'data-testid="sectionSettings"', 'data-testid="sectionFaults"'], false);
        $response->assertSee('action="http://localhost/admin/plugins/'.self::PLUGIN_ID.'/disable"', false)->assertDontSee('data-testid="switchOnForm"', false);
        $response->assertDontSee('/admin/plugins/'.self::PLUGIN_ID.'/enable', false);
        $response->assertSee('data-testid="pluginState">On</span>', false)->assertSee('No problems recorded.');
        $response->assertDontSee('data-bs-toggle="modal"', false)->assertDontSee('prove it is you');
        self::assertAnAdminPage($response);
    }

    public function test_disable_is_drawn_disabled_with_its_words_for_a_person_without_its_own_permission(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $on = $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk();
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="switchOffForm">/', (string) $on->getContent());
    }

    public function test_enable_is_drawn_disabled_with_its_words_for_a_person_without_its_own_permission(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginDisable);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['state' => 'off']));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $off = $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk();
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="switchOnForm">/', (string) $off->getContent());
    }

    public function test_a_plugin_that_is_off_is_offered_switch_on_and_one_that_cannot_run_is_not_offered_the_test(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['state' => 'off', 'fits' => false, 'unfitReason' => null, 'incomingWebhookUrl' => null]));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk();

        $response->assertSee('data-testid="switchOnForm"', false)->assertSee('action="http://localhost/admin/plugins/'.self::PLUGIN_ID.'/enable"', false);
        $response->assertDontSee('data-testid="testForm"', false)->assertDontSee('data-testid="switchOffForm"', false);
        $response->assertSee('This plugin is not being used here. The server gives no reason.')->assertSee('Off, but not used here');
        $response->assertSee('None. A plugin has one only if it takes incoming webhooks, and only while it is not off and can run.');
    }

    public function test_what_a_plugin_can_do_is_said_in_words_and_a_problem_says_what_it_was_doing(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['capability' => 'paymentInterface', 'abilities' => ['chargesPaymentMethods', 'refundsInPart', 'verifiesWithSender']]));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [[
            'id' => 'FaultId0',
            'etag' => '"r2761e0f5f9f6a3f8fc32d8e5f0e66a6b"', 'at' => self::at('-1 hour'), 'type' => 'threw', 'action' => 'paymentInterface.chargePaymentMethod', 'summary' => 'It stopped with an error.', 'detail' => null, 'requestId' => null,
        ]], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk();

        $response->assertSeeInOrder(['What it can do', 'Charges a saved payment method while the payer is away, as for a renewal', 'Refunds part of a payment']);
        $response->assertDontSee('verifiesWithSender')->assertDontSee('chargesPaymentMethods');
        $response->assertSeeInOrder(['Error', 'It stopped with an error.', 'Payments, charge payment method'], false);
        $response->assertDontSee('paymentInterface.chargePaymentMethod');
        $response->assertSee('data-label="What it was doing"', false);
    }

    public function test_the_list_filters_by_status_with_plain_choices_and_says_when_nothing_matches_or_nothing_is_installed(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->respond('GET', '/api/v1/plugins', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('GET', '/api/v1/plugins', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $filtered = $this->get('/admin/plugins?state=off')->assertOk();
        $none = $this->get('/admin/plugins')->assertOk();

        $filtered->assertSee('<a class="mh-chip" href="http://localhost/admin/plugins?state=off" data-mh-target="pluginChips pluginsList"  aria-current="true" >Off</a>', false);
        $filtered->assertSee('No results.')->assertSee('>Show all</a>', false)->assertDontSee('<select', false);
        $none->assertSee('No plugins are installed.')->assertDontSee('No results.');
        $none->assertSee('<a class="mh-chip" href="http://localhost/admin/plugins" data-mh-target="pluginChips pluginsList"  aria-current="true" >All</a>', false);
    }

    public function test_switching_off_sends_off_and_says_so_in_words(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH.'/disable', 200, self::plugin(['state' => 'off']));

        $this->post('/admin/plugins/'.self::PLUGIN_ID.'/disable', ['etag' => self::TAG])
            ->assertRedirect('http://localhost/admin/plugins/'.self::PLUGIN_ID)
            ->assertSessionMissing('admin.done');
        $this->onlyCallTo('POST', self::PLUGIN_PATH.'/disable');
        $this->assertSame([], $this->api->callsTo('POST', self::PLUGIN_PATH.'/enable'));
    }

    public function test_disable_goes_with_the_tag_the_page_was_drawn_with_and_redraws_the_head_with_the_plugins_new_tag(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginSettingEdit);
        $page = 'http://localhost/admin/plugins/'.self::PLUGIN_ID;
        $drawn = '"r00000000000000000000000000000001"';
        $after = '"r00000000000000000000000000000002"';
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['etag' => $drawn]));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('POST', self::PLUGIN_PATH.'/disable', 200, self::plugin(['etag' => $after, 'state' => 'off']));
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['etag' => $after, 'state' => 'off']));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $first = InPlace::parts((string) $this->get($page)->assertOk()->getContent(), ShowPlugin::STATE);
        $this->call('POST', '/admin/plugins/'.self::PLUGIN_ID.'/disable', ['etag' => $drawn], [], [], InPlace::pressed(ShowPlugin::STATE, $page))->assertNoContent();
        $parts = InPlace::parts((string) $this->get($page, InPlace::read(ShowPlugin::STATE))->assertOk()->getContent(), ShowPlugin::STATE);

        $this->assertStringContainsString('name="etag" value="'.e($drawn).'"', $first['pluginHead']);

        $this->assertSame($drawn, $this->api->callsTo('POST', self::PLUGIN_PATH.'/disable')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('name="etag" value="'.e($after).'"', $parts['pluginHead']);
        $this->assertStringContainsString('name="etag" value="'.e($after).'"', $parts['pluginSettings'], 'The form is redrawn with the plugin\'s new tag.');
        $this->assertStringContainsString('data-testid="settingsForm"', $parts['pluginSettings']);
    }

    public function test_a_change_of_state_made_since_the_page_was_drawn_is_drawn_in_place_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $page = 'http://localhost/admin/plugins/'.self::PLUGIN_ID;
        $drawn = '"r00000000000000000000000000000001"';
        $this->api->respond('POST', self::PLUGIN_PATH.'/disable', 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['etag' => '"r0000000000000000000000000000beef"', 'name' => 'Newer mail']));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $this->call('POST', '/admin/plugins/'.self::PLUGIN_ID.'/disable', ['etag' => $drawn], [], [], InPlace::pressed(ShowPlugin::STATE, $page))->assertRedirect($page);
        $html = (string) $this->get($page, InPlace::read(ShowPlugin::STATE))->assertOk()->getContent();

        $this->assertSame($drawn, $this->api->callsTo('POST', self::PLUGIN_PATH.'/disable')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $html);
        $this->assertStringContainsString('Newer mail', InPlace::parts($html, ShowPlugin::STATE)['pluginHead']);
        $this->assertStringContainsString('name="etag" value="'.e($drawn).'"', InPlace::parts($html, ShowPlugin::STATE)['pluginHead'], 'The box keeps the tag it sent.');
    }

    public function test_disable_in_place_redraws_the_head_with_enable_and_what_it_is_off(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $page = 'http://localhost/admin/plugins/'.self::PLUGIN_ID;
        $this->api->respond('POST', self::PLUGIN_PATH.'/disable', 200, self::plugin(['state' => 'off']));

        $this->call('POST', '/admin/plugins/'.self::PLUGIN_ID.'/disable', ['etag' => self::TAG], [], [], InPlace::pressed(ShowPlugin::STATE, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->assertCount(1, $this->api->callsTo('POST', self::PLUGIN_PATH.'/disable'));
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['state' => 'off', 'fits' => false, 'unfitReason' => 'It is off.']));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $html = (string) $this->get($page, InPlace::read(ShowPlugin::STATE))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowPlugin::STATE);
        $this->assertStringContainsString('data-mh-target="'.ShowPlugin::STATE.'" data-testid="switchOnForm"', $parts['pluginHead']);
        $this->assertStringNotContainsString('switchOffForm', $parts['pluginHead']);
        $this->assertStringContainsString('It is off.', $parts['pluginUnfit']);
        $this->assertStringContainsString('but not used here', $parts['pluginManifest']);
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_a_test_in_place_redraws_the_head_with_a_new_key_and_says_what_it_found_as_a_notice(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $page = 'http://localhost/admin/plugins/'.self::PLUGIN_ID;
        $this->api->always('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->always('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('POST', self::PLUGIN_PATH.'/test', 200, ['passed' => true, 'detail' => 'The key can send.']);
        $this->api->respond('POST', self::PLUGIN_PATH.'/test', 200, ['passed' => false, 'detail' => 'The outside system refused the key.']);

        $this->call('POST', '/admin/plugins/'.self::PLUGIN_ID.'/tests', ['idempotencyKey' => 'pageDrawnKey'], [], [], InPlace::pressed(ShowPlugin::TEST, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $passed = (string) $this->get($page, InPlace::read(ShowPlugin::TEST))->assertOk()->getContent();
        $this->call('POST', '/admin/plugins/'.self::PLUGIN_ID.'/tests', ['idempotencyKey' => 'anotherKey'], [], [], InPlace::pressed(ShowPlugin::TEST, $page))->assertRedirect($page);
        $failed = (string) $this->get($page, InPlace::read(ShowPlugin::TEST))->assertOk()->getContent();

        $parts = InPlace::parts($passed, ShowPlugin::TEST);
        $this->assertStringNotContainsString('pageDrawnKey', $parts['pluginHead']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Test passed</div>', $passed);
        $this->assertMatchesRegularExpression('#data-testid="refusal" data-code="testNotPassed" data-mh-notice\s*>#', $failed);
    }

    public function test_the_actions_are_drawn_disabled_inside_the_head_for_a_person_who_may_only_look(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $head = InPlace::part((string) $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk()->getContent(), 'pluginHead');

        foreach (['switchOffForm', 'testForm'] as $control) {
            $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="'.$control.'">/', $head, $control);
        }
    }

    public function test_enable_is_drawn_disabled_for_a_person_who_may_only_look_at_a_plugin_that_is_off(): void
    {
        $this->holding(PermissionKey::SystemPluginView);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin(['state' => 'off']));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $head = InPlace::part((string) $this->get('/admin/plugins/'.self::PLUGIN_ID)->assertOk()->getContent(), 'pluginHead');

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="switchOnForm">Enable/', $head);
        $this->assertStringNotContainsString('<form method="post"', $head);
    }

    public function test_a_refused_disable_is_shown_in_place_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginEnable);
        $page = 'http://localhost/admin/plugins/'.self::PLUGIN_ID;
        $words = 'The Sample mail plugin cannot be disabled yet: It keeps 2 stored files, which are opened there.';
        $this->api->respond('POST', self::PLUGIN_PATH.'/disable', 409, self::refusal('stillDependedOn', $words));
        $this->api->always('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->always('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $this->call('POST', '/admin/plugins/'.self::PLUGIN_ID.'/disable', ['etag' => self::TAG], [], [], InPlace::pressed(ShowPlugin::STATE, $page))->assertRedirect($page);
        $html = (string) $this->get($page, InPlace::read(ShowPlugin::STATE))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="refusal" data-code="stillDependedOn" data-mh-notice\s*>#', $html);
        $this->assertStringContainsString($words, $html);
        $this->assertStringContainsString('data-testid="switchOffForm"', InPlace::parts($html, ShowPlugin::STATE)['pluginHead']);
    }

    /**
     * The markup of a line of More drawn disabled with the kit's words, for a person without its permission.
     *
     * @param  string  $control  The line's test id.
     */
    private static function disabledItem(string $control): string
    {
        return '/<button type="button" class="dropdown-item mh-dropdown__off" disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="'.$control.'">/';
    }

    /**
     * Settings as a plugin whose manifest declares one of each type answers them, none yet given a
     * value but the secret.
     *
     * @return list<array<string, mixed>>
     */
    private static function unsetSettings(): array
    {
        return [
            ['key' => 'accountId', 'etag' => '"rbda7f572a20a69e0dc496c6ab0e4fd46"', 'type' => 'integer', 'description' => 'The account at the source.', 'secret' => false, 'hasValue' => false, 'value' => null, 'default' => null, 'changeable' => true],
            ['key' => 'sandbox', 'etag' => '"rf9bc6c038f2b852ecdc81bf6cdf987d9"', 'type' => 'boolean', 'description' => 'Whether calls go to the sandbox.', 'secret' => false, 'hasValue' => false, 'value' => null, 'default' => null, 'changeable' => true],
            ['key' => 'rate', 'etag' => '"rb398a0eb769c887993291036c608baa9"', 'type' => 'number', 'description' => 'Calls a second.', 'secret' => false, 'hasValue' => false, 'value' => null, 'default' => null, 'changeable' => true],
            ['key' => 'webhookUrl', 'etag' => '"r0fae3bf37f55ea3f5b3853229b79ef36"', 'type' => 'url', 'description' => 'Where the source is called.', 'secret' => false, 'hasValue' => false, 'value' => null, 'default' => null, 'changeable' => true],
            ['key' => 'apiKey', 'etag' => '"r67cdd8d17de8fb60d18b904e4d5741e7"', 'type' => 'text', 'description' => 'The key the source gave.', 'secret' => true, 'hasValue' => true, 'value' => null, 'default' => null, 'changeable' => true],
        ];
    }

    /**
     * A plugin as readPlugin answers it to a person who may see its settings.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function plugin(array $overrides = []): array
    {
        return PluginAnswers::withSettings(self::flat($overrides));
    }

    /**
     * A plugin's id, name and capability and its settings section's fields, in one flat list.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function flat(array $overrides = []): array
    {
        return [...[
            'id' => self::PLUGIN_ID,
            'etag' => '"r409e194d3c8ba4742917f08579336467"',
            'name' => 'Sample mail',
            'capability' => 'messageTransportInterface',
            'interfaceVersion' => '1.2',
            'accessRuleVersion' => null,
            'state' => 'inUse',
            'fits' => true,
            'unfitReason' => null,
            'noDevelopmentMode' => false, 'devMode' => false, 'devModeCredentials' => null,
            'abilities' => ['bounceReports'],
            'settings' => [
                ['key' => 'senderAddress', 'etag' => '"rdf8e4aaf1c853fcf6e635e328cc6fb8b"', 'type' => 'text', 'description' => 'The address mail is sent from.', 'secret' => false, 'hasValue' => true, 'value' => 'sender@example.org', 'default' => null, 'changeable' => true],
                ['key' => 'apiKey', 'etag' => '"r67cdd8d17de8fb60d18b904e4d5741e7"', 'type' => 'text', 'description' => 'The key the outside system gave.', 'secret' => true, 'hasValue' => true, 'value' => null, 'default' => null, 'changeable' => true],
                ['key' => 'batchSize', 'etag' => '"rd4edd2d0d9b2b8e68bf230c7cd9308b5"', 'type' => 'integer', 'description' => 'How many messages go in one call.', 'secret' => false, 'hasValue' => true, 'value' => 10, 'default' => null, 'changeable' => true],
                ['key' => 'sandbox', 'etag' => '"rf9bc6c038f2b852ecdc81bf6cdf987d9"', 'type' => 'boolean', 'description' => 'Whether mail goes to the outside system\'s test sandbox.', 'secret' => false, 'hasValue' => true, 'value' => true, 'default' => null, 'changeable' => true],
            ],
            'leastAuthority' => 'A key that can only send mail.',
            'incomingWebhookUrl' => 'https://server.mh.test/api/v1/plugins/'.self::PLUGIN_ID.'/incomingWebhooks',
            'listensTo' => ['message.bounced'],
            'recentFaultCount' => 1,
        ], ...$overrides];
    }
}
