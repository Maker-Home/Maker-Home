<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\NotificationPreferences;
use App\Enums\Catalogue\HookName;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\Channel;
use App\Services\Notifications\MessageTransports;
use App\Support\Notifications\NotificationSettings;
use App\Support\Notifications\TextSettings;
use Tests\Support\Notifications\ChosenPreferences;

/**
 * A channel no transport on carries is never offered (docs/design.md NTF-6, MSG-1, INT-13): the
 * transports say which channels are carried by the rule a message is handed over by, and a notice goes on
 * the carried channels alone, with nothing recorded or logged for the others. The organization's read
 * names the transport that carries email and the one that carries texts, and leaves each out while none
 * does.
 */
final class CarriedChannelsTest extends NotificationsTestCase
{
    public function test_email_is_carried_by_the_transport_the_setting_names_while_it_is_on_or_by_any_while_it_names_none(): void
    {
        $transports = $this->app->make(MessageTransports::class);
        $this->assertFalse($transports->carried(Channel::Email), 'No transport at all.');

        $on = $this->transport(['carriesEmail']);
        $this->assertTrue($transports->carried(Channel::Email), 'None named, one on.');

        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, $on->id->value);
        $this->assertTrue($transports->carried(Channel::Email), 'Named and on.');

        $off = $this->transport(['carriesEmail'], PluginState::Off);
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, $off->id->value);
        $this->assertFalse($transports->carried(Channel::Email), 'Named and off, while another that is on carries email.');
    }

    public function test_a_direct_message_is_carried_by_any_transport_on_that_carries_chat(): void
    {
        $transports = $this->app->make(MessageTransports::class);
        $this->transport(['carriesEmail']);
        $this->assertFalse($transports->carried(Channel::ChatDirectMessage));

        $this->transport(['carriesChat']);
        $this->assertTrue($transports->carried(Channel::ChatDirectMessage));
    }

    public function test_a_notice_skips_an_uncarried_channel_the_person_chose_with_nothing_recorded_or_logged_for_it(): void
    {
        $chat = $this->transport(['carriesChat']);
        $preferences = new ChosenPreferences;
        $preferences->channels['security.passwordChanged'] = [Channel::Email, Channel::ChatDirectMessage];
        $this->swap(NotificationPreferences::class, $preferences);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $this->assertSame([['chatDirectMessage', 'sent']], $this->channelStates($person), 'No message is recorded on email.');
        $this->assertCount(1, $this->outbox->to($account));
        $this->assertSame([], $this->log->messages('warning'));
    }

    public function test_a_notice_that_goes_everywhere_goes_on_the_carried_channels_alone(): void
    {
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $account = $this->tieChat($person, $chat);

        $this->listen($this->hook(HookName::SecondFactorReset, ['personId' => $person->public_id]));

        $this->assertSame([['chatDirectMessage', 'sent']], $this->channelStates($person));
        $this->assertCount(1, $this->outbox->to($account));
        $this->assertSame([], $this->log->messages('warning'));
    }

    public function test_a_notice_with_no_carried_channel_is_sent_on_none_and_records_nothing(): void
    {
        $person = $this->people->person();

        $this->listen($this->hook(HookName::PasswordChanged, ['personId' => $person->public_id]));

        $this->assertSame([], $this->messagesOf($person));
        $this->assertTrue($this->log->has('info', 'Notification sent on no channel'));
        $this->assertSame([], $this->log->messages('warning'));
    }

    public function test_the_organization_names_the_transports_that_carry_email_and_texts_and_leaves_each_out_while_none_does(): void
    {
        $answer = (array) $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->json();
        $this->assertArrayNotHasKey('emailTransportName', $answer);
        $this->assertArrayNotHasKey('textTransportName', $answer);

        $email = $this->transport(['carriesEmail']);
        $text = $this->transport(['carriesText']);
        $this->settings->set(TextSettings::TRANSPORT, $text->id->value);
        $answer = (array) $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->json();
        $this->assertSame($email->name(), $answer['emailTransportName'] ?? null);
        $this->assertSame($text->name(), $answer['textTransportName'] ?? null);

        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, $text->id->value);
        $answer = (array) $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->json();
        $this->assertArrayNotHasKey('emailTransportName', $answer, 'A setting naming a transport that carries no email leaves email carried by none.');
    }
}
