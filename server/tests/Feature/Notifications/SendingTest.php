<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\NotificationPreferences;
use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Channel;
use App\Enums\People\NotWorkingReason;
use App\Listeners\Notifications\SendHookNotifications;
use App\Services\Notifications\DoNotSendList;
use App\Support\Hooks\HookListeners;
use App\Support\Notifications\NotificationSettings;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Notifications\ChosenPreferences;
use Tests\Support\Notifications\ScriptedReason;

/**
 * Sending a notification because its hook was announced (docs/design.md NTF-1, NTF-3, NTF-4, NTF-6,
 * NTF-7, NTF-9, MSG-6, MSG-8): one message for each recipient however often the hook is delivered, the
 * person's choice obeyed for what may be switched off and overruled for what may not, the do-not-send
 * list and a failed transport each handing the message to the next channel, a notice that goes
 * everywhere sent on every channel, the reason checked as it sends, and the day's cap.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class SendingTest extends NotificationsTestCase
{
    public function test_the_part_listens_for_every_hook_a_notification_names(): void
    {
        $listeners = $this->app->make(HookListeners::class);

        foreach ([HookName::SignInNewDevice, HookName::PasswordChanged, HookName::SignInAddressChanged, HookName::SecondFactorSetUp, HookName::SecondFactorRemoved, HookName::SecondFactorReset, HookName::RoleGranted, HookName::RoleEnded, HookName::IntegrationKeyCreated, HookName::IntegrationKeyRevoked, HookName::PersonMerged] as $hook) {
            $this->assertContains(SendHookNotifications::class, $listeners->of($hook), $hook->value);
        }
        $this->assertNotContains(SendHookNotifications::class, $listeners->of(HookName::MembershipRenewed));
    }

    public function test_a_hook_sends_one_message_to_each_receiver_and_a_repeated_delivery_sends_nothing_twice(): void
    {
        $this->transport();
        $person = $this->knownPerson('Sample Member One');
        $hook = $this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]);

        $this->listen($hook);
        $this->listen($hook);

        $this->assertSame([['email', 'sent']], $this->channelStates($person));
        $carried = $this->outbox->to($this->emailOf($person));
        $this->assertCount(1, $carried);
        $this->assertSame(1, $this->outbox->attempts, 'The repeat hands the transport nothing.');
        $this->assertSame('Your password was changed', $carried[0]->subject);
        $this->assertStringContainsString('Hello Sample Member One.', $carried[0]->text);
        $this->assertSame($this->messagesOf($person)[0]->public_id, $carried[0]->idempotencyKey, 'The record\'s id is the idempotency key.');
        $this->assertSame('security.passwordChanged', $this->messagesOf($person)[0]->notification_key);
        $this->assertNotNull($this->messagesOf($person)[0]->sent_at);
    }

    public function test_a_hook_about_somebody_else_tells_nobody_else(): void
    {
        $this->transport();
        $person = $this->people->person();
        $bystander = $this->people->person();

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $this->assertCount(1, $this->messagesOf($person));
        $this->assertSame([], $this->messagesOf($bystander));
        $this->assertCount(1, $this->outbox->carried);
    }

    public function test_a_notification_switched_off_is_not_sent_and_one_that_cannot_be_switched_off_is(): void
    {
        $this->transport();
        $optional = $this->declareNotification(canBeTurnedOff: true);
        $preferences = new ChosenPreferences;
        $preferences->off = [$optional->key, 'security.passwordChanged'];
        $this->app->instance(NotificationPreferences::class, $preferences);
        $person = $this->people->person();

        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $person->public_id]));
        $this->assertSame([], $this->messagesOf($person), 'Switched off, it is not sent.');
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->assertSame([['email', 'sent']], $this->channelStates($person), 'A security notice cannot be switched off.');

        $preferences->off = [];
        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $person->public_id]));
        $this->assertCount(2, $this->messagesOf($person), 'Switched back on, it is sent.');
    }

    public function test_a_person_who_chose_no_channel_for_a_notice_that_cannot_be_switched_off_still_gets_it_on_its_own(): void
    {
        $this->transport();
        $preferences = new ChosenPreferences;
        $preferences->channels['security.passwordChanged'] = [];
        $this->app->instance(NotificationPreferences::class, $preferences);
        $person = $this->people->person();

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $this->assertSame([['email', 'sent']], $this->channelStates($person));
    }

    public function test_an_address_on_the_do_not_send_list_is_skipped_and_the_next_channel_is_tried(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);
        DB::transaction(fn (): bool => $this->app->make(DoNotSendList::class)->add(strtoupper($this->emailOf($person)), NotWorkingReason::Bounced, null));

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $this->assertSame([['chatDirectMessage', 'sent']], $this->channelStates($person), 'The listed address, in any case, is never tried.');
        $this->assertSame([], $this->outbox->to($this->emailOf($person)));
        $this->assertCount(1, $this->outbox->to($account));
        $this->assertNull($this->outbox->to($account)[0]->subject, 'A direct message has no subject.');
    }

    public function test_a_channel_that_fails_falls_back_to_the_next_allowed(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);
        $this->outbox->refused[] = $this->emailOf($person);
        $hook = $this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]);

        $this->listen($hook);
        $this->listen($hook);

        $this->assertSame([['email', 'failed'], ['chatDirectMessage', 'sent']], $this->channelStates($person));
        $this->assertCount(1, $this->outbox->to($account), 'Delivered again, the hook sends the fallback no second time.');
        $this->assertTrue($this->log->has('warning', 'A transport refused the message'));
    }

    public function test_with_no_transport_for_a_channel_the_message_is_marked_failed_and_the_next_is_tried(): void
    {
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $this->assertSame([['email', 'failed'], ['chatDirectMessage', 'sent']], $this->channelStates($person));
        $this->assertCount(1, $this->outbox->to($account));
    }

    #[Group('slow')]
    public function test_a_notice_that_goes_everywhere_is_sent_on_every_channel_whatever_was_chosen(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $preferences = new ChosenPreferences;
        $preferences->channels['security.secondFactorReset'] = [Channel::Email];
        $this->app->instance(NotificationPreferences::class, $preferences);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);

        $this->listen($this->hook(HookName::SecondFactorReset, ['personId' => $person->public_id]));

        $this->assertSame([['email', 'sent'], ['chatDirectMessage', 'sent']], $this->channelStates($person));
        $this->assertCount(1, $this->outbox->to($account));
    }

    public function test_a_chosen_channel_order_is_obeyed(): void
    {
        $this->transport();
        $chat = $this->transport(['carriesChat']);
        $preferences = new ChosenPreferences;
        $preferences->channels['security.passwordChanged'] = [Channel::ChatDirectMessage, Channel::Email];
        $this->app->instance(NotificationPreferences::class, $preferences);
        $person = $this->people->person();
        $this->tieChat($person, $chat);

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $this->assertSame([['chatDirectMessage', 'sent']], $this->channelStates($person));
    }

    public function test_a_notification_whose_reason_no_longer_holds_is_not_sent(): void
    {
        $this->transport();
        $reason = new ScriptedReason;
        $this->app->instance(ScriptedReason::class, $reason);
        $entry = $this->declareNotification(reason: ScriptedReason::class);
        $person = $this->people->person();
        $notifier = $this->app->make(Notifier::class);
        $target = new NotificationTarget(Recipient::person($person), ['name' => $person->display_name, 'link' => '']);

        $reason->holds = false;
        $this->asJob(function () use ($notifier, $entry, $target): void {
            $notifier->send($entry->key, $target, $this->ids->next()->value);
        });
        $this->assertSame([], $this->messagesOf($person));
        $this->assertSame(1, $reason->asked, 'It is asked as it sends.');

        $reason->holds = true;
        $this->asJob(function () use ($notifier, $entry, $target): void {
            $notifier->send($entry->key, $target, $this->ids->next()->value);
        });
        $this->assertSame([['email', 'sent']], $this->channelStates($person));
    }

    public function test_optional_notifications_are_capped_for_a_day_and_security_notices_are_not(): void
    {
        $this->transport();
        $this->settings->set(NotificationSettings::OPTIONAL_PER_DAY, 1);
        $this->declareNotification(canBeTurnedOff: true);
        $person = $this->people->person();

        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $person->public_id]));
        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $person->public_id]));
        $this->assertCount(1, $this->messagesOf($person), 'The second is over the cap.');
        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));
        $this->assertCount(2, $this->messagesOf($person));

        $this->travelTo(now()->addDay());
        $this->listen($this->hook(HookName::PersonUpdated, ['personId' => $person->public_id]));
        $this->assertCount(3, $this->messagesOf($person), 'A new day has a new cap.');
    }

    public function test_a_person_with_no_working_channel_is_sent_nothing_and_the_log_says_so(): void
    {
        $person = $this->people->person();
        DB::transaction(fn (): bool => $this->app->make(DoNotSendList::class)->add($this->emailOf($person), NotWorkingReason::Complained, null));

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $this->assertSame([], $this->messagesOf($person));
        $this->assertTrue($this->log->has('info', 'Notification sent on no channel'));
    }

    public function test_a_hook_naming_a_person_who_no_longer_stands_tells_nobody(): void
    {
        $this->transport();

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $this->unknownId()->value]));

        $this->assertSame([], $this->outbox->carried);
    }
}
