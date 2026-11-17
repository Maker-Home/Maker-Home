<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\EventListingRequest;
use App\Contracts\Capabilities\EventPublisherInterface;
use App\Contracts\Capabilities\PostedEventListing;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * An event publisher as the core is handed it (docs/design.md INT-11, EVT-13): every call goes through the
 * guard, and a publisher kept for history only is asked to post, change or cancel nothing. A listing the
 * publisher posted is answered as posted even when the call ran past its time, since it would be posted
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
     * Post a listing, guarded.
     *
     * @param  EventListingRequest  $listing  What the listing says.
     */
    #[\Override]
    public function post(EventListingRequest $listing): PostedEventListing|Refusal
    {
        return $this->guard->refuseActing($this->plugin, 'eventPublisherInterface.post') ?? $this->guard->call($this->plugin, 'eventPublisherInterface.post', fn (): PostedEventListing|Refusal => $this->inner->post($listing), static fn (mixed $answer): bool => $answer instanceof PostedEventListing, keepLateAnswer: true);
    }

    /**
     * Change a listing, guarded.
     *
     * @param  string  $outsideId  The place's id for the listing.
     * @param  EventListingRequest  $listing  What the listing now says.
     */
    #[\Override]
    public function change(string $outsideId, EventListingRequest $listing): true|Refusal
    {
        return $this->guard->refuseActing($this->plugin, 'eventPublisherInterface.change') ?? $this->guard->call($this->plugin, 'eventPublisherInterface.change', fn (): true|Refusal => $this->inner->change($outsideId, $listing), static fn (mixed $answer): bool => $answer === true);
    }

    /**
     * Cancel a listing, guarded.
     *
     * @param  string  $outsideId  The place's id for the listing.
     * @param  EventListingRequest  $listing  What the listing says.
     */
    #[\Override]
    public function cancel(string $outsideId, EventListingRequest $listing): true|Refusal
    {
        return $this->guard->refuseActing($this->plugin, 'eventPublisherInterface.cancel') ?? $this->guard->call($this->plugin, 'eventPublisherInterface.cancel', fn (): true|Refusal => $this->inner->cancel($outsideId, $listing), static fn (mixed $answer): bool => $answer === true);
    }
}
