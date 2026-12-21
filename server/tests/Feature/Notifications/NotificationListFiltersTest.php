<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\NotificationSwitches;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\AdminMessageNotices;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Services\Notifications\RecordedNotificationSwitches;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The catalogue's list is searched and filtered by group and by status (docs/design.md NTF-1, ADM-1): `status`
 * keeps the notifications that are on, off or always enabled, `search` finds a word in the key or the long
 * version's default subject, case ignored, the filters narrow together, and a cursor given under one set of
 * filters is refused under another. The test's application has the real switches in place of the tests'
 * every-one-on.
 */
final class NotificationListFiltersTest extends NotificationsTestCase
{
    private RecordedNotificationSwitches $switches;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->switches = $this->app->make(RecordedNotificationSwitches::class);
        $this->swap(NotificationSwitches::class, $this->switches);
    }

    public function test_status_on_answers_the_enabled_notifications_that_have_a_switch(): void
    {
        $on = $this->declareNotification();
        $off = $this->declareNotification();
        DB::transaction(fn (): true|Refusal => $this->switches->set($on, true));
        [, $as] = $this->signedIn([Permission::MessagesNotificationView]);

        $items = $this->listed('status=on', $as);

        $this->assertContains($on->key, array_column($items, 'key'));
        $this->assertNotContains($off->key, array_column($items, 'key'));
        $this->assertNotContains(AdminMessageNotices::KEY, array_column($items, 'key'), 'An always-enabled notification is not on by a switch.');
        foreach ($items as $item) {
            $this->assertTrue($item['enabled']);
            $this->assertArrayNotHasKey('alwaysEnabled', $item);
        }
    }

    public function test_status_always_answers_the_always_enabled_notifications(): void
    {
        $declared = $this->declareNotification();
        [, $as] = $this->signedIn([Permission::MessagesNotificationView]);

        $items = $this->listed('status=always', $as);

        $expected = array_values(array_map(static fn (NotificationEntry $entry): string => $entry->key, array_filter($this->app->make(NotificationCatalogue::class)->all(), static fn (NotificationEntry $entry): bool => $entry->alwaysEnabled)));
        $this->assertSame($expected, array_column($items, 'key'));
        $this->assertContains(AdminMessageNotices::KEY, array_column($items, 'key'));
        $this->assertNotContains($declared->key, array_column($items, 'key'));
    }

    public function test_search_finds_a_word_of_the_key_or_of_the_subject_case_ignored(): void
    {
        $bySubject = $this->declareWithSubject('Quokkasighting for {name}');
        $byKey = $this->declareNotification();
        [, $as] = $this->signedIn([Permission::MessagesNotificationView]);

        $this->assertSame([$bySubject->key], array_column($this->listed('search=QUOKKASIGHTING', $as), 'key'));
        $this->assertSame([$byKey->key], array_column($this->listed('search='.strtoupper(substr($byKey->key, 5)), $as), 'key'));
        $this->assertSame([$bySubject->key], array_column($this->listed('search='.urlencode('quokkasighting FOR'), $as), 'key'), 'Every word is found.');
        $this->assertSame([], $this->listed('search='.urlencode('quokkasighting nowhere'), $as));
    }

    public function test_two_filters_together_narrow_together(): void
    {
        $entry = $this->declareWithSubject('Wombatreport for {name}');
        $other = $this->declareWithSubject('Wombatreport for {name}', NotificationGroup::Security);
        [, $as] = $this->signedIn([Permission::MessagesNotificationView]);

        $expected = [$entry->key, $other->key];
        sort($expected);
        $this->assertSame($expected, $this->sortedKeys($this->listed('search=wombatreport&status=off', $as)));
        $this->assertSame([$entry->key], array_column($this->listed('search=wombatreport&status=off&group=membershipAndAccount', $as), 'key'));
        $this->assertSame([], $this->listed('search=wombatreport&status=on', $as));
        DB::transaction(fn (): true|Refusal => $this->switches->set($entry, true));
        $this->assertSame([$entry->key], array_column($this->listed('search=wombatreport&status='.urlencode('on,always'), $as), 'key'));
    }

    public function test_a_cursor_given_under_one_set_of_filters_is_refused_under_another(): void
    {
        $this->declareWithSubject('Numbatnews for {name}');
        $this->declareWithSubject('Numbatnews for {name}');
        [, $as] = $this->signedIn([Permission::MessagesNotificationView]);
        $first = $this->callOperation('GET', '/api/v1/notifications?limit=1&search=numbatnews&status=off', headers: $as)->assertStatus(200);
        $cursor = urlencode((string) $first->json('nextCursor'));

        $this->callOperation('GET', '/api/v1/notifications?limit=1&search=numbatnews&status=off&cursor='.$cursor, headers: $as)->assertStatus(200)->assertJsonCount(1, 'items');
        foreach (['search=numbatnews&status=on', 'search=numbatnews', 'status=off', 'search=numbatnews&status=off&group=security'] as $other) {
            $this->callOperation('GET', '/api/v1/notifications?limit=1&'.$other.'&cursor='.$cursor, headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        }
        $this->callOperation('GET', '/api/v1/notifications?status=sometimes', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['status']]]);
    }

    /**
     * The notifications a filtered list answers, every one of them on one page.
     *
     * @param  string  $query  The list's query, without the page.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return list<array<string, mixed>>
     */
    private function listed(string $query, array $headers): array
    {
        $answer = $this->callOperation('GET', '/api/v1/notifications?limit=200&'.$query, headers: $headers)->assertStatus(200);
        $this->assertNull($answer->json('nextCursor'));

        /** @var list<array<string, mixed>> */
        return $answer->json('items');
    }

    /**
     * The keys of listed notifications, in the order of their keys.
     *
     * @param  list<array<string, mixed>>  $items  The notifications.
     * @return list<string>
     */
    private function sortedKeys(array $items): array
    {
        $keys = array_map(static fn (array $item): string => (string) $item['key'], $items);
        sort($keys);

        return $keys;
    }

    /**
     * Declare a notice to a person by email, off, with a long version of this subject.
     *
     * @param  string  $subject  The long version's subject.
     * @param  NotificationGroup  $group  Its group.
     */
    private function declareWithSubject(string $subject, NotificationGroup $group = NotificationGroup::MembershipAndAccount): NotificationEntry
    {
        $entry = new NotificationEntry(
            key: 'test.notice'.ucfirst(strtr(bin2hex(random_bytes(6)), '0123456789', 'ghijklmnop')),
            hook: HookName::PersonUpdated,
            receivers: PersonOfHook::class,
            audience: Audience::Person,
            group: $group,
            channels: [Channel::Email],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, 'Hello {name}.')],
            samples: ['name' => 'Sample Person'],
        );
        $this->app->make(NotificationCatalogue::class)->declare($entry);

        return $entry;
    }
}
