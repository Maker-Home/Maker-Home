<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\BroadcastStatus;
use App\Enums\Broadcasts\DestinationState;
use App\Http\Resources\Broadcasts\Broadcast as BroadcastResource;
use App\Http\Resources\Broadcasts\BroadcastDestination;
use App\Http\Resources\Broadcasts\BroadcastLongVersion;
use App\Http\Resources\Broadcasts\BroadcastRecipientCount;
use App\Http\Resources\Broadcasts\BroadcastShortVersion;
use App\Http\Resources\Reference;
use App\Models\Announcements\Announcement;
use App\Models\Broadcasts\Broadcast;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\PublicId;

/**
 * The answer for a broadcast (docs/design.md MSG-4, MSG-8): its record, its results counted now, who ordered
 * its send where the caller is signed in or is an integration key, and, before its send starts, how many each channel would
 * reach now, counted as its preview counts them, and where its post to each destination stands, and the
 * announcement that holds it, where one does. A row of the list is answered without its lists, its
 * destinations and those counts, and a page's results, orderers and announcements are read in a fixed
 * number of statements.
 */
final readonly class BroadcastResources
{
    /**
     * @param  BroadcastRepository  $broadcasts  The lists and destinations of a broadcast.
     * @param  BroadcastResults  $results  What came of each send.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  BroadcastAudience  $audience  How many each channel would reach now.
     * @param  IntegrationKeyService  $keys  The id of the integration key that ordered a send.
     */
    public function __construct(
        private BroadcastRepository $broadcasts,
        private BroadcastResults $results,
        private PersonMentions $mentions,
        private BroadcastAudience $audience,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answer for one broadcast, whole.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  Caller  $caller  Who is asking.
     */
    public function one(Broadcast $broadcast, Caller $caller): BroadcastResource
    {
        return $this->of([$broadcast], $caller, false)[0];
    }

    /**
     * The answers for a page of broadcasts, as rows.
     *
     * @param  list<Broadcast>  $broadcasts  The broadcasts.
     * @param  Caller  $caller  Who is asking.
     * @return list<BroadcastResource>
     */
    public function rows(array $broadcasts, Caller $caller): array
    {
        return $this->of($broadcasts, $caller, true);
    }

    /**
     * The answers for some broadcasts, in their order.
     *
     * @param  list<Broadcast>  $broadcasts  The broadcasts.
     * @param  Caller  $caller  Who is asking.
     * @param  bool  $asRows  Whether they are a list's rows, which carry no lists, no destinations and no counts.
     * @return list<BroadcastResource>
     */
    private function of(array $broadcasts, Caller $caller, bool $asRows): array
    {
        $results = $this->results->of($broadcasts);
        $orderers = array_values(array_unique(array_filter(array_map(static fn (Broadcast $broadcast): ?int => $broadcast->ordered_by_person_id, $broadcasts))));
        $people = $orderers === [] ? [] : Person::query()->whereIn('id', $orderers)->get()->keyBy('id')->all();
        $orderingKeys = $this->keys->referencesOf(array_map(static fn (Broadcast $broadcast): ?int => $broadcast->ordered_by_integration_key_id, $broadcasts));
        $shown = $this->mentions->givenTo($caller);
        $announcements = $this->announcementsOf($broadcasts);
        $resources = [];
        foreach ($broadcasts as $broadcast) {
            $orderer = $broadcast->ordered_by_person_id === null ? null : ($people[$broadcast->ordered_by_person_id] ?? null);
            $resources[] = new BroadcastResource(
                $broadcast->publicId(),
                $broadcast->name,
                $broadcast->status(),
                $broadcast->channels(),
                $broadcast->subject === null || $broadcast->body === null ? null : new BroadcastLongVersion($broadcast->subject, $broadcast->body),
                $broadcast->short_body === null ? null : new BroadcastShortVersion($broadcast->short_body),
                $asRows ? null : array_map(Reference::of(...), $this->broadcasts->listsOf($broadcast)),
                $asRows ? null : $this->placesOf($broadcast),
                $broadcast->send_at,
                $orderer instanceof Person && $shown($orderer) ? Reference::of($orderer) : null,
                $orderingKeys[$broadcast->ordered_by_integration_key_id ?? 0] ?? null,
                $broadcast->started_at,
                $broadcast->finished_at,
                $broadcast->canceled_at,
                $results[$broadcast->id] ?? [],
                $broadcast->created_at,
                $asRows ? null : $this->recipientCounts($broadcast),
                $announcements[$broadcast->id] ?? null,
            );
        }

        return $resources;
    }

    /**
     * The announcement that holds each broadcast that one holds, in one statement.
     *
     * @param  list<Broadcast>  $broadcasts  The broadcasts.
     * @return array<int, PublicId> The announcement's id, by the broadcast's row key.
     */
    private function announcementsOf(array $broadcasts): array
    {
        if ($broadcasts === []) {
            return [];
        }
        $ids = [];
        foreach (Announcement::query()->whereIn('broadcast_id', array_map(static fn (Broadcast $broadcast): int => $broadcast->id, $broadcasts))->get(['broadcast_id', 'public_id']) as $announcement) {
            $ids[(int) $announcement->broadcast_id] = $announcement->publicId();
        }

        return $ids;
    }

    /**
     * A broadcast's destinations, each with where its post stands.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @return list<BroadcastDestination>
     */
    private function placesOf(Broadcast $broadcast): array
    {
        $states = $this->results->destinationStates($broadcast);

        return array_map(static fn (array $destination): BroadcastDestination => new BroadcastDestination(
            $destination['destination']->pluginId,
            $destination['destination']->destination,
            $destination['name'],
            $states[$destination['pluginRecordId'].':'.$destination['destination']->destination] ?? DestinationState::Waiting,
        ), $this->broadcasts->placesOf($broadcast));
    }

    /**
     * How many each channel of a broadcast would reach now, before its send started; null once it has.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @return ?list<BroadcastRecipientCount>
     */
    private function recipientCounts(Broadcast $broadcast): ?array
    {
        if (! in_array($broadcast->status(), [BroadcastStatus::Draft, BroadcastStatus::Scheduled], true)) {
            return null;
        }
        $counts = $this->audience->counts($broadcast, $broadcast->channels());

        return array_map(static fn (BroadcastChannel $channel): BroadcastRecipientCount => new BroadcastRecipientCount($channel, $counts[$channel->value] ?? 0), $broadcast->channels());
    }
}
