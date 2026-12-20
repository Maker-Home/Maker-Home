<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\NotificationGroups;
use App\Contracts\Notifications\Notifier;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\WordingVersion;
use App\Enums\SettingType;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Notifications\AdminMessageNotices;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\NotificationGroupSwitches;
use App\Support\Notifications\NotificationSettings;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\SettingDeclarations;
use App\Support\SignInPages\SignInPagesNotices;

/**
 * Each group of notifications is on or off for the whole organization, off until an admin turns it on
 * (docs/design.md NTF-1, MIG-42): a notice of a group that is off is sent on no channel and recorded
 * nowhere, with one line in the log, both when it is first sent and when it is sent again after a failure;
 * one of a group that is on goes. A link a person asked for in the moment and an admin's own message go
 * whatever their group says, and so does a test send. The test's application has the real switches in
 * place of the tests' every-group-on.
 */
final class NotificationGroupSwitchTest extends NotificationsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->swap(NotificationGroups::class, $this->app->make(NotificationGroupSwitches::class));
        $this->swap(Notifier::class, $this->app->make(CatalogueNotifier::class));
        $this->transport();
    }

    public function test_the_four_switches_are_declared_off(): void
    {
        $declarations = $this->app->make(SettingDeclarations::class);
        $declared = [];
        foreach (NotificationGroup::cases() as $group) {
            $declaration = $declarations->find(NotificationSettings::groupOnKey($group));
            $declared[] = [$declaration?->name, $declaration?->type, $declaration?->default];
        }

        $this->assertSame([
            ['notificationsOnClassesAndEvents', SettingType::Boolean, false],
            ['notificationsOnBillingAndAccount', SettingType::Boolean, false],
            ['notificationsOnSecurity', SettingType::Boolean, false],
            ['notificationsOnRoles', SettingType::Boolean, false],
        ], $declared);
    }

    public function test_a_notice_of_a_group_that_is_off_is_held_and_records_nothing_and_goes_once_the_group_is_on(): void
    {
        $person = $this->knownPerson();
        $entry = $this->declareNotification();

        $this->sendTo($entry->key, $person, ['name' => $person->display_name, 'link' => 'https://example.org/one']);

        $this->assertSame([], $this->messagesOf($person));
        $this->assertSame([], $this->outbox->carried);
        $this->assertSame([[
            'notificationKey' => $entry->key,
            'settingKey' => 'notificationsOnBillingAndAccount',
            'group' => 'billingAndAccount',
        ]], $this->heldLines());

        $this->settings->set(NotificationSettings::groupOnKey(NotificationGroup::BillingAndAccount), true);
        $this->sendTo($entry->key, $person, ['name' => $person->display_name, 'link' => 'https://example.org/two']);

        $this->assertSame([['email', 'sent']], $this->channelStates($person));
    }

    public function test_a_notice_sent_again_after_a_failure_is_held_while_its_group_is_off(): void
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

    public function test_a_link_asked_for_and_an_admins_message_go_while_their_groups_are_off(): void
    {
        $person = $this->knownPerson();

        $this->asJob(function () use ($person): void {
            $this->app->make(Notifier::class)->send(SignInPagesNotices::SIGN_IN_LINK, new NotificationTarget(Recipient::person($person), ['name' => $person->display_name, 'organization' => 'Sample Space', 'minutes' => '15'], ['link' => 'https://example.org/signIn/link?secret='.bin2hex(random_bytes(8))]), 'asked-'.bin2hex(random_bytes(8)));
        });
        $this->sendTo(AdminMessageNotices::KEY, $person, ['name' => $person->display_name, 'sender' => 'Sample Admin', 'organization' => 'Sample Space', 'message' => 'Your locker is ready.']);

        $this->assertSame([SignInPagesNotices::SIGN_IN_LINK, AdminMessageNotices::KEY], array_map(static fn (Message $message): ?string => $message->notification_key, $this->messagesOf($person)));
        $this->assertCount(2, $this->outbox->carried);
        $this->assertSame([], $this->heldLines());
    }

    public function test_a_test_send_goes_while_its_group_is_off(): void
    {
        $admin = $this->knownPerson();
        $entry = $this->declareNotification();

        $sent = $this->app->make(CatalogueNotifier::class)->sendTest($entry, $admin, WordingVersion::Long);

        $this->assertInstanceOf(Message::class, $sent);
        $this->assertCount(1, $this->outbox->to($this->emailOf($admin)));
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
            $this->app->make(Notifier::class)->send($key, new NotificationTarget(Recipient::person($person), $values), 'group-'.bin2hex(random_bytes(8)));
        });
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
            array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'info' && $entry['message'] === 'Notification held: its group is off'),
        ));
    }
}
