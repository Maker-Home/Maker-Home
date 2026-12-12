<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Capabilities\MessageDestination;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The destinations a post may go to at one message transport (docs/design.md MSG-12, SLK-1): the one place
 * the transport is asked for them, now, through the guard that calls every plugin, in the order of its
 * settings. The transports' own list of destinations and a post's check of its destinations both ask here, so neither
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
        $plugin = null;
        foreach ($this->registry->ofCapability(Capability::MessageTransportInterface) as $handed) {
            $plugin = $handed->id->value === $pluginId->value ? $handed : $plugin;
        }
        if ($plugin === null) {
            return StandardRefusals::notFound();
        }
        if (! $plugin->can(MessageTransportAbility::PostsToDestinations)) {
            return [];
        }
        $transport = $this->registry->messageTransport($plugin);
        $destinations = $transport instanceof Refusal ? $transport : $transport->listDestinations();
        if ($destinations instanceof Refusal) {
            return $destinations->code === RefusalCode::Unavailable ? $destinations : new Refusal(RefusalCode::Unavailable, "The {$plugin->name()} plugin cannot list its destinations now.", 'The plugin refused to list its destinations.');
        }

        return $destinations;
    }
}
