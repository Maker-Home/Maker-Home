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
 * its trigger named in words with its group and whether it is on for the organization, and the screen not
 * offered to a person without the permission. Above the list, each group of notifications with its state
 * (NTF-1, MIG-42): On, Off and that nothing in it is sent, or how many are on, read from the list of the
 * group; Enable all and Disable all sent in place through the group's operations, and drawn disabled for a
 * person who may not make them. A notification's own page is {@see NotificationPageTest}'s.
 */
final class NotificationsScreenTest extends IntegrationScreenTestCase
{
    private const string KEY = 'membershipLapsed';

    public function test_the_catalogue_is_listed_and_paged_on(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->groupsRead([]);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [self::notification()], 'previousCursor' => null, 'nextCursor' => 'nextNotifications']);

        $response = $this->get('/admin/notifications');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Notifications', true);
        $response->assertSeeInOrder(['/admin/notifications/'.self::KEY.'?from=%2Fadmin%2Fnotifications">Membership lapsed</a>', '<td data-label="Group">Membership and account</td>', '<td data-testid="notificationStatus" data-label="Status">Off</td>', '<td data-label="Sent when">Membership lapsed</td>', 'The person concerned', 'Email, Chat direct message', 'At a decent hour', 'No'], false);
        $response->assertDontSee('membership.lapsed');
        $response->assertSee('href="http://localhost/admin/notifications?cursor=nextNotifications"', false);
    }

    public function test_the_catalogue_asks_its_total_on_every_page_and_says_it_beside_the_links(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->groupsRead([]);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [self::notification()], 'previousCursor' => null, 'nextCursor' => 'nextNotifications', 'totalSize' => 1204, 'totalSizeIsMore' => false]);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [self::notification()], 'previousCursor' => null, 'nextCursor' => null, 'totalSize' => 1204, 'totalSizeIsMore' => false]);

        $first = $this->get('/admin/notifications')->assertOk();
        $last = $this->get('/admin/notifications?cursor=nextNotifications')->assertOk();

        $first->assertSeeInOrder(['data-testid="listTotal">1,204 total</span>', 'data-testid="cursorPages"'], false);
        $last->assertSee('data-testid="listTotal">1,204 total</span>', false);
        $this->assertSame(['true', 'true'], array_column(array_values(array_filter(array_column($this->api->callsTo('GET', '/api/v1/notifications'), 'query'), static fn (array $query): bool => ! isset($query['group']))), 'returnTotalSize'), 'Every page asks for the total, so the number shown is one the server just counted.');
        $this->assertDoesNotMatchRegularExpression('/href="(?!\/assets\/)[^"]*1204/', (string) $first->getContent(), 'No total travels in an address (an asset\'s version stamp is not one).');
    }

    public function test_a_notification_and_its_trigger_are_named_in_words_with_its_group_and_status_and_never_by_their_keys(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->groupsRead([]);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [
            self::notification(['key' => 'security.passwordChanged', 'hook' => 'password.changed', 'group' => 'security', 'enabled' => true]),
            self::notification(['key' => 'signIn.link', 'hook' => null, 'group' => 'security', 'enabled' => true, 'alwaysEnabled' => true]),
            self::notification(['key' => 'tasks.summary', 'hook' => null, 'audience' => 'channel', 'group' => null]),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/notifications')->assertOk();

        $response->assertSeeInOrder(['>Security: password changed</a>', '<td data-label="Group">Security</td>', 'data-testid="notificationStatus" data-label="Status">On</td>', '>Password changed</td>', '>Sign in: link</a>', '<td data-label="Group">Security</td>', 'data-testid="notificationStatus" data-label="Status">Always on</td>', '<td data-label="Sent when">—</td>', '>Tasks: summary</a>', '<td data-label="Group">None</td>', 'data-testid="notificationStatus" data-label="Status">Off</td>'], false);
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

    public function test_each_group_says_whether_all_some_or_none_of_its_notifications_are_on_with_the_acts_that_apply(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEnable, PermissionKey::MessagesNotificationDisable);
        $this->groupsRead([
            'membershipAndAccount' => [self::notification(['enabled' => true]), self::notification(['key' => 'admin.message', 'enabled' => true, 'alwaysEnabled' => true])],
            'classesAndEvents' => [self::notification(['key' => 'registration.made', 'group' => 'classesAndEvents'])],
            'security' => [self::notification(['key' => 'security.one', 'group' => 'security', 'enabled' => true]), self::notification(['key' => 'security.two', 'group' => 'security']), self::notification(['key' => 'signIn.link', 'etag' => '"r4562aaf7a1e9dd89cbd60f26ede13847"', 'group' => 'security', 'enabled' => true, 'alwaysEnabled' => true])],
        ]);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [self::notification()], 'previousCursor' => null, 'nextCursor' => null]);

        $groups = InPlace::part((string) $this->get('/admin/notifications')->assertOk()->getContent(), ShowNotifications::GROUPS);

        $off = preg_quote(NotificationGroupSwitch::OFF_LINE, '#');
        $this->assertMatchesRegularExpression('#Billing</td>.*'.$off.'.*data-testid="groupOn-billing".*Membership and account</td>.*>On</span>.*data-testid="groupOff-membershipAndAccount".*Classes and events</td>.*'.$off.'.*data-testid="groupOn-classesAndEvents".*Teaching</td>.*'.$off.'.*data-testid="groupOn-teaching".*Security</td>.*>1 of 2 on</span>.*groupOn-security.*groupOff-security#s', $groups);
        $this->assertSame(5, substr_count($groups, 'data-testid="notificationGroup"'), 'One row for each of the five groups, in order.');
        $this->assertStringNotContainsString('groupOn-membershipAndAccount', $groups, 'Nothing of a group that is all on is left to enable.');
        $this->assertStringNotContainsString('groupOff-classesAndEvents', $groups, 'Nothing of a group that is all off is left to disable.');
        $this->assertSame(['group' => 'security', 'limit' => '200'], array_values(array_filter(array_column($this->api->callsTo('GET', '/api/v1/notifications'), 'query'), static fn (array $query): bool => ($query['group'] ?? null) === 'security'))[0] ?? null);
    }

    public function test_enable_all_and_disable_all_send_the_group_in_place_and_redraw_the_groups_and_the_list(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView, PermissionKey::MessagesNotificationEnable, PermissionKey::MessagesNotificationDisable);
        $page = 'http://localhost/admin/notifications';
        $this->api->respond('POST', '/api/v1/notificationGroups/security/enable', 200, ['changed' => 2]);
        $this->api->respond('POST', '/api/v1/notificationGroups/security/disable', 200, ['changed' => 2]);

        $this->call('POST', '/admin/notification-groups/security/enable', [], [], [], InPlace::pressed(ShowNotifications::GROUPS_AND_LIST, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->post('/admin/notification-groups/security/disable', ['cursor' => 'nextNotifications'])->assertRedirect($page.'?cursor=nextNotifications');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/notificationGroups/security/enable'));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/notificationGroups/security/disable'));
    }

    public function test_the_acts_are_drawn_disabled_for_a_person_who_may_not_turn_notifications(): void
    {
        $this->holding(PermissionKey::MessagesNotificationView);
        $this->groupsRead(['security' => [self::notification(['key' => 'board.one', 'etag' => '"rde6d9d57e83a30deb2ef730d1e79b978"', 'group' => 'security', 'audience' => 'role', 'enabled' => true]), self::notification(['key' => 'board.two', 'group' => 'security', 'audience' => 'role'])]]);
        $this->api->respond('GET', '/api/v1/notifications', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $groups = InPlace::part((string) $this->get('/admin/notifications')->assertOk()->getContent(), ShowNotifications::GROUPS);

        foreach (['groupOn-security', 'groupOff-security', 'groupOn-membershipAndAccount'] as $control) {
            $this->assertMatchesRegularExpression('/disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="'.$control.'"/', $groups, $control);
        }
    }

    /**
     * Script the read of each group's notifications, one that is off for a group not named.
     *
     * @param  array<string, list<array<string, mixed>>>  $byGroup  The notifications of a group, by the group.
     */
    private function groupsRead(array $byGroup): void
    {
        foreach (NotificationGroupSwitch::ORDER as $group) {
            $items = $byGroup[$group->value] ?? [self::notification(['key' => 'one.'.$group->value, 'group' => $group->value])];
            $this->api->alwaysFor('GET', '/api/v1/notifications', ['group' => $group->value, 'limit' => '200'], 200, ['items' => $items, 'previousCursor' => null, 'nextCursor' => null]);
        }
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
            'group' => 'membershipAndAccount',
            'roleIds' => [],
            'channels' => ['email', 'chatDirectMessage'],
            'canBeTurnedOff' => false,
            'timing' => 'decentHour',
            'longVersion' => ['subject' => 'Your membership has lapsed', 'body' => 'Hello {name}, your membership lapsed on {lapsedOn}.', 'channels' => ['email']],
            'shortVersion' => ['body' => 'Your membership lapsed.', 'channels' => ['chatDirectMessage']],
            'destinations' => [],
            'enabled' => false,
        ], ...$overrides];
    }
}
