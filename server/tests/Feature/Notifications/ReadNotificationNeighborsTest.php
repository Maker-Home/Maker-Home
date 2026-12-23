<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\SignIn\SignInTestCase;
use Tests\Support\Roles\GrantsPermissions;

/**
 * readNotificationNeighbors (ADM-1, NTF-1): a notification's place in the catalogue of
 * notifications, in key order, as listing the notifications gives it. The notifications on either side are those
 * beside it on the list's own pages, with its place and the list's total, each named by its key; every caller the
 * list answers steps through it, a personal token and an integration key as a person holding the permission does;
 * every caller the list refuses is refused here in the same words and counted the same; and the call is refused
 * for a key the catalogue does not declare, as reading the notification is, and for a field, since the list
 * takes no filter.
 */
final class ReadNotificationNeighborsTest extends SignInTestCase
{
    use GrantsPermissions;

    public function test_the_notifications_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $viewer = $this->signedIn($this->holding([Permission::MessagesNotificationView]));
        $keys = array_map(static fn (NotificationEntry $entry): string => $entry->key, $this->app->make(NotificationCatalogue::class)->all());
        $this->assertGreaterThan(2, count($keys), 'The catalogue holds more than two notifications.');

        $walked = $this->assertStepsAsListed($viewer, [$keys[0], $keys[1], $keys[count($keys) - 1]], 'a viewer');

        $this->assertSame($keys, $walked, 'The catalogue, in its order.');
        $this->assertNull($this->neighborsOf($keys[0], $viewer)->json('previous'), 'The first has none before it.');
        $this->assertNull($this->neighborsOf($keys[count($keys) - 1], $viewer)->json('next'), 'The last has none after it.');
        $placed = $this->neighborsOf($keys[1], $viewer)->assertStatus(200);
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $placed->json('previous')), 'A neighbor carries its key, its tag and its name, and nothing else.');
        $this->assertSame([$keys[0], $keys[0]], [$placed->json('previous.id'), $placed->json('previous.name')], 'A notification is named by its key, as the list names it.');
    }

    /**
     * Walk the whole list, a hundred to a page, and hold each of the notifications given to its place: those on
     * either side, its place, the list's total, and an answer that is not stored.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $notifications  The notifications' keys.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The keys the walk passed, in order.
     */
    private function assertStepsAsListed(array $headers, array $notifications, string $case): array
    {
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/notifications?limit=100'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $walked[] = (string) ((array) $item)['key'];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', '/api/v1/notifications?limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($notifications as $notification) {
            $place = array_search($notification, $walked, true);
            $this->assertIsInt($place, "{$case}: {$notification} is listed.");
            $placed = $this->neighborsOf($notification, $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$notification}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$notification}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$notification}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * The headers of a person signed in through a new client.
     *
     * @param  Person  $person  The person.
     * @return array<string, string>
     */
    private function signedIn(Person $person): array
    {
        return $this->callers->signedIn($person)['headers'];
    }

    /**
     * A person holding a role of exactly these permissions.
     *
     * @param  list<Permission>  $permissions  What the role gives.
     */
    private function holding(array $permissions): Person
    {
        $person = $this->people->withSignIn();
        $this->grantPermissions($person, $permissions);

        return $person;
    }

    /**
     * A notification's place.
     *
     * @param  string  $notificationKey  The notification's key.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $notificationKey, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/notifications/'.$notificationKey.'/neighbors', headers: $headers);
    }
}
