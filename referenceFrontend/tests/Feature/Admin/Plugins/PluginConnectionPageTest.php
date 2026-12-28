<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Plugins;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Plugins\ShowPlugin;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * The page of an accounting plugin that connects by OAuth, with the client faked: its Connection with Connect through
 * the step that links to the company and Disconnect, a setting picked from the plugin's list and a map of picks sent
 * only where changed, the search of the plugin's list, and each clearing balance beside the books' (INT-17, QBO-1,
 * QBO-2, QBO-8, W-148, W-149).
 */
final class PluginConnectionPageTest extends IntegrationScreenTestCase
{
    private const string PLUGIN_ID = 'Plug000Q';

    private const string PLUGIN_PATH = '/api/v1/plugins/'.self::PLUGIN_ID;

    private const string PAGE = '/admin/plugins/'.self::PLUGIN_ID;

    private const string TAG = '"r00000000000000000000000000000072"';

    /** Every permission of the page. */
    private const array MANAGES = [
        PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginSettingEdit,
        PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginConnect, PermissionKey::MoneyAccountingPostingView,
    ];

    public function test_the_page_draws_the_connection_the_picks_the_map_with_its_switch_and_the_clearing_balances(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptPage();

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $connection = InPlace::part($html, 'pluginConnection');
        $this->assertStringContainsString('Not connected', $connection);
        $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote(url(self::PAGE.'/connect'), '#').'" data-mh-page(="")? data-testid="connectForm">#', $connection, 'Connect leads to another address, as a page.');
        $this->assertStringContainsString(url(self::PAGE.'/connection'), $connection, 'The page says which redirect address to register.');
        $this->assertSeeInOrderOf($html, ['data-testid="sectionManifest"', 'data-testid="sectionConnection"', 'id="'.ShowPlugin::FORM_ID.'"', 'data-testid="sectionPostings"', 'data-testid="sectionBalances"', 'data-testid="sectionFaults"']);
        $postings = $this->part($html, 'sectionPostings');
        $this->assertStringContainsString('2 postings to mend.', $postings, 'The count of the list Accounting postings, in its words.');
        $this->assertStringContainsString('href="'.url('/admin/accounting-postings').'"', $postings, 'Open the posting log leads to the page.');
        $form = InPlace::part($html, ShowPlugin::FORM_PART);
        $this->assertStringContainsString('name="picks[creditAccount]" value="Acct9"', $form, 'A pick holds its id.');
        $this->assertStringContainsString('name="pickNames[creditAccount]" value="Members\' credit"', $form, 'and shows its name.');
        $this->assertStringContainsString('data-mh-combobox-source="'.e(url(self::PAGE.'/choices').'?list=liabilityAccounts').'"', $form, 'It searches the plugin\'s own list.');
        $this->assertStringContainsString('<th scope="col">Clearing account</th>', $form, 'A map is headed by its fields.');
        $this->assertStringContainsString('or every sale counts twice', $form, 'The map\'s own words stand over its switches.');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="maps\[processors\]\[square\]\[postSales\]" value="0">#', $form);
        $this->assertMatchesRegularExpression('#name="maps\[processors\]\[square\]\[postSales\]" value="1" checked#', $form, 'The switch is drawn as it stands.');
        $this->assertStringContainsString('Post its sales and refunds.', $form);
        $balances = $this->part($html, 'sectionBalances');
        $this->assertStringContainsString('In QuickBooks', $balances, 'The books are named by the plugin\'s own name.');
        $this->assertStringContainsString('$120.00', $balances);
        $this->assertStringContainsString('$118.50', $balances);
    }

    public function test_save_sends_only_the_picks_changed_a_map_whole_and_nothing_where_nothing_changed(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptPage();
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $drawn = $this->drawnForm($html);
        $this->api->always('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('PATCH', self::PLUGIN_PATH.'/settings', 200, self::plugin());

        $this->from(url(self::PAGE))->patch(self::PAGE, $drawn)->assertSessionHas('admin.done', 'Nothing changed');
        $changed = $drawn;
        $changed['picks']['creditAccount'] = 'Acct12';
        $changed['pickNames']['creditAccount'] = 'Customer deposits';
        $changed['maps']['processors']['square']['postSales'] = '0';
        $changed['maps']['processors']['square']['clearingAccount'] = 'Acct30';
        $changed['mapNames']['processors']['square']['clearingAccount'] = 'Square clearing';
        $this->from(url(self::PAGE))->patch(self::PAGE, $changed)->assertSessionHas('admin.done', 'Settings saved');

        $sent = $this->onlyCallTo('PATCH', self::PLUGIN_PATH.'/settings');
        $this->assertSame([
            'picks' => [
                'creditAccount' => ['id' => 'Acct12', 'name' => 'Customer deposits'],
                'processors' => ['square' => ['postSales' => false, 'clearingAccount' => ['id' => 'Acct30', 'name' => 'Square clearing']]],
            ],
        ], $sent['body']);
        $this->assertSame(self::TAG, $sent['headers']['If-Match'] ?? null);
    }

    public function test_connect_sends_the_return_address_and_leads_through_a_step_that_links_to_the_company(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->respond('POST', self::PLUGIN_PATH.'/connect', 200, ['url' => 'https://appcenter.example/connect?state=one']);

        $this->from(url(self::PAGE))->post(self::PAGE.'/connect')->assertRedirect(url(self::PAGE.'/connect'));
        $step = (string) $this->get(self::PAGE.'/connect')->assertOk()->getContent();
        $again = $this->get(self::PAGE.'/connect');

        $this->assertSame(['returnUrl' => url(self::PAGE.'/connection')], $this->onlyCallTo('POST', self::PLUGIN_PATH.'/connect')['body']);
        $this->assertStringContainsString('href="https://appcenter.example/connect?state=one"', $step, 'The step links to the company.');
        $again->assertRedirect(url(self::PAGE));
    }

    public function test_the_return_finishes_with_what_came_back_and_one_with_no_code_calls_nothing(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->respond('POST', self::PLUGIN_PATH.'/finishConnection', 200, self::plugin(true));

        $this->get(self::PAGE.'/connection?code=theCode&state=theState&realmId=4620816365')->assertRedirect(url(self::PAGE))->assertSessionHas('admin.done', 'Plugin connected');
        $refused = $this->get(self::PAGE.'/connection?error=access_denied&state=theState');

        $this->assertSame(['state' => 'theState', 'code' => 'theCode', 'fields' => ['realmId' => '4620816365']], $this->onlyCallTo('POST', self::PLUGIN_PATH.'/finishConnection')['body']);
        $refused->assertRedirect(url(self::PAGE));
        $this->scriptPage();
        $this->assertStringContainsString('Access was not given.', (string) $this->get(self::PAGE)->getContent());
    }

    public function test_disconnect_asks_first_and_sends_the_tag(): void
    {
        $this->holding(...self::MANAGES);
        $this->scriptPage(connected: true);
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->api->respond('POST', self::PLUGIN_PATH.'/disconnect', 200, self::plugin());

        $this->from(url(self::PAGE))->post(self::PAGE.'/disconnect', ['etag' => self::TAG])->assertRedirect(url(self::PAGE));

        $connection = InPlace::part($html, 'pluginConnection');
        $this->assertStringContainsString('Disconnect QuickBooks?', $connection);
        $this->assertStringContainsString('data-mh-target="'.ShowPlugin::CONNECTION.'"', $connection);
        $this->assertSame(self::TAG, $this->onlyCallTo('POST', self::PLUGIN_PATH.'/disconnect')['headers']['If-Match'] ?? null);
    }

    public function test_without_the_permission_connect_and_the_pickers_are_drawn_disabled(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginSettingView);
        $this->scriptPage(balances: false);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $connection = InPlace::part($html, 'pluginConnection');

        $this->assertMatchesRegularExpression('#disabled(="")? title="'.preg_quote(NoPermission::WORDS, '#').'" data-testid="connectForm"#', $connection);
        $this->assertMatchesRegularExpression('#name="pickNames\[creditAccount\]"[^>]*disabled#', $html, 'The lists hold the company\'s customers and vendors: a picker asks the permission to connect.');
        $postings = $this->part($html, 'sectionPostings');
        $this->assertStringNotContainsString('href="'.url('/admin/accounting-postings').'"', $postings);
        $this->assertMatchesRegularExpression('#disabled[^>]*data-testid="openPostingLog"|data-testid="openPostingLog"[^>]*disabled#', $postings, 'Open the posting log is drawn disabled without the permission to list the postings.');
        $this->assertStringNotContainsString('data-testid="postingsToMend"', $postings, 'A person who works no list Accounting postings is given no count.');
    }

    public function test_the_list_is_searched_by_its_name_and_drawn_as_rows(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->respond('GET', self::PLUGIN_PATH.'/settingChoices', 200, ['items' => [['id' => 'Acct9', 'etag' => '"r1"', 'name' => 'Members\' credit']], 'previousCursor' => null, 'nextCursor' => 'more']);

        $html = (string) $this->post(self::PAGE.'/choices?list=liabilityAccounts', ['search' => 'cred'])->assertOk()->getContent();

        $this->assertSame(['list' => 'liabilityAccounts', 'search' => 'cred', 'limit' => '10'], $this->onlyCallTo('GET', self::PLUGIN_PATH.'/settingChoices')['query']);
        $this->assertStringContainsString('data-id="Acct9"', $html);
        $this->assertStringContainsString('data-testid="comboboxMore"', $html);
    }

    /**
     * Script the page's reads: the plugin, its faults, the person's task lists and the clearing balances.
     *
     * @param  bool  $connected  Whether the plugin holds its grant.
     * @param  bool  $balances  Whether the balances are read, and the person works the list Accounting postings.
     */
    private function scriptPage(bool $connected = false, bool $balances = true): void
    {
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin($connected));
        $this->api->respond('GET', self::PLUGIN_PATH.'/faults', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->respond('GET', '/api/v1/taskLists', 200, ['items' => $balances ? [
            ['key' => 'accountingPostings', 'etag' => '"r00000000000000000000000000000000"', 'count' => 2, 'oldestSince' => null, 'resolvable' => false, 'yours' => true],
        ] : [], 'previousCursor' => null, 'nextCursor' => null]);
        if ($balances) {
            $this->api->respond('GET', '/api/v1/accountingBalances', 200, ['items' => [
                ['etag' => '"r2"', 'paymentPlugin' => 'Square', 'expected' => ['amount' => 12000, 'currency' => 'USD'], 'books' => ['amount' => 11850, 'currency' => 'USD']],
            ], 'previousCursor' => null, 'nextCursor' => null]);
        }
    }

    /**
     * The accounting plugin as readPlugin answers it: a client id, a pick and a map of picks of the
     * payment companies with a switch and a pick.
     *
     * @param  bool  $connected  Whether it holds its grant.
     * @return array<string, mixed>
     */
    private static function plugin(bool $connected = false): array
    {
        $choice = static fn (string $id, string $name): array => ['id' => $id, 'etag' => '"r'.substr(hash('sha256', $id), 0, 32).'"', 'name' => $name];

        return PluginAnswers::withSettings([
            'id' => self::PLUGIN_ID,
            'etag' => self::TAG,
            'name' => 'QuickBooks',
            'capability' => 'accountingExporterInterface',
            'interfaceVersion' => '1',
            'accessRuleVersion' => null,
            'state' => 'inUse',
            'fits' => true,
            'unfitReason' => null,
            'noDevelopmentMode' => false, 'devMode' => false, 'devModeCredentials' => null,
            'abilities' => ['connectsWithOAuth', 'reportsBalances'],
            'settings' => [
                ['key' => 'clientId', 'etag' => '"r10"', 'type' => 'text', 'description' => 'The client ID.', 'secret' => false, 'hasValue' => true, 'value' => 'ABC', 'default' => null, 'changeable' => true],
                ['key' => 'creditAccount', 'etag' => '"r11"', 'type' => 'choice', 'description' => 'The liability account for members\' credit.', 'secret' => false, 'hasValue' => true, 'value' => null, 'default' => null, 'changeable' => true,
                    'list' => 'liabilityAccounts', 'choice' => $choice('Acct9', 'Members\' credit'), 'fields' => [], 'entries' => []],
                ['key' => 'processors', 'etag' => '"r12"', 'type' => 'choiceMap', 'description' => 'For each payment company: Post its sales and refunds. On, the company\'s own connection must be off, or every sale counts twice.', 'secret' => false, 'hasValue' => true, 'value' => null, 'default' => null, 'changeable' => true,
                    'list' => null, 'choice' => null,
                    'fields' => [
                        ['key' => 'postSales', 'etag' => '"r13"', 'type' => 'boolean', 'description' => 'Post its sales and refunds.', 'list' => null],
                        ['key' => 'clearingAccount', 'etag' => '"r14"', 'type' => 'choice', 'description' => 'Its clearing account.', 'list' => 'clearingAccounts'],
                    ],
                    'entries' => [
                        ['key' => 'square', 'etag' => '"r15"', 'name' => 'Square', 'picks' => [['field' => 'postSales', 'choice' => null, 'on' => true], ['field' => 'clearingAccount', 'choice' => null, 'on' => null]]],
                    ]],
            ],
            'leastAuthority' => null,
            'incomingWebhookUrl' => null,
            'listensTo' => [],
            'recentFaultCount' => 0,
            'connected' => $connected,
        ]);
    }

    /**
     * What a browser sends of the page's form as drawn: every control not disabled, a box only where ticked.
     *
     * @param  string  $html  The page.
     * @return array<array-key, mixed>
     */
    private function drawnForm(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById(ShowPlugin::FORM_ID);
        $this->assertNotNull($form);
        $pairs = [];
        foreach ($form->querySelectorAll('input[name], select[name], textarea[name]') as $control) {
            $type = strtolower((string) $control->getAttribute('type'));
            if ($control->hasAttribute('disabled') || in_array($type, ['file', 'submit', 'button'], true) || (in_array($type, ['checkbox', 'radio'], true) && ! $control->hasAttribute('checked'))) {
                continue;
            }
            $pairs[] = rawurlencode((string) $control->getAttribute('name')).'='.rawurlencode((string) ($control->getAttribute('value') ?? ''));
        }
        parse_str(implode('&', $pairs), $sent);

        return $sent;
    }

    /**
     * The markup of the element a test id names.
     *
     * @param  string  $html  The page.
     * @param  string  $testid  The test id.
     */
    private function part(string $html, string $testid): string
    {
        $found = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="'.$testid.'"]');
        $this->assertNotNull($found, $testid);

        return $found->outerHTML;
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
}
