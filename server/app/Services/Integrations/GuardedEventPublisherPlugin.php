<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\EventListingRequest;
use App\Contracts\Capabilities\EventPublisherInterface;
use App\Contracts\Capabilities\PublishedEventListing;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * An event publisher as the core is handed it (docs/design.md INT-11, EVT-13): every call goes through the
 * guard. A listing the publisher posted is answered as posted even when the call ran past its time, since it would be posted
 * twice if it were posted again and the place's id for the first would be lost. A change or a cancellation
 * asked again does no harm, so a late one is asked again.
 */
final readonly class GuardedEventPublisherPlugin implements EventPublisherInterface
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  EventPublisherInterface  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private EventPublisherInterface $inner,
    ) {}

    /**
     * The plugin's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->guard->call($this->plugin, 'eventPublisherInterface.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Publish a listing, guarded.
     *
     * @param  EventListingRequest  $listing  What the listing says.
     */
    #[\Override]
    public function publish(EventListingRequest $listing): PublishedEventListing|Refusal
    {
        return $this->guard->call($this->plugin, 'eventPublisherInterface.publish', fn (): PublishedEventListing|Refusal => $this->inner->publish($listing), static fn (mixed $answer): bool => $answer instanceof PublishedEventListing, keepLateAnswer: true);
    }

    /**
     * Update a listing, guarded.
     *
     * @param  string  $externalId  The place's id for the listing.
     * @param  EventListingRequest  $listing  What the listing now says.
     */
    #[\Override]
    public function update(string $externalId, EventListingRequest $listing): true|Refusal
    {
        return $this->guard->call($this->plugin, 'eventPublisherInterface.update', fn (): true|Refusal => $this->inner->update($externalId, $listing), static fn (mixed $answer): bool => $answer === true);
    }

    /**
     * Unpublish a listing, guarded.
     *
     * @param  string  $externalId  The place's id for the listing.
     * @param  EventListingRequest  $listing  What the listing says.
     */
    #[\Override]
    public function unpublish(string $externalId, EventListingRequest $listing): true|Refusal
    {
        return $this->guard->call($this->plugin, 'eventPublisherInterface.unpublish', fn (): true|Refusal => $this->inner->unpublish($externalId, $listing), static fn (mixed $answer): bool => $answer === true);
    }
}
