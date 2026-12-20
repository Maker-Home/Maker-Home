<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Notifications;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Notifications\ShowNotifications;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\NotificationGroupSwitch;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\InPlace;

/**
 * The catalogue of notifications (docs/design.md NTF-1, MSG-2): listed a page at a time, each notification and
 * its trigger named in words, and the screen not offered to a person without the permission. Above the list,
 * each group of notifications with its switch for the organization (NTF-1, MIG-42): On, or Off and that
 * nothing in it is sent, Enable and Disable sent in place through `setSetting` with the switch's tag, and drawn
 * disabled for a person who may not change settings or read them. A notification's own page is
 * {@see NotificationPageTest}'s.
 */
final class NotificationsScreenTest extends IntegrationScreenTestCase
{
    private const string KEY = 'membershipLapsed';

    public function test_the_catalogue_is_listed_and_paged_on(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [self::notification()], 'previousCursor' => null, 'nextCursor' => 'nextNotifications']);

        $response = $this->get('/admin/notifications');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Notifications', true);
        $response->assertSeeInOrder(['/admin/notifications/'.self::KEY.'?from=%2Fadmin%2Fnotifications">Membership lapsed</a>', '<td data-label="Group">Billing and account</td>', '<td data-label="Sent when">Membership lapsed</td>', 'The person concerned', 'Email, Chat direct message', 'At a decent hour', 'No'], false);
        $response->assertDontSee('membership.lapsed');
        $response->assertSee('href="http://localhost/admin/notifications?cursor=nextNotifications"', false);
    }

    public function test_the_catalogue_asks_its_total_on_every_page_and_says_it_beside_the_links(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [self::notification()], 'previousCursor' => null, 'nextCursor' => 'nextNotifications', 'totalSize' => 1204, 'totalSizeIsMore' => false]);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [self::notification()], 'previousCursor' => null, 'nextCursor' => null, 'totalSize' => 1204, 'totalSizeIsMore' => false]);

        $first = $this->get('/admin/notifications')->assertOk();
        $last = $this->get('/admin/notifications?cursor=nextNotifications')->assertOk();

        $first->assertSeeInOrder(['data-testid="listTotal">1,204 total</span>', 'data-testid="cursorPages"'], false);
        $last->assertSee('data-testid="listTotal">1,204 total</span>', false);
        $this->assertSame(['true', 'true'], array_column(array_column($this->api->callsTo('GET', '/api/v1/notifications'), 'query'), 'returnTotalSize'), 'Every page asks for the total, so the number shown is one the server just counted.');
        $this->assertDoesNotMatchRegularExpression('/href="(?!\/assets\/)[^"]*1204/', (string) $first->getContent(), 'No total travels in an address (an asset\'s version stamp is not one).');
    }

    public function test_a_notification_and_its_trigger_are_named_in_words_and_never_by_their_keys(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [
            self::notification(['key' => 'security.passwordChanged', 'hook' => 'password.changed']),
            self::notification(['key' => 'signIn.link', 'hook' => null, 'group' => 'security', 'alwaysSent' => true]),
            self::notification(['key' => 'tasks.summary', 'hook' => null, 'audience' => 'channel', 'group' => null, 'alwaysSent' => true]),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/notifications')->assertOk();

        $response->assertSeeInOrder(['>Security: password changed</a>', '>Password changed</td>', '>Sign in: link</a>', '<td data-label="Group">Security, always sent</td>', '<td data-label="Sent when">—</td>', '>Tasks: summary</a>', '<td data-label="Group">None, always sent</td>'], false);
        $response->assertDontSee('>security.passwordChanged<', false)->assertDontSee('>password.changed<', false)->assertDontSee('Not a hook');
    }

    public function test_a_person_without_the_permission_is_not_offered_the_screen(): void
    {
        $this->holding();
        $this->api->respond('GET', '/api/v1/notifications', 403, self::refusal('permissionMissing', 'You may not read the catalogue.'));

        $response = $this->get('/admin/notifications');

        $response->assertForbidden()->assertSee('You may not read the catalogue.');
        self::assertMenuOffers($response, 'Notifications', false);
    }

    public function test_each_group_is_drawn_on_or_off_with_its_act_in_the_order_of_the_move(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::SystemSettingView, PermissionKey::SystemSettingEdit);
        $this->groupsRead(['notificationsOnBillingAndAccount' => true]);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [self::notification()], 'previousCursor' => null, 'nextCursor' => null]);

        $groups = InPlace::part((string) $this->get('/admin/notifications')->assertOk()->getContent(), ShowNotifications::GROUPS);

        $this->assertMatchesRegularExpression('#Billing and account</td>.*>On</span>.*data-testid="groupOff-billingAndAccount".*Classes and events</td>.*'.preg_quote(NotificationGroupSwitch::OFF_LINE, '#').'.*data-testid="groupOn-classesAndEvents".*Security</td>.*groupOn-security.*Roles</td>.*groupOn-roles#s', $groups);
        $this->assertSame(3, substr_count($groups, NotificationGroupSwitch::OFF_LINE));
        $this->assertStringContainsString('value="'.e(self::switchTag('notificationsOnClassesAndEvents')).'"', $groups, 'Enable carries the switch\'s tag as it was read.');
    }

    public function test_enable_sends_the_switch_on_with_its_tag_in_place_and_disable_sends_it_off(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::SystemSettingView, PermissionKey::SystemSettingEdit);
        $page = 'http://localhost/admin/notifications';
        $path = '/api/v1/settings/notificationsOnSecurity';
        $this->api->respond('PUT', $path, 200, self::switchSetting('notificationsOnSecurity', true));
        $this->api->respond('PUT', $path, 200, self::switchSetting('notificationsOnSecurity', false));

        $this->call('POST', '/admin/notification-groups/security', ['on' => '1', 'etag' => self::switchTag('notificationsOnSecurity')], [], [], InPlace::pressed(ShowNotifications::GROUPS, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->post('/admin/notification-groups/security', ['on' => '0', 'etag' => self::switchTag('notificationsOnSecurity')])->assertRedirect($page);

        $calls = $this->api->callsTo('PUT', $path);
        $this->assertSame([['value' => true], ['value' => false]], array_column($calls, 'body'));
        $this->assertSame(self::switchTag('notificationsOnSecurity'), $calls[0]['headers']['If-Match'] ?? null);
    }

    public function test_the_act_is_drawn_disabled_for_a_person_who_may_not_change_the_settings(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::SystemSettingView);
        $this->groupsRead(['notificationsOnRoles' => true]);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $groups = InPlace::part((string) $this->get('/admin/notifications')->assertOk()->getContent(), ShowNotifications::GROUPS);

        foreach (['groupOn-billingAndAccount', 'groupOff-roles'] as $control) {
            $this->assertMatchesRegularExpression('/disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="'.$control.'"/', $groups, $control);
        }
        $this->assertStringContainsString(NotificationGroupSwitch::OFF_LINE, $groups);
    }

    public function test_a_person_who_may_not_read_the_settings_is_not_told_the_state_and_the_act_is_disabled(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $groups = InPlace::part((string) $this->get('/admin/notifications')->assertOk()->getContent(), ShowNotifications::GROUPS);

        foreach (NotificationGroupSwitch::ORDER as $group) {
            $this->assertMatchesRegularExpression('/disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="groupOn-'.$group->value.'"/', $groups, $group->value);
        }
        $this->assertStringNotContainsString(NotificationGroupSwitch::OFF_LINE, $groups);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/settings/notificationsOnRoles'), 'The switches are read only for a person who may read them.');
    }

    /**
     * Script the read of each group's switch, off but where named.
     *
     * @param  array<string, bool>  $on  The switches that are on, by key.
     */
    private function groupsRead(array $on): void
    {
        foreach (NotificationGroupSwitch::ORDER as $group) {
            $key = NotificationGroupSwitch::settingKey($group);
            $this->api->respond('GET', '/api/v1/settings/'.$key, 200, self::switchSetting($key, $on[$key] ?? false));
        }
    }

    /**
     * A group's switch as `readSetting` answers it.
     *
     * @param  string  $key  The switch's key.
     * @param  bool  $value  Whether it is on.
     * @return array<string, mixed>
     */
    private static function switchSetting(string $key, bool $value): array
    {
        return ['key' => $key, 'etag' => self::switchTag($key), 'secret' => false, 'isSet' => $value, 'type' => 'boolean', 'keyed' => false, 'value' => $value, 'updatedAt' => null, 'default' => false];
    }

    /**
     * A switch's version tag.
     *
     * @param  string  $key  The switch's key.
     */
    private static function switchTag(string $key): string
    {
        return '"r'.md5($key).'"';
    }

    /**
     * A notification as `readNotification` answers it.
     *
     * @param  array<string, mixed>  $overrides  Fields to change.
     * @return array<string, mixed>
     */
    private static function notification(array $overrides = []): array
    {
        return ['etag' => '"r819709b7a4088ef1a743ef8693c266b9"', ...[
            'key' => self::KEY,
            'hook' => 'membership.lapsed',
            'audience' => 'person',
            'group' => 'billingAndAccount',
            'roleIds' => [],
            'channels' => ['email', 'chatDirectMessage'],
            'canBeTurnedOff' => false,
            'timing' => 'decentHour',
            'longVersion' => ['subject' => 'Your membership has lapsed', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.', 'channels' => ['email']],
            'shortVersion' => ['body' => 'Your membership lapsed.', 'channels' => ['chatDirectMessage']],
            'destinations' => [],
        ], ...$overrides];
    }
}
