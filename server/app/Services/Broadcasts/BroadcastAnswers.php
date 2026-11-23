<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\BroadcastStatus;
use App\Enums\Broadcasts\SharedPlaceState;
use App\Http\Resources\Broadcasts\Broadcast as BroadcastAnswer;
use App\Http\Resources\Broadcasts\BroadcastLongVersion;
use App\Http\Resources\Broadcasts\BroadcastRecipientCount;
use App\Http\Resources\Broadcasts\BroadcastSharedPlace;
use App\Http\Resources\Broadcasts\BroadcastShortVersion;
use App\Http\Resources\MailingLists\MailingListSummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Announcements\Announcement;
use App\Models\Broadcasts\Broadcast;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Queues\NamesShown;
use App\Support\Api\Caller;
use App\Support\PublicId;

/**
 * The answer for a broadcast (docs/design.md MSG-4, MSG-8): its record, its results counted now, who ordered
 * its send where the caller may see their name, and, before its send starts, how many each channel would
 * reach now, counted as its preview counts them, and where its post to each shared place stands, and the
 * announcement that holds it, where one does. A row of the list is answered without its lists, its
 * shared places and those counts, and a page's results, orderers and announcements are read in a fixed
 * number of statements.
 */
final readonly class BroadcastAnswers
{
    /**
     * @param  BroadcastBook  $broadcasts  The lists and places of a broadcast.
     * @param  BroadcastResults  $results  What came of each send.
     * @param  NamesShown  $names  Whose names the caller may see.
     * @param  BroadcastAudience  $audience  How many each channel would reach now.
     * @param  IntegrationKeyService  $keys  The id of the integration key that ordered a send.
     */
    public function __construct(
        private BroadcastBook $broadcasts,
        private BroadcastResults $results,
        private NamesShown $names,
        private BroadcastAudience $audience,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answer for one broadcast, whole.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  Caller  $caller  Who is asking.
     */
    public function one(Broadcast $broadcast, Caller $caller): BroadcastAnswer
    {
        return $this->of([$broadcast], $caller, false)[0];
    }

    /**
     * The answers for a page of broadcasts, as rows.
     *
     * @param  list<Broadcast>  $broadcasts  The broadcasts.
     * @param  Caller  $caller  Who is asking.
     * @return list<BroadcastAnswer>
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
     * @param  bool  $asRows  Whether they are a list's rows, which carry no lists, no places and no counts.
     * @return list<BroadcastAnswer>
     */
    private function of(array $broadcasts, Caller $caller, bool $asRows): array
    {
        $results = $this->results->of($broadcasts);
        $orderers = array_values(array_unique(array_filter(array_map(static fn (Broadcast $broadcast): ?int => $broadcast->ordered_by_person_id, $broadcasts))));
        $people = $orderers === [] ? [] : Person::query()->whereIn('id', $orderers)->get()->keyBy('id')->all();
        $orderingKeys = $this->keys->publicIdsOf(array_map(static fn (Broadcast $broadcast): ?int => $broadcast->ordered_by_integration_key_id, $broadcasts));
        $shown = $this->names->for($caller);
        $announcements = $this->announcementsOf($broadcasts);
        $answers = [];
        foreach ($broadcasts as $broadcast) {
            $orderer = $broadcast->ordered_by_person_id === null ? null : ($people[$broadcast->ordered_by_person_id] ?? null);
            $answers[] = new BroadcastAnswer(
                $broadcast->publicId(),
                $broadcast->name,
                $broadcast->status(),
                $broadcast->channels(),
                $broadcast->subject === null || $broadcast->body === null ? null : new BroadcastLongVersion($broadcast->subject, $broadcast->body),
                $broadcast->short_body === null ? null : new BroadcastShortVersion($broadcast->short_body),
                $asRows ? null : array_map(MailingListSummary::of(...), $this->broadcasts->listsOf($broadcast)),
                $asRows ? null : $this->placesOf($broadcast),
                $broadcast->send_at,
                $orderer instanceof Person && $shown($orderer) ? PersonSummary::of($orderer) : null,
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

        return $answers;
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
     * A broadcast's shared places, each with where its post stands.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @return list<BroadcastSharedPlace>
     */
    private function placesOf(Broadcast $broadcast): array
    {
        $states = $this->results->placeStates($broadcast);

        return array_map(static fn (array $place): BroadcastSharedPlace => new BroadcastSharedPlace(
            $place['place']->pluginId,
            $place['place']->place,
            $place['name'],
            $states[$place['pluginRecordId'].':'.$place['place']->place] ?? SharedPlaceState::Waiting,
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
