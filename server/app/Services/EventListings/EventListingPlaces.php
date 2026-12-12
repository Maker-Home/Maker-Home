<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\MessageTransportAbility;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\NotificationWordings;
use App\Support\EventListings\EventListingPlace;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\SharedPlace;

/**
 * The places an event can be posted to (docs/design.md EVT-13, EVT-38, SLK-5, P6), worked out at each read
 * and never stored: each plugin in use that is an event publisher, and each message transport in use that
 * posts to a shared place and has at least one shared place set on the notice of an event posted. A plugin
 * the registry hands to nothing, one held back on a developer's machine among them, is no place. The core
 * names no plugin (P3).
 */
final readonly class EventListingPlaces
{
    /**
     * @param  PluginRegistry  $registry  The plugins.
     * @param  NotificationCatalogue  $catalogue  The notices a transport posts.
     * @param  NotificationWordings  $wordings  The shared places set on each.
     */
    public function __construct(
        private PluginRegistry $registry,
        private NotificationCatalogue $catalogue,
        private NotificationWordings $wordings,
    ) {}

    /**
     * Every place an event can be posted to now, by name.
     *
     * @return list<EventListingPlace>
     */
    public function all(): array
    {
        $places = array_map(static fn (InstalledPlugin $plugin): EventListingPlace => new EventListingPlace($plugin), $this->registry->ofCapability(Capability::EventPublisherInterface));
        $posted = $this->sharedPlaces(EventListingNotices::POSTED);
        foreach ($this->registry->ofCapability(Capability::MessageTransportInterface) as $plugin) {
            if (! $plugin->can(MessageTransportAbility::PostsToDestinations)) {
                continue;
            }
            foreach ($posted as $place) {
                if ($place->pluginId->value === $plugin->id->value) {
                    $places[] = new EventListingPlace($plugin);

                    break;
                }
            }
        }
        usort($places, static fn (EventListingPlace $one, EventListingPlace $other): int => strcmp($one->name(), $other->name()));

        return $places;
    }

    /**
     * The place of a listing, by its plugin's row key, whatever the plugin's state; null where its folder
     * is gone or it is no longer a publisher or a transport.
     *
     * @param  int  $recordId  The plugin's row key.
     */
    public function ofRecord(int $recordId): ?EventListingPlace
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->recordId === $recordId && in_array($plugin->manifest->capability, [Capability::EventPublisherInterface, Capability::MessageTransportInterface], true)) {
                return new EventListingPlace($plugin);
            }
        }

        return null;
    }

    /**
     * The shared places set on a notice at one transport.
     *
     * @param  string  $key  The notice's key.
     * @param  EventListingPlace  $place  The transport.
     * @return list<SharedPlace>
     */
    public function sharedPlacesAt(string $key, EventListingPlace $place): array
    {
        return array_values(array_filter($this->sharedPlaces($key), static fn (SharedPlace $shared): bool => $shared->pluginId->value === $place->id()->value));
    }

    /**
     * The shared places set on a notice.
     *
     * @param  string  $key  The notice's key.
     * @return list<SharedPlace>
     *
     * @throws \LogicException When the notice is not declared.
     */
    private function sharedPlaces(string $key): array
    {
        $entry = $this->catalogue->find($key) ?? throw new \LogicException("The notice {$key} is declared.");

        return $this->wordings->sharedPlacesOf($entry);
    }
}
