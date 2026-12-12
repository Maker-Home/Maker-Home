<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\EventListingRequest;
use App\Contracts\Capabilities\EventPublisherInterface;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\PluginStatus;
use App\Contracts\Capabilities\PublishedEventListing;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * A working event publisher in memory (docs/design.md INT-5, EVT-13): it keeps each listing it posted by
 * its own id, with what the listing says now and whether it is canceled. A post asked again with the same
 * idempotency key answers the listing the first one posted, as a place that takes a key does. A listing it
 * never posted is not found. Made for a place posted by hand, it refuses every call, as a place that gives a
 * program no way in does, so each listing waits for a person.
 */
final class FakeEventPublisherPlugin implements EventPublisherInterface, PluginStatus
{
    /** The address its listings are at, before each one's id. */
    public const string ADDRESS = 'https://listings.example.org/events/';

    /** @var array<string, array{listing: EventListingRequest, canceled: bool}> What it holds, by its own id. */
    private array $held = [];

    /** @var array<string, string> Its own id for each listing, by the key it was posted with. */
    private array $byKey = [];

    /**
     * @param  bool  $byHand  Whether it stands for a place that takes listings only by hand.
     */
    public function __construct(private readonly bool $byHand = false) {}

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, 'The fake listing site is ready.');
    }

    /**
     * Publish a listing once for its key.
     *
     * @param  EventListingRequest  $listing  What the listing says.
     */
    #[\Override]
    public function publish(EventListingRequest $listing): PublishedEventListing|Refusal
    {
        if ($this->byHand) {
            return self::onlyByHand();
        }
        $id = $this->byKey[$listing->idempotencyKey] ?? 'listing-'.(count($this->held) + 1);
        if (! isset($this->held[$id])) {
            $this->byKey[$listing->idempotencyKey] = $id;
            $this->held[$id] = ['listing' => $listing, 'canceled' => false];
        }

        return new PublishedEventListing($id, self::ADDRESS.$id);
    }

    /**
     * Update a listing it holds.
     *
     * @param  string  $externalId  Its id for the listing.
     * @param  EventListingRequest  $listing  What the listing now says.
     */
    #[\Override]
    public function update(string $externalId, EventListingRequest $listing): true|Refusal
    {
        if ($this->byHand) {
            return self::onlyByHand();
        }
        if (! isset($this->held[$externalId])) {
            return StandardRefusals::notFound();
        }
        $this->held[$externalId]['listing'] = $listing;

        return true;
    }

    /**
     * Unpublish a listing it holds: mark it as canceled.
     *
     * @param  string  $externalId  Its id for the listing.
     * @param  EventListingRequest  $listing  What the listing says.
     */
    #[\Override]
    public function unpublish(string $externalId, EventListingRequest $listing): true|Refusal
    {
        if ($this->byHand) {
            return self::onlyByHand();
        }
        if (! isset($this->held[$externalId])) {
            return StandardRefusals::notFound();
        }
        $this->held[$externalId] = ['listing' => $listing, 'canceled' => true];

        return true;
    }

    /**
     * The refusal of a place that gives a program no way in.
     */
    private static function onlyByHand(): Refusal
    {
        return new Refusal(RefusalCode::PermissionMissing, 'This place takes no listing from a program. Post it there by hand, then mark it posted.', 'The fake place is made to be posted by hand.');
    }

    /**
     * What a listing it holds says now; null for one it never posted.
     *
     * @param  string  $externalId  Its id for the listing.
     */
    public function listing(string $externalId): ?EventListingRequest
    {
        return ($this->held[$externalId] ?? null)['listing'] ?? null;
    }

    /**
     * Whether a listing it holds is canceled.
     *
     * @param  string  $externalId  Its id for the listing.
     */
    public function isCanceled(string $externalId): bool
    {
        return ($this->held[$externalId] ?? null)['canceled'] ?? false;
    }

    /**
     * How many listings it holds.
     */
    public function count(): int
    {
        return count($this->held);
    }

    /**
     * It gives one line of detail of itself, as a plugin that declares it may.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function details(): array
    {
        return [new PluginFact('Type', 'A fake listing site in memory')];
    }

    /**
     * None: it meets no problem with its settings that it keeps.
     *
     * @return list<PluginProblem>
     */
    #[\Override]
    public function problems(): array
    {
        return [];
    }
}
