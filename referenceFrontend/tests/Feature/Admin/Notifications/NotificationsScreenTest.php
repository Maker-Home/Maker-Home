<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Notifications;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\IntegrationScreenTestCase;

/**
 * The catalogue of notifications (docs/design.md NTF-1, MSG-2): listed a page at a time, each notification and
 * its trigger named in words, and the screen not offered to a person without the permission. A notification's
 * own page is {@see NotificationPageTest}'s.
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
        $response->assertSeeInOrder(['/admin/notifications/'.self::KEY.'?from=%2Fadmin%2Fnotifications">Membership lapsed</a>', '<td data-label="Sent when">Membership lapsed</td>', 'The person concerned', 'Email, Chat direct message', 'At a decent hour', 'No'], false);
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
            self::notification(['key' => 'signIn.link', 'hook' => null]),
        ], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/notifications')->assertOk();

        $response->assertSeeInOrder(['>Security: password changed</a>', '>Password changed</td>', '>Sign in: link</a>', '<td data-label="Sent when">—</td>'], false);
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
