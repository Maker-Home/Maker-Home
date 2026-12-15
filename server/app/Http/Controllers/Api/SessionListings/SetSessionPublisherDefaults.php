<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionListings;

use App\Http\Requests\SessionListings\SetSessionPublisherDefaultsRequest;
use App\Http\Resources\SessionListings\SessionPublisher;
use App\Services\SessionListings\SessionListingDestinations;
use App\Services\SessionListings\SessionPublisherDefaultRepository;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\SessionListings\SessionListingDestination;

/**
 * Set whether a destination posts each type of program by default (docs/design.md EVT-38, EVT-1): a session of a class and a
 * session of an event, both sent, written whole and audited as whoever set them, a person or an integration key.
 * It holds for every session not yet published where whoever manages it chose nothing for the destination; a session
 * already published keeps its listings as they are. A repeat writes nothing. A plugin that is no destination a
 * session can be posted to now is not found.
 */
final readonly class SetSessionPublisherDefaults
{
    /**
     * @param  SessionListingDestinations  $destinations  The destinations.
     * @param  SessionPublisherDefaultRepository  $defaults  The destinations' defaults.
     */
    public function __construct(
        private SessionListingDestinations $destinations,
        private SessionPublisherDefaultRepository $defaults,
    ) {}

    /**
     * Set them.
     *
     * @param  SetSessionPublisherDefaultsRequest  $request  The defaults.
     * @param  InstalledPlugin  $publisherId  The plugin the path names.
     * @return SessionPublisher|Refusal A refusal with code `notFound` where the plugin is no destination a session can be posted to now.
     */
    public function __invoke(SetSessionPublisherDefaultsRequest $request, InstalledPlugin $publisherId): SessionPublisher|Refusal
    {
        $destination = null;
        foreach ($this->destinations->all() as $each) {
            $destination = $each->id()->value === $publisherId->id->value ? $each : $destination;
        }
        if (! $destination instanceof SessionListingDestination) {
            return StandardRefusals::notFound();
        }
        $this->defaults->set($destination, $request->defaults());

        return SessionPublisher::of($destination, $this->defaults->ofPlace($destination));
    }
}
