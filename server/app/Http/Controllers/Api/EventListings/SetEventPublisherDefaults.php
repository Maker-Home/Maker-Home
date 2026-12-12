<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventListings;

use App\Http\Requests\EventListings\SetEventPublisherDefaultsRequest;
use App\Http\Resources\EventListings\EventPublisher;
use App\Services\EventListings\EventListingPlaces;
use App\Services\EventListings\EventPublisherDefaultRepository;
use App\Support\Api\StandardRefusals;
use App\Support\EventListings\EventListingPlace;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Set whether a place posts each type of event by default (docs/design.md EVT-38, EVT-1): a class and a
 * general event, both sent, written whole and audited as whoever set them, a person or an integration key.
 * It holds for every event not yet published where whoever manages it chose nothing for the place; an event
 * already published keeps its listings as they are. A repeat writes nothing. A plugin that is no place an
 * event can be posted to now is not found.
 */
final readonly class SetEventPublisherDefaults
{
    /**
     * @param  EventListingPlaces  $places  The places.
     * @param  EventPublisherDefaultRepository  $defaults  The places' defaults.
     */
    public function __construct(
        private EventListingPlaces $places,
        private EventPublisherDefaultRepository $defaults,
    ) {}

    /**
     * Set them.
     *
     * @param  SetEventPublisherDefaultsRequest  $request  The defaults.
     * @param  InstalledPlugin  $publisherId  The plugin the path names.
     * @return EventPublisher|Refusal A refusal with code `notFound` where the plugin is no place an event can be posted to now.
     */
    public function __invoke(SetEventPublisherDefaultsRequest $request, InstalledPlugin $publisherId): EventPublisher|Refusal
    {
        $place = null;
        foreach ($this->places->all() as $each) {
            $place = $each->id()->value === $publisherId->id->value ? $each : $place;
        }
        if (! $place instanceof EventListingPlace) {
            return StandardRefusals::notFound();
        }
        $this->defaults->set($place, $request->defaults());

        return EventPublisher::of($place, $this->defaults->ofPlace($place));
    }
}
