<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Home\ShowHome;
use Dom\HTMLDocument;

/**
 * The admin home (docs/design.md QUE-1): the person's queues with a count on each, and the menu, which
 * offers only what the API says the person may do.
 */
final class HomeTest extends AdminTestCase
{
    public function test_the_home_lists_the_persons_queues_with_a_count_on_each(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([
            ['key' => 'guardianMissing', 'count' => 3, 'oldestSince' => null],
            ['key' => 'systemFaults', 'count' => 0, 'oldestSince' => null],
        ]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSeeInOrder(['Guardian missing', '3', 'System faults', '0']);
        $response->assertSee('aria-label="Needs attention"', false)->assertDontSee('Your queues');
        $response->assertSee('href="http://localhost/admin/queues/guardianMissing"', false);
        $response->assertHeader('Cache-Control', 'no-store, private');
        self::assertNothingInline($response);
    }

    public function test_the_next_page_of_queues_is_asked_with_the_apis_cursor(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([
            ['key' => 'unreachable', 'count' => 1, 'oldestSince' => null],
        ], 'theNextCursor'));
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $this->get('/admin')->assertSee('href="http://localhost/admin?cursor=theNextCursor"', false);
        $this->get('/admin?cursor=theNextCursor')->assertOk()->assertSee('First page');

        $this->assertSame(['cursor' => 'theNextCursor'], $this->api->callsTo('GET', '/api/v1/queues')[1]['query']);
    }

    public function test_a_person_who_works_no_queue_is_told_so_whether_the_api_lists_none_or_refuses(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/queues', 403, self::refusal('permissionMissing', 'You may not do that.'));

        $this->get('/admin')->assertOk()->assertSee('data-testid="noQueues"', false)->assertSee('No list that needs attention is given to a role you hold.')->assertDontSee('No queue');
        $this->get('/admin')->assertOk()->assertSee('data-testid="noQueues"', false)->assertDontSee('You may not do that.');
    }

    public function test_a_refusal_of_the_queues_is_shown_in_the_apis_words(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 429, self::refusal('overLimit', 'Too many calls just now. Wait a minute.'));

        $this->get('/admin')->assertStatus(429)->assertSee('Too many calls just now. Wait a minute.')->assertDontSee('A developer message');
    }

    public function test_the_menu_offers_each_section_only_to_a_person_the_api_says_may_use_it(): void
    {
        $this->holding(PermissionKey::MembersPersonList, PermissionKey::MembersPlanView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $html = (string) $this->get('/admin')->getContent();

        $this->assertStringContainsString('<span class="nav-link-title">People</span>', $html);
        $this->assertStringContainsString('<span class="nav-link-title">Plans</span>', $html);
        $this->assertStringNotContainsString('<span class="nav-link-title">Memberships</span>', $html);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/tokens/current'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::ME.'/permissions'));
    }

    public function test_a_person_the_api_holds_nothing_for_is_offered_only_the_home_and_their_own_pages_under_their_name(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $html = (string) $this->get('/admin')->getContent();

        $this->assertSame(3, preg_match_all('/<span class="nav-link-title">/', $html));
        $this->assertStringContainsString('<span class="nav-link-title">Home</span>', $html);
        $this->assertStringNotContainsString('<span class="nav-link-title">Sign-in sessions</span>', $html, 'Their own sessions are not an admin screen.');
        $account = self::part($html, 'accountMenu');
        $this->assertStringContainsString('<span class="nav-link-title">Profile</span>', $account);
        $this->assertStringContainsString('<span class="nav-link-title">Sign-in and security</span>', $account, 'Every signed-in person manages their own sign-in, from the account menu.');
        $this->assertStringNotContainsString('data-testid="areaSwitch', $html, 'With nothing on the admin side, there is no switch.');
    }

    public function test_the_menu_of_a_person_offered_many_screens_is_in_groups_with_the_homes_group_open(): void
    {
        $this->holding(
            PermissionKey::MembersPersonList, PermissionKey::MembersMembershipList, PermissionKey::MembersPlanView,
            PermissionKey::SystemRoleView, PermissionKey::SystemQueueManage, PermissionKey::SystemClientView, PermissionKey::SystemJobView,
            PermissionKey::SystemLogView, PermissionKey::SystemAuditView, PermissionKey::SystemPluginView,
        );
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        // The home's cards for the plugins and the failed jobs, which two of these permissions draw.
        $this->api->answer('GET', '/api/v1/plugins', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/jobQueueItems', 200, self::page([]));

        $response = $this->get('/admin')->assertOk();

        AdminScreenTestCase::assertMenuGroup($response, 'People', true);
        AdminScreenTestCase::assertMenuGroup($response, 'Set up', false);
        AdminScreenTestCase::assertMenuGroup($response, 'System', false);
        AdminScreenTestCase::assertMenuGroup($response, 'Reports and records', null);
        AdminScreenTestCase::assertMenuEntryIn($response, 'Home', null);
        AdminScreenTestCase::assertMenuEntryIn($response, 'People', 'People');
        AdminScreenTestCase::assertMenuEntryIn($response, 'Plans', 'People');
        AdminScreenTestCase::assertMenuEntryIn($response, 'Roles', 'Set up');
        AdminScreenTestCase::assertMenuEntryIn($response, 'Needs attention', 'Set up');
        AdminScreenTestCase::assertMenuEntryIn($response, 'Audit trail', null);
        AdminScreenTestCase::assertMenuEntryIn($response, 'Plugins', 'Connections');
        AdminScreenTestCase::assertMenuGroup($response, 'Connections', false);
        $response->assertSee('data-testid="areaSwitch"', false);
    }

    public function test_when_the_api_will_not_say_who_the_person_is_nothing_is_offered(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->always('GET', '/api/v1/tokens/current', 403, self::refusal('permissionMissing', 'You may not do that.'));
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $html = (string) $this->get('/admin')->assertOk()->getContent();

        $this->assertStringNotContainsString('<span class="nav-link-title">People</span>', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::ME.'/permissions'));
    }

    public function test_a_queue_key_this_frontend_does_not_know_is_shown_with_its_count_and_no_link(): void
    {
        $this->holding();
        $this->api->answerWithAValueAdded('GET', '/api/v1/queues', 200, self::page([
            ['key' => 'laterQueue', 'count' => 4, 'oldestSince' => null],
            ['key' => 'unreachable', 'count' => 1, 'oldestSince' => null],
        ]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('Later queue')->assertSee('data-testid="unknownQueue"', false)->assertSee('needs updating');
        $response->assertDontSee('href="http://localhost/admin/queues/laterQueue"', false);
        $response->assertSee('href="http://localhost/admin/queues/unreachable"', false);
    }

    public function test_until_the_organizations_details_are_set_the_home_leads_to_each_one_not_set(): void
    {
        $this->holding(PermissionKey::SystemSettingView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/settings/organizationName', 200, self::setting('organizationName', false, 'Organization name'));
        $this->api->answer('GET', '/api/v1/settings/organizationTimeZone', 200, self::setting('organizationTimeZone', true, 'America/New_York'));
        $this->api->answer('GET', '/api/v1/settings/organizationCurrency', 200, self::setting('organizationCurrency', false, 'XXX'));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('data-testid="organizationUnset"', false)->assertSee('Set the organization\'s details', false);
        $response->assertSee('href="http://localhost/admin/settings/organizationName"', false)->assertSee('href="http://localhost/admin/settings/organizationCurrency"', false);
        $response->assertDontSee('href="http://localhost/admin/settings/organizationTimeZone"', false);
        self::assertNothingInline($response);
    }

    public function test_once_the_details_are_set_no_card_is_shown(): void
    {
        $this->holding(PermissionKey::SystemSettingView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        foreach (array_keys(ShowHome::ORGANIZATION_SETTINGS) as $key) {
            $this->api->answer('GET', '/api/v1/settings/'.$key, 200, self::setting($key, true, 'set'));
        }

        $this->get('/admin')->assertOk()->assertDontSee('data-testid="organizationUnset"', false);
    }

    public function test_the_home_of_a_system_admin_asks_for_its_frame_its_queues_three_settings_and_its_cards(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        foreach (array_keys(ShowHome::ORGANIZATION_SETTINGS) as $key) {
            $this->api->answer('GET', '/api/v1/settings/'.$key, 200, self::setting($key, true, 'set'));
        }
        $this->api->answer('GET', '/api/v1/health', 200, ['status' => 'ok']);
        $this->api->answer('GET', '/api/v1/backups/status', 200, ['lastGoodBackup' => null, 'lastWholeStoredFiles' => null, 'lastRestoreTest' => null, 'stale' => true]);
        foreach (['/api/v1/plugins', '/api/v1/jobQueueItems', '/api/v1/rateLimitHits', '/api/v1/integrationKeys', '/api/v1/importRuns'] as $list) {
            $this->api->answer('GET', $list, 200, self::page([]));
        }

        $this->get('/admin')->assertOk();

        $asked = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls);
        sort($asked);
        // The settings stay one call each: no operation lists some settings by their keys.
        $this->assertSame([
            'GET /api/v1/backups/status',
            'GET /api/v1/health',
            'GET /api/v1/importRuns',
            'GET /api/v1/integrationKeys',
            'GET /api/v1/jobQueueItems',
            'GET /api/v1/organization',
            'GET /api/v1/plugins',
            'GET /api/v1/queues',
            'GET /api/v1/rateLimitHits',
            'GET /api/v1/settings/organizationCurrency',
            'GET /api/v1/settings/organizationName',
            'GET /api/v1/settings/organizationTimeZone',
            'GET /api/v1/tokens/current',
        ], $asked);
    }

    public function test_no_setting_is_asked_of_a_person_who_may_not_see_the_settings(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $this->get('/admin')->assertOk()->assertDontSee('data-testid="organizationUnset"', false);

        $this->assertSame([], array_filter($this->api->calls, static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/settings/')));
    }

    /**
     * A setting as readSetting answers it.
     *
     * @param  string  $key  Its key.
     * @param  bool  $isSet  Whether a value is stored.
     * @param  string  $value  The value it reads.
     * @return array<string, mixed>
     */
    private static function setting(string $key, bool $isSet, string $value): array
    {
        return ['key' => $key, 'secret' => false, 'isSet' => $isSet, 'type' => 'text', 'keyed' => false, 'value' => $value, 'updatedAt' => $isSet ? self::at('-1 day') : null, 'default' => ''];
    }

    /**
     * The markup of the element that carries a test id, whole.
     *
     * @param  string  $html  The page.
     * @param  string  $testid  The element's test id.
     */
    private static function part(string $html, string $testid): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $element = $document->querySelector('[data-testid="'.$testid.'"]');
        self::assertNotNull($element, 'The page has '.$testid.'.');

        return $element->innerHTML;
    }
}
