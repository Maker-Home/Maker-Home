<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\NotificationWordings;
use App\Support\EventListings\EventListingDestination;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\TransportDestination;

/**
 * The destinations an event can be posted to (docs/design.md EVT-13, EVT-38, SLK-5, P6), worked out at each read
 * and never stored: each plugin in use that is an event publisher, and each message transport in use that
 * posts to a destination and has at least one destination set on the notice of an event posted. A plugin
 * the registry hands to nothing, one held back on a developer's machine among them, is no destination. The core
 * names no plugin (P3).
 */
final readonly class EventListingDestinations
{
    /**
     * @param  PluginRegistry  $registry  The plugins.
     * @param  NotificationCatalogue  $catalogue  The notices a transport posts.
     * @param  NotificationWordings  $wordings  The destinations set on each.
     */
    public function __construct(
        private PluginRegistry $registry,
        private NotificationCatalogue $catalogue,
        private NotificationWordings $wordings,
    ) {}

    /**
     * Every destination an event can be posted to now, by name.
     *
     * @return list<EventListingDestination>
     */
    public function all(): array
    {
        $destinations = array_map(static fn (InstalledPlugin $plugin): EventListingDestination => new EventListingDestination($plugin), $this->registry->ofCapability(Capability::EventPublisherInterface));
        $posted = $this->destinations(EventListingNotices::POSTED);
        foreach ($this->registry->ofCapability(Capability::MessageTransportInterface) as $plugin) {
            if (! $plugin->can(MessageTransportAbility::PostsToDestinations)) {
                continue;
            }
            foreach ($posted as $destination) {
                if ($destination->pluginId->value === $plugin->id->value) {
                    $destinations[] = new EventListingDestination($plugin);

                    break;
                }
            }
        }
        usort($destinations, static fn (EventListingDestination $one, EventListingDestination $other): int => strcmp($one->name(), $other->name()));

        return $destinations;
    }

    /**
     * The place of a listing, by its plugin's row key, whatever the plugin's state; null where its folder
     * is gone or it is no longer a publisher or a transport.
     *
     * @param  int  $recordId  The plugin's row key.
     */
    public function ofRecord(int $recordId): ?EventListingDestination
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->recordId === $recordId && in_array($plugin->manifest->capability, [Capability::EventPublisherInterface, Capability::MessageTransportInterface], true)) {
                return new EventListingDestination($plugin);
            }
        }

        return null;
    }

    /**
     * The destinations set on a notice at one transport.
     *
     * @param  string  $key  The notice's key.
     * @param  EventListingDestination  $destination  The transport.
     * @return list<TransportDestination>
     */
    public function destinationsAt(string $key, EventListingDestination $destination): array
    {
        return array_values(array_filter($this->destinations($key), static fn (TransportDestination $shared): bool => $shared->pluginId->value === $destination->id()->value));
    }

    /**
     * The destinations set on a notice.
     *
     * @param  string  $key  The notice's key.
     * @return list<TransportDestination>
     *
     * @throws \LogicException When the notice is not declared.
     */
    private function destinations(string $key): array
    {
        $entry = $this->catalogue->find($key) ?? throw new \LogicException("The notice {$key} is declared.");

        return $this->wordings->destinationsOf($entry);
    }
}
