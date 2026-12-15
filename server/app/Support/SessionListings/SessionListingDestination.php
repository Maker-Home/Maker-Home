<?php

declare(strict_types=1);

namespace App\Support\SessionListings;

use App\Contracts\Referable;
use App\Enums\Integrations\Capability;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;

/**
 * A place a session can be posted to (docs/design.md EVT-13, EVT-38, SLK-5): a plugin that is a session
 * publisher, or a message transport that posts to a destination. It is named by its plugin's id and its
 * manifest's name, and the core never names which plugin it is (P3).
 */
final readonly class SessionListingDestination implements Referable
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

    /**
     * The place's id, as a reference names it: its plugin's.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->id();
    }

    /**
     * The place's name, as a reference names it: its plugin's manifest's.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name();
    }
}
