<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\SignIn\SignInTestCase;
use Tests\Support\Roles\GrantsPermissions;

/**
 * readNotificationNeighbors (docs/design.md ADM-1, NTF-1): a notification's place in the catalogue of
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

    public function test_every_type_of_caller_the_list_answers_steps_through_it_and_every_caller_it_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $person = $this->holding([Permission::MessagesNotificationView]);
        $answered = [
            'a role that gives the permission' => $this->signedIn($person),
            'a personal token of that person' => $this->callers->withPersonalToken($person)['headers'],
            'an integration key given the permission' => $this->keyOf($person, [Permission::MessagesNotificationView]),
        ];
        $refused = [
            'no credential' => [[], 401],
            'a person without the permission' => [$this->signedIn($this->holding([Permission::SystemRoleView])), 403],
            'a personal token whose person lacks it' => [$this->callers->withPersonalToken()['headers'], 403],
            'an integration key without it' => [$this->keyOf($person, []), 403],
            'a personal token narrowed to reading members, of a person who holds the permission' => [$this->callers->withPersonalToken($person, [TokenScope::MembersRead])['headers'], 403],
        ];
        $notification = $this->app->make(NotificationCatalogue::class)->all()[0]->key;
        foreach ($answered as $who => $headers) {
            $this->assertStepsAsListed($headers, [$notification], $who);
        }

        foreach ($refused as $who => [$headers, $status]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', '/api/v1/notifications', headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($notification, $headers)->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }
        $this->neighborsOf($notification, $refused['a person without the permission'][0])->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'messages.notification.view');
    }

    public function test_a_key_the_catalogue_does_not_declare_is_refused_as_reading_the_notification_is_and_the_read_takes_no_field(): void
    {
        $viewer = $this->signedIn($this->holding([Permission::MessagesNotificationView]));
        $path = '/api/v1/notifications/'.$this->app->make(NotificationCatalogue::class)->all()[0]->key.'/neighbors';

        foreach (['undeclared.notice'.bin2hex(random_bytes(4)), 'Not-a-key'] as $key) {
            $read = $this->callOperation('GET', '/api/v1/notifications/'.$key, headers: $viewer);
            $placed = $this->neighborsOf($key, $viewer)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->assertSame([$read->status(), $read->json('error')], [$placed->status(), $placed->json('error')], 'Refused as reading the notification is.');
        }
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true'] as $field => $value) {
            $this->callOperation('GET', "{$path}?{$field}={$value}", headers: $viewer)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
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
     * A key a person made, given some of their permissions.
     *
     * @param  Person  $maker  Who made it.
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyOf(Person $maker, array $permissions): array
    {
        $made = $this->app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), $permissions, CarbonImmutable::now()->addDays(30), null, $maker->publicId());

        return ['MH-Integration-Key' => $made->text->text()];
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

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
