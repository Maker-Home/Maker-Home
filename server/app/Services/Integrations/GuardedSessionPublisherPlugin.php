<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\PublishedSessionListing;
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\SessionListingRequest;
use App\Contracts\Capabilities\SessionPublisherInterface;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * A session publisher as the core is handed it (docs/design.md INT-11, EVT-13): every call goes through the
 * guard. A listing the publisher posted is answered as posted even when the call ran past its time, since it would be posted
 * twice if it were posted again and the place's id for the first would be lost. A change or a cancellation
 * asked again does no harm, so a late one is asked again.
 */
final readonly class GuardedSessionPublisherPlugin implements SessionPublisherInterface
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  SessionPublisherInterface  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private SessionPublisherInterface $inner,
    ) {}

    /**
     * The plugin's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestResult|Refusal
    {
        return $this->guard->call($this->plugin, 'sessionPublisherInterface.selfTest', fn (): SelfTestResult|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestResult);
    }

    /**
     * Publish a listing, guarded.
     *
     * @param  SessionListingRequest  $listing  What the listing says.
     */
    #[\Override]
    public function publish(SessionListingRequest $listing): PublishedSessionListing|Refusal
    {
        return $this->guard->call($this->plugin, 'sessionPublisherInterface.publish', fn (): PublishedSessionListing|Refusal => $this->inner->publish($listing), static fn (mixed $answer): bool => $answer instanceof PublishedSessionListing, keepLateAnswer: true);
    }

    /**
     * Update a listing, guarded.
     *
     * @param  string  $externalId  The place's id for the listing.
     * @param  SessionListingRequest  $listing  What the listing now says.
     */
    #[\Override]
    public function update(string $externalId, SessionListingRequest $listing): true|Refusal
    {
        return $this->guard->call($this->plugin, 'sessionPublisherInterface.update', fn (): true|Refusal => $this->inner->update($externalId, $listing), static fn (mixed $answer): bool => $answer === true);
    }

    /**
     * Unpublish a listing, guarded.
     *
     * @param  string  $externalId  The place's id for the listing.
     * @param  SessionListingRequest  $listing  What the listing says.
     */
    #[\Override]
    public function unpublish(string $externalId, SessionListingRequest $listing): true|Refusal
    {
        return $this->guard->call($this->plugin, 'sessionPublisherInterface.unpublish', fn (): true|Refusal => $this->inner->unpublish($externalId, $listing), static fn (mixed $answer): bool => $answer === true);
    }
}
