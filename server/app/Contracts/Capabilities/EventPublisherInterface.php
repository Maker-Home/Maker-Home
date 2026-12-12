<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Refusal;

/**
 * The `eventPublisherInterface` capability (docs/design.md section 6.2, EVT-13, EVT-38): publishes an event
 * to one outside place, a calendar or a site of listings, updates what it published when the event changes,
 * and unpublishes it when the event is canceled. Each listing links back to the event's page here, where a
 * person registers and pays.
 *
 * The core decides which events go to which place, and when (P14). A publisher carries out one call at a
 * time, and is handed what the public may read of the event ({@see EventListingRequest}) and nothing of a
 * person. The outside place's id for a listing is kept on the core's record of the listing, and the core
 * hands it back to update or unpublish what was published.
 *
 * Every call carries an idempotency key made by the core from the listing it serves, which a publisher
 * passes to an outside place that takes one, so that a call asked again publishes nothing twice. A refusal
 * with code `unavailable` is asked again by the job queue. A refusal of any other code says the place will
 * not take the listing by program, and the listing waits for a person to post it by hand. A publisher that
 * throws, runs past its time or answers what this contract does not allow is a plugin fault, and never holds
 * the event back (P8, INT-11).
 *
 * The contract names no optional abilities (INT-4).
 */
interface EventPublisherInterface extends PluginInterface
{
    /** The contract's version (INT-12). */
    public const string VERSION = '3';

    /**
     * Publish an event to the place, as a new listing.
     *
     * @param  EventListingRequest  $listing  What the listing says.
     * @return PublishedEventListing|Refusal The place's id for the listing and its url there; a refusal
     *                                       with code `unavailable` when the place cannot take it now, and
     *                                       of any other code when it will not take it by program.
     */
    public function publish(EventListingRequest $listing): PublishedEventListing|Refusal;

    /**
     * Update a listing it published to say what the event now says.
     *
     * @param  string  $externalId  The place's id for the listing, as {@see publish()} answered it.
     * @param  EventListingRequest  $listing  What the listing now says.
     * @return true|Refusal True once the place has the update; a refusal as {@see publish()}.
     */
    public function update(string $externalId, EventListingRequest $listing): true|Refusal;

    /**
     * Unpublish a listing it published, because the event is canceled. The listing is handed as it stands,
     * for a place that keeps a canceled listing in view.
     *
     * @param  string  $externalId  The place's id for the listing, as {@see publish()} answered it.
     * @param  EventListingRequest  $listing  What the listing says.
     * @return true|Refusal True once the place has the cancellation; a refusal as {@see publish()}.
     */
    public function unpublish(string $externalId, EventListingRequest $listing): true|Refusal;
}
