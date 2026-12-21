<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\NotificationSwitches;
use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\WordingVersion;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Notifications\AdminMessageNotices;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\RecordedNotificationSwitches;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Support\Facades\DB;

/**
 * Each notification is on or off for the whole organization, off until an admin turns it on, and a group is a
 * shortcut over its notifications (docs/design.md NTF-1, MIG-42): a notification that is off is sent on no
 * channel and recorded nowhere, with one line in the log, both when it is first sent and when it is sent again
 * after a failure; one that is on goes, and one that is always enabled goes whatever a row says. A test send
 * goes while it is off. The switch is turned through the four operations, and the list reads it and is
 * filtered by group. The test's application has the real switches in place of the tests' every-one-on.
 */
final class NotificationSwitchesTest extends NotificationsTestCase
{
    private RecordedNotificationSwitches $switches;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->switches = $this->app->make(RecordedNotificationSwitches::class);
        $this->swap(NotificationSwitches::class, $this->switches);
        $this->app->forgetInstance(CatalogueNotifier::class);
        $this->swap(Notifier::class, $this->app->make(CatalogueNotifier::class));
        $this->transport();
    }

    public function test_a_notification_that_is_off_is_held_and_records_nothing_and_goes_once_it_is_on(): void
    {
        $person = $this->knownPerson();
        $entry = $this->declareNotification();

        $this->sendTo($entry->key, $person, ['name' => $person->display_name, 'link' => 'https://example.org/one']);

        $this->assertSame([], $this->messagesOf($person));
        $this->assertSame([], $this->outbox->carried);
        $this->assertSame([['notificationKey' => $entry->key]], $this->heldLines());

        $this->assertTrue(DB::transaction(fn (): true|Refusal => $this->switches->set($entry, true)));
        $this->sendTo($entry->key, $person, ['name' => $person->display_name, 'link' => 'https://example.org/two']);

        $this->assertSame([['email', 'sent']], $this->channelStates($person));
    }

    public function test_a_notice_sent_again_after_a_failure_is_held_while_it_is_off(): void
    {
        $person = $this->knownPerson();
        $this->tieChat($person, $this->transport(['carriesChat']));
        $entry = $this->declareNotification();

        $this->asJob(function () use ($entry, $person): void {
            $this->app->make(CatalogueNotifier::class)->sendInstead($entry->key, new NotificationTarget(Recipient::person($person), ['name' => $person->display_name, 'link' => 'https://example.org/one']), 'failed-'.bin2hex(random_bytes(8)), Channel::Email);
        });

        $this->assertSame([], $this->messagesOf($person));
        $this->assertSame([], $this->outbox->carried);
        $this->assertCount(1, $this->heldLines());
    }

    public function test_a_link_asked_for_and_an_admins_message_go_though_nobody_turned_them_on(): void
    {
        $person = $this->knownPerson();
        $this->assertSame(0, DB::table('notification_switches')->whereIn('notification_key', [SignInPagesNotices::SIGN_IN_LINK, AdminMessageNotices::KEY])->count(), 'Nobody turned them on, which for any other notification is off.');

        $this->asJob(function () use ($person): void {
            $this->app->make(Notifier::class)->send(SignInPagesNotices::SIGN_IN_LINK, new NotificationTarget(Recipient::person($person), ['name' => $person->display_name, 'organization' => 'Sample Space', 'minutes' => '15'], ['link' => 'https://example.org/signIn/link?secret='.bin2hex(random_bytes(8))]), 'asked-'.bin2hex(random_bytes(8)));
        });
        $this->sendTo(AdminMessageNotices::KEY, $person, ['name' => $person->display_name, 'sender' => 'Sample Admin', 'organization' => 'Sample Space', 'message' => 'Your locker is ready.']);

        $this->assertSame([SignInPagesNotices::SIGN_IN_LINK, AdminMessageNotices::KEY], array_map(static fn (Message $message): ?string => $message->notification_key, $this->messagesOf($person)));
        $this->assertSame([], $this->heldLines());
    }

    public function test_a_test_send_goes_while_the_notification_is_off(): void
    {
        $admin = $this->knownPerson();
        $entry = $this->declareNotification();

        $sent = $this->app->make(CatalogueNotifier::class)->sendTest($entry, $admin, WordingVersion::Long);

        $this->assertInstanceOf(Message::class, $sent);
        $this->assertCount(1, $this->outbox->to($this->emailOf($admin)));
    }

    public function test_a_switch_is_written_only_when_it_changes_and_one_always_enabled_is_refused(): void
    {
        $entry = $this->declareNotification();

        $this->assertTrue(DB::transaction(fn (): true|Refusal => $this->switches->set($entry, false)));
        $this->assertSame(0, DB::table('notification_switches')->where('notification_key', $entry->key)->count(), 'Off where it has no row: nothing to write.');
        DB::transaction(fn (): true|Refusal => $this->switches->set($entry, true));
        DB::transaction(fn (): true|Refusal => $this->switches->set($entry, true));
        $this->assertSame(1, $this->auditEntriesOf($entry), 'The second turn on changed nothing, so wrote nothing.');
        DB::transaction(fn (): true|Refusal => $this->switches->set($entry, false));
        $this->assertSame(2, $this->auditEntriesOf($entry));
        $this->assertFalse($this->switches->isEnabled($entry));

        $refused = DB::transaction(fn (): true|Refusal => $this->switches->set($this->entry(AdminMessageNotices::KEY), false));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(['invalidArgument', 'This notification is always sent and cannot be turned off.'], [$refused->code->value, $refused->message]);
    }

    public function test_a_group_turns_every_notification_in_it_that_has_a_switch_and_answers_how_many_changed(): void
    {
        $switchable = array_values(array_filter($this->app->make(NotificationCatalogue::class)->all(), static fn (NotificationEntry $entry): bool => $entry->group === NotificationGroup::Security && ! $entry->alwaysEnabled));
        $alwaysOn = $this->entry(SignInPagesNotices::SIGN_IN_LINK);
        [, $as] = $this->signedIn([Permission::MessagesNotificationEnable, Permission::MessagesNotificationDisable]);

        $this->callOperation('POST', '/api/v1/notificationGroups/security/enable', headers: $as)->assertStatus(200);
        $again = $this->callOperation('POST', '/api/v1/notificationGroups/security/enable', headers: $as);
        $off = $this->callOperation('POST', '/api/v1/notificationGroups/security/disable', headers: $as);

        $again->assertStatus(200)->assertExactJson(['changed' => 0]);
        $off->assertStatus(200)->assertExactJson(['changed' => count($switchable)]);
        $this->assertRespondsAsDeclared($off);
        $this->assertNotSame([], $switchable);
        $this->assertSame([false], array_values(array_unique($this->switches->enabledOfEach($switchable))));
        $this->assertSame(0, DB::table('notification_switches')->where('notification_key', $alwaysOn->key)->count(), 'One always enabled has no switch to turn.');
        $this->askTheDoubleForAuthorization();
        $this->callOperation('POST', '/api/v1/notificationGroups/noSuchGroup/enable', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_the_group_operations_need_the_permission_and_a_recent_reauthentication(): void
    {
        [, $none] = $this->signedIn([Permission::MessagesNotificationView]);
        [, $as] = $this->signedIn([Permission::MessagesNotificationEnable]);

        $this->callOperation('POST', '/api/v1/notificationGroups/security/enable', headers: $none)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/notificationGroups/security/disable', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = false;
        $this->callOperation('POST', '/api/v1/notificationGroups/security/enable', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
    }

    public function test_a_notification_is_enabled_and_disabled_and_answers_as_it_now_stands(): void
    {
        $entry = $this->declareNotification();
        $path = '/api/v1/notifications/'.$entry->key;
        [, $viewer] = $this->signedIn([Permission::MessagesNotificationView]);
        [, $as] = $this->signedIn([Permission::MessagesNotificationView, Permission::MessagesNotificationEnable, Permission::MessagesNotificationDisable]);

        $this->callOperation('GET', $path, headers: $viewer)->assertStatus(200)->assertJsonPath('enabled', false)->assertJsonMissingPath('alwaysEnabled');
        $on = $this->callOperation('POST', $path.'/enable', headers: $this->withTagOf($path, $as));

        $on->assertStatus(200)->assertJsonPath('key', $entry->key)->assertJsonPath('enabled', true);
        $this->assertSame('no-store', $on->headers->get('Cache-Control'));
        $this->assertRespondsAsDeclared($on);
        $this->assertTrue($this->switches->isEnabled($entry));
        $this->callOperation('POST', $path.'/disable', headers: $this->withTagOf($path, $viewer))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $path.'/disable', headers: $this->withTagOf($path, $as))->assertStatus(200)->assertJsonPath('enabled', false);
        $this->assertFalse($this->switches->isEnabled($entry));
    }

    public function test_an_always_enabled_notification_reads_so_and_is_refused_by_both_operations(): void
    {
        $path = '/api/v1/notifications/'.AdminMessageNotices::KEY;
        [, $as] = $this->signedIn([Permission::MessagesNotificationView, Permission::MessagesNotificationEnable, Permission::MessagesNotificationDisable]);

        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('enabled', true)->assertJsonPath('alwaysEnabled', true);
        foreach (['enable', 'disable'] as $act) {
            $this->callOperation('POST', $path.'/'.$act, headers: $this->withTagOf($path, $as))->assertStatus(400)
                ->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.message', 'This notification is always sent and cannot be turned off.');
        }
    }

    public function test_the_list_is_filtered_by_group_and_says_whether_each_is_on(): void
    {
        $entry = $this->declareNotification();
        DB::transaction(fn (): true|Refusal => $this->switches->set($entry, true));
        [, $as] = $this->signedIn([Permission::MessagesNotificationView]);

        $membership = $this->callOperation('GET', '/api/v1/notifications?group=membershipAndAccount&limit=200', headers: $as);

        $membership->assertStatus(200);
        $items = (array) $membership->json('items');
        $this->assertSame(['membershipAndAccount'], array_values(array_unique(array_column($items, 'group'))));
        $expected = array_map(static fn (NotificationEntry $listed): string => $listed->key, array_values(array_filter($this->app->make(NotificationCatalogue::class)->all(), static fn (NotificationEntry $listed): bool => $listed->group === NotificationGroup::MembershipAndAccount)));
        $this->assertSame($expected, array_column($items, 'key'));
        $enabled = array_column($items, 'enabled', 'key');
        $this->assertTrue($enabled[$entry->key]);
        $this->assertTrue($enabled[AdminMessageNotices::KEY], 'The admin\'s message is always enabled.');
        $this->callOperation('GET', '/api/v1/notifications?group=noSuchGroup', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['group']]]);
    }

    /**
     * Send a notice to a person, as a job does.
     *
     * @param  string  $key  The notice's key.
     * @param  Person  $person  The person.
     * @param  array<string, string>  $values  Its plain values.
     */
    private function sendTo(string $key, Person $person, array $values): void
    {
        $this->asJob(function () use ($key, $person, $values): void {
            $this->app->make(Notifier::class)->send($key, new NotificationTarget(Recipient::person($person), $values), 'switch-'.bin2hex(random_bytes(8)));
        });
    }

    /**
     * A notification of the catalogue, by its key.
     *
     * @param  string  $key  Its key.
     */
    private function entry(string $key): NotificationEntry
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find($key);
        $this->assertNotNull($entry);

        return $entry;
    }

    /**
     * How many entries of the audit trail a notification's switch has.
     *
     * @param  NotificationEntry  $entry  The notification.
     */
    private function auditEntriesOf(NotificationEntry $entry): int
    {
        $publicId = DB::table('notification_switches')->where('notification_key', $entry->key)->value('public_id');

        return DB::table('audit_entries')->where('record_public_id', $publicId)->count();
    }

    /**
     * What each line that says a notice was held carried, in order.
     *
     * @return list<array<string, mixed>>
     */
    private function heldLines(): array
    {
        return array_values(array_map(
            static fn (array $entry): array => $entry['context'],
            array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'info' && $entry['message'] === 'Notification held: it is off for the organization'),
        ));
    }
}
