<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Notifications\Channel;
use App\Services\Notifications\MessageTransports;
use App\Support\Notifications\Destination;
use App\Support\Notifications\NotificationSettings;
use App\Support\Settings\SettingChecks;

/**
 * Which message transport sends email (docs/design.md INT-13): the one the setting names, and with no
 * choice made the first in name order that carries email; a direct message still goes by the transport
 * its account is at, whatever the setting says. The setting takes only an installed transport that
 * carries email.
 */
final class EmailTransportChoiceTest extends NotificationsTestCase
{
    public function test_email_goes_by_the_transport_the_setting_names_and_by_the_first_in_name_order_without_one(): void
    {
        $one = $this->transport(['carriesEmail', 'carriesChat']);
        $other = $this->transport(['carriesEmail', 'carriesChat']);
        [$first, $second] = strcmp($one->name(), $other->name()) < 0 ? [$one, $other] : [$other, $one];
        $email = new Destination('someone@example.org', null, null);

        $this->assertSame($first->name(), $this->handedFor(Channel::Email, $email), 'With no choice made, the first in name order.');
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, $second->id->value);
        $this->assertSame($second->name(), $this->handedFor(Channel::Email, $email));
        $this->assertSame($first->name(), $this->handedFor(Channel::ChatDirectMessage, new Destination('U0SAMPLE', null, $first->recordId)), 'A direct message goes by its account\'s transport.');
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, $this->ids->next()->value);
        $this->assertNull($this->handedFor(Channel::Email, $email), 'A chosen transport that is not there sends nothing, rather than another.');
    }

    public function test_the_setting_takes_an_installed_transport_that_carries_email_or_nothing(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $email = $this->transport(['carriesEmail']);
        $chat = $this->transport(['carriesChat']);

        $this->assertNull($checks->problem(NotificationSettings::EMAIL_TRANSPORT, ''));
        $this->assertNull($checks->problem(NotificationSettings::EMAIL_TRANSPORT, $email->id->value));
        $this->assertNotNull($checks->problem(NotificationSettings::EMAIL_TRANSPORT, $chat->id->value), 'A transport that carries no email.');
        $this->assertNotNull($checks->problem(NotificationSettings::EMAIL_TRANSPORT, $this->ids->next()->value), 'An id no transport has.');
        $this->assertNotNull($checks->problem(NotificationSettings::EMAIL_TRANSPORT, 'the first one'));
    }

    /**
     * The name of the provider the transports hand a message to, or null for none.
     *
     * @param  Channel  $channel  The channel.
     * @param  Destination  $destination  Where it goes.
     */
    private function handedFor(Channel $channel, Destination $destination): ?string
    {
        return $this->app->make(MessageTransports::class)->for($channel, $destination)?->provider->name();
    }
}
