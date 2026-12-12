<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\SettingsReader;
use App\Contracts\System\Alerts;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Services\Notifications\MessageTransports;
use App\Support\Notifications\Destination;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\System\SystemSettings;

/**
 * Posts an alert to the destination the settings name, at the message transport they name
 * (docs/design.md LOG-5, SLK-6, MSG-1): straight to the transport, inside its guard, with no message
 * record and no job, so an alert still goes out when the job queue or the scheduler is what failed. Where
 * it goes is read from the database, so an outage of the database itself posts nothing: the health
 * address is what reports that (OPS-4).
 *
 * The transport is the one the setting names by its id, only while it is on and carries posts to a
 * destination; the core never names a plugin. Nothing is posted while either setting is empty.
 */
final readonly class ChannelAlerts implements Alerts
{
    /**
     * @param  SettingsReader  $settings  Where alerts go.
     * @param  MessageTransports  $transports  The transport that carries them.
     */
    public function __construct(
        private SettingsReader $settings,
        private MessageTransports $transports,
    ) {}

    /**
     * Post one alert to the destination set.
     *
     * @param  string  $text  The alert, plain text.
     * @param  string  $idempotencyKey  What the transport is given.
     */
    #[\Override]
    public function post(string $text, string $idempotencyKey): true|Refusal
    {
        $pluginId = PublicId::fromText($this->settings->text(SystemSettings::ALERT_TRANSPORT));
        $destination = trim($this->settings->text(SystemSettings::ALERT_DESTINATION));
        $installed = $pluginId instanceof PublicId ? $this->transports->installed($pluginId) : null;
        $handed = $installed === null || $installed->recordId === null || $destination === ''
            ? null
            : $this->transports->for(Channel::ChatChannel, new Destination(null, $destination, $installed->recordId));
        if ($handed === null) {
            return new Refusal(
                RefusalCode::ChannelUnsupported,
                'No destination is set for alerts, or its transport is not on.',
                'Set alertTransport to a message transport that is in use and posts to destinations, and alertDestination to a destination there.',
            );
        }
        $sent = $handed->transport->send(new OutgoingMessage($idempotencyKey, Channel::ChatChannel->carriedAs(), MessageRecipient::destination($destination), null, $text));

        return $sent instanceof Refusal ? $sent : true;
    }
}
