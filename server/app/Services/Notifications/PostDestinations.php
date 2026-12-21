<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\Capabilities\MessageDestinationList;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The destinations a post may go to at one message transport (docs/design.md MSG-12, SLK-1): the one place
 * the transport is asked for them, now, through the guard that calls every plugin, in the transport's order.
 * The transports' own list of destinations and a post's check of its destinations both ask here, so neither
 * calls a plugin of its own.
 */
final readonly class PostDestinations
{
    /**
     * @param  PluginRegistry  $registry  The plugins that are on and fit.
     */
    public function __construct(private PluginRegistry $registry) {}

    /**
     * The destinations a transport lists now.
     *
     * @param  PublicId  $pluginId  The transport.
     * @return list<MessageDestination>|Refusal None for a transport that posts to no destination; a refusal with
     *                                          code `notFound` for a plugin that is not a message transport that
     *                                          is on and fits, and `unavailable` when the transport cannot tell now.
     */
    public function list(PublicId $pluginId): array|Refusal
    {
        $listed = $this->listed($pluginId);

        return $listed instanceof Refusal ? $listed : $listed->destinations;
    }

    /**
     * The destinations a transport lists now, and whether its outside system holds more than it listed.
     *
     * @param  PublicId  $pluginId  The transport.
     * @return MessageDestinationList|Refusal As {@see list()}.
     */
    public function listed(PublicId $pluginId): MessageDestinationList|Refusal
    {
        $plugin = null;
        foreach ($this->registry->ofCapability(Capability::MessageTransportInterface) as $handed) {
            $plugin = $handed->id->value === $pluginId->value ? $handed : $plugin;
        }
        if ($plugin === null) {
            return StandardRefusals::notFound();
        }
        if (! $plugin->can(MessageTransportAbility::PostsToDestinations)) {
            return new MessageDestinationList([]);
        }
        $transport = $this->registry->messageTransport($plugin);
        $destinations = $transport instanceof Refusal ? $transport : $transport->listDestinations();
        if ($destinations instanceof Refusal) {
            return $destinations->code === RefusalCode::Unavailable ? $destinations : new Refusal(RefusalCode::Unavailable, "The {$plugin->name()} plugin cannot list its destinations now.", 'The plugin refused to list its destinations.');
        }

        return $destinations;
    }
}
