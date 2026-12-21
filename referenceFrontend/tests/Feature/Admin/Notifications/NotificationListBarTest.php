<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Notifications;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Notifications\ShowNotifications;
use App\Support\Admin\Lists\ListBar;
use App\Support\Admin\NotificationGroupSwitch;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\InPlace;

/**
 * The catalogue of notifications' list bar (docs/design.md ADM-1, NTF-1), with the client faked: the search,
 * Group and Status from the start, and the built-in views On and Off; the search and each filter sent to
 * listNotifications by its name from the address, and kept on the next page and by a group's Enable all;
 * a view opened; an address the bar mends sent on; and Apply redrawing the bar and the results in place. The
 * page's rows and its Groups card are {@see NotificationsScreenTest}'s.
 */
final class NotificationListBarTest extends IntegrationScreenTestCase
{
    /** The list's address. */
    private const string LIST = 'http://localhost/admin/notifications';

    public function test_the_bar_offers_the_search_group_and_status_and_the_views_on_and_off_and_sends_nothing_unset(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->groupsRead();
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/notifications')->assertOk()->getContent();

        $this->assertSame([['returnTotalSize' => 'true']], $this->listCalls());
        $form = self::between($html, '<form method="get" action="'.self::LIST.'"', '</form>');
        $this->assertStringContainsString('data-testid="listSearch"', $form);
        foreach (['group' => 'Group', 'status' => 'Status'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $form, $label.' is shown from the start.');
        }
        $this->assertMatchesRegularExpression('#<span>Billing</span>.*<span>Membership and account</span>.*<span>Classes and events</span>.*<span>Teaching</span>.*<span>Security</span>#s', $form, 'The groups in the order the Groups card draws them.');
        $this->assertSame(6, substr_count($form, 'name="group" value="'), 'Any, then one choice for each of the five groups.');
        $this->assertMatchesRegularExpression('#name="status" value="on"\s*>\s*<span>On</span>.*name="status" value="off"\s*>\s*<span>Off</span>.*name="status" value="always"\s*>\s*<span>Always on</span>#s', $form);
        $views = self::between($html, 'data-testid="views"', '</details>');
        foreach (['on' => 'On', 'off' => 'Off'] as $status => $name) {
            $this->assertStringContainsString('href="'.self::LIST.'?status='.$status.'&amp;view=built-in-'.$status.'" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">'.$name.'<', $views);
        }
        $this->assertStringContainsString('data-testid="noNotifications"', $html);
        $this->assertLessThan(strpos($html, 'data-testid="listResults"'), strpos($html, 'id="'.ShowNotifications::GROUPS.'"'), 'The Groups card stands above the bar.');
    }

    public function test_the_search_and_each_filter_are_sent_by_their_names_and_kept_on_the_next_page_and_by_a_groups_act(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEnable);
        $this->groupsRead();
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => 'nextNotifications']);

        $html = (string) $this->get('/admin/notifications?search=lapsed&group=security&status=on')->assertOk()->getContent();

        $this->assertSame([['search' => 'lapsed', 'group' => 'security', 'status' => 'on', 'returnTotalSize' => 'true']], $this->listCalls());
        $this->assertStringContainsString('>Group: Security', self::between($html, 'data-testid="pill-group"', '</details>'));
        $this->assertStringContainsString('>Status: On', self::between($html, 'data-testid="pill-status"', '</details>'));
        $this->assertStringContainsString('data-testid="noNotificationsMatch"', $html);
        $this->assertStringContainsString('href="'.self::LIST.'?search=lapsed&amp;group=security&amp;status=on&amp;cursor=nextNotifications"', $html, 'The next page keeps the search and the filters.');
        $enable = self::between($html, 'data-testid="groupOn-security"', '</form>');
        foreach (['search' => 'lapsed', 'group' => 'security', 'status' => 'on'] as $field => $value) {
            $this->assertStringContainsString('<input type="hidden" name="'.$field.'" value="'.$value.'">', $enable);
        }

        $this->api->respond('POST', '/api/v1/notificationGroups/security/enable', 200, ['changed' => 1]);
        $this->post('/admin/notification-groups/security/enable', ['search' => 'lapsed', 'group' => 'security', 'status' => 'on', 'cursor' => 'nextNotifications'])
            ->assertRedirect(self::LIST.'?search=lapsed&group=security&status=on&cursor=nextNotifications');
    }

    public function test_a_built_in_view_opens_with_its_status(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->groupsRead();
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/notifications?status=off&view=built-in-off')->assertOk()->getContent();

        $this->assertSame([['status' => 'off', 'returnTotalSize' => 'true']], $this->listCalls());
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Off<', $html);
    }

    public function test_an_address_the_bar_mends_is_sent_on_without_a_read_of_the_list(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);

        $this->get('/admin/notifications?group=noSuchGroup&status=on')->assertStatus(303)->assertRedirect(self::LIST.'?status=on');

        $this->assertSame([], $this->listCalls());
    }

    public function test_apply_redraws_the_bar_and_the_results_in_place(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->groupsRead();
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/notifications?status=always', InPlace::read(ListBar::TARGET))->assertOk()->getContent();

        $parts = InPlace::parts($html, ListBar::TARGET);
        $this->assertStringContainsString('>Status: Always on', $parts[ListBar::PART]);
        $this->assertStringContainsString('data-testid="noNotificationsMatch"', $parts[ListBar::RESULTS]);
    }

    /**
     * The queries of the reads of the list itself, without the Groups card's reads of each group.
     *
     * @return list<array<string, string>>
     */
    private function listCalls(): array
    {
        return array_values(array_filter(
            array_column($this->api->callsTo('GET', '/api/v1/notifications'), 'query'),
            static fn (array $query): bool => ($query['limit'] ?? null) !== '200',
        ));
    }

    /**
     * Script the Groups card's read of each group's notifications, one that is off for each.
     */
    private function groupsRead(): void
    {
        foreach (NotificationGroupSwitch::ORDER as $group) {
            $this->api->alwaysFor('GET', '/api/v1/notifications', ['group' => $group->value, 'limit' => '200'], 200, ['items' => [[
                'etag' => '"r819709b7a4088ef1a743ef8693c266b9"',
                'key' => 'one.'.$group->value,
                'hook' => null,
                'audience' => 'person',
                'group' => $group->value,
                'roleIds' => [],
                'channels' => ['email'],
                'canBeTurnedOff' => false,
                'timing' => 'atOnce',
                'longVersion' => ['subject' => 'A notice', 'body' => 'Hello.', 'channels' => ['email']],
                'destinations' => [],
                'enabled' => false,
            ]], 'previousCursor' => null, 'nextCursor' => null]);
        }
    }

    /**
     * The part of a page from one string to the next after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part starts.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
