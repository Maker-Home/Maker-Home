<?php

declare(strict_types=1);

namespace App\Support\EventListings;

use App\Enums\Integrations\Capability;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;

/**
 * A place an event can be posted to (docs/design.md EVT-13, EVT-38, SLK-5): a plugin that is an event
 * publisher, or a message transport that posts to a shared place. It is named by its plugin's id and its
 * manifest's name, and the core never names which plugin it is (P3).
 */
final readonly class EventListingPlace
{
    /**
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function __construct(public InstalledPlugin $plugin) {}

    /**
     * The place's id: its plugin's.
     */
    public function id(): PublicId
    {
        return $this->plugin->id;
    }

    /**
     * The place's name: its plugin's manifest's.
     */
    public function name(): string
    {
        return $this->plugin->name();
    }

    /**
     * Whether it is a message transport, which posts a notice for each call, rather than a publisher.
     */
    public function isTransport(): bool
    {
        return $this->plugin->manifest->capability === Capability::MessageTransportInterface;
    }
}
