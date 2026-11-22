<?php

declare(strict_types=1);

namespace App\Services\Blasts;

use App\Enums\Blasts\BlastChannel;
use App\Enums\Blasts\BlastStatus;
use App\Enums\Blasts\SharedPlaceState;
use App\Http\Resources\Blasts\Blast as BlastAnswer;
use App\Http\Resources\Blasts\BlastLongVersion;
use App\Http\Resources\Blasts\BlastRecipientCount;
use App\Http\Resources\Blasts\BlastSharedPlace;
use App\Http\Resources\Blasts\BlastShortVersion;
use App\Http\Resources\MailingLists\MailingListSummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Announcements\Announcement;
use App\Models\Blasts\Blast;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Queues\NamesShown;
use App\Support\Api\Caller;
use App\Support\PublicId;

/**
 * The answer for a blast (docs/design.md MSG-4, MSG-8): its record, its results counted now, who ordered
 * its send where the caller may see their name, and, before its send starts, how many each channel would
 * reach now, counted as its preview counts them, and where its post to each shared place stands, and the
 * announcement that holds it, where one does. A row of the list is answered without its lists, its
 * shared places and those counts, and a page's results, orderers and announcements are read in a fixed
 * number of statements.
 */
final readonly class BlastAnswers
{
    /**
     * @param  BlastBook  $blasts  The lists and places of a blast.
     * @param  BlastResults  $results  What came of each send.
     * @param  NamesShown  $names  Whose names the caller may see.
     * @param  BlastAudience  $audience  How many each channel would reach now.
     * @param  IntegrationKeyService  $keys  The id of the integration key that ordered a send.
     */
    public function __construct(
        private BlastBook $blasts,
        private BlastResults $results,
        private NamesShown $names,
        private BlastAudience $audience,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answer for one blast, whole.
     *
     * @param  Blast  $blast  The blast.
     * @param  Caller  $caller  Who is asking.
     */
    public function one(Blast $blast, Caller $caller): BlastAnswer
    {
        return $this->of([$blast], $caller, false)[0];
    }

    /**
     * The answers for a page of blasts, as rows.
     *
     * @param  list<Blast>  $blasts  The blasts.
     * @param  Caller  $caller  Who is asking.
     * @return list<BlastAnswer>
     */
    public function rows(array $blasts, Caller $caller): array
    {
        return $this->of($blasts, $caller, true);
    }

    /**
     * The answers for some blasts, in their order.
     *
     * @param  list<Blast>  $blasts  The blasts.
     * @param  Caller  $caller  Who is asking.
     * @param  bool  $asRows  Whether they are a list's rows, which carry no lists, no places and no counts.
     * @return list<BlastAnswer>
     */
    private function of(array $blasts, Caller $caller, bool $asRows): array
    {
        $results = $this->results->of($blasts);
        $orderers = array_values(array_unique(array_filter(array_map(static fn (Blast $blast): ?int => $blast->ordered_by_person_id, $blasts))));
        $people = $orderers === [] ? [] : Person::query()->whereIn('id', $orderers)->get()->keyBy('id')->all();
        $orderingKeys = $this->keys->publicIdsOf(array_map(static fn (Blast $blast): ?int => $blast->ordered_by_integration_key_id, $blasts));
        $shown = $this->names->for($caller);
        $announcements = $this->announcementsOf($blasts);
        $answers = [];
        foreach ($blasts as $blast) {
            $orderer = $blast->ordered_by_person_id === null ? null : ($people[$blast->ordered_by_person_id] ?? null);
            $answers[] = new BlastAnswer(
                $blast->publicId(),
                $blast->name,
                $blast->status(),
                $blast->channels(),
                $blast->subject === null || $blast->body === null ? null : new BlastLongVersion($blast->subject, $blast->body),
                $blast->short_body === null ? null : new BlastShortVersion($blast->short_body),
                $asRows ? null : array_map(MailingListSummary::of(...), $this->blasts->listsOf($blast)),
                $asRows ? null : $this->placesOf($blast),
                $blast->send_at,
                $orderer instanceof Person && $shown($orderer) ? PersonSummary::of($orderer) : null,
                $orderingKeys[$blast->ordered_by_integration_key_id ?? 0] ?? null,
                $blast->started_at,
                $blast->finished_at,
                $blast->canceled_at,
                $results[$blast->id] ?? [],
                $blast->created_at,
                $asRows ? null : $this->recipientCounts($blast),
                $announcements[$blast->id] ?? null,
            );
        }

        return $answers;
    }

    /**
     * The announcement that holds each blast that one holds, in one statement.
     *
     * @param  list<Blast>  $blasts  The blasts.
     * @return array<int, PublicId> The announcement's id, by the blast's row key.
     */
    private function announcementsOf(array $blasts): array
    {
        if ($blasts === []) {
            return [];
        }
        $ids = [];
        foreach (Announcement::query()->whereIn('blast_id', array_map(static fn (Blast $blast): int => $blast->id, $blasts))->get(['blast_id', 'public_id']) as $announcement) {
            $ids[(int) $announcement->blast_id] = $announcement->publicId();
        }

        return $ids;
    }

    /**
     * A blast's shared places, each with where its post stands.
     *
     * @param  Blast  $blast  The blast.
     * @return list<BlastSharedPlace>
     */
    private function placesOf(Blast $blast): array
    {
        $states = $this->results->placeStates($blast);

        return array_map(static fn (array $place): BlastSharedPlace => new BlastSharedPlace(
            $place['place']->pluginId,
            $place['place']->place,
            $place['name'],
            $states[$place['pluginRecordId'].':'.$place['place']->place] ?? SharedPlaceState::Waiting,
        ), $this->blasts->placesOf($blast));
    }

    /**
     * How many each channel of a blast would reach now, before its send started; null once it has.
     *
     * @param  Blast  $blast  The blast.
     * @return ?list<BlastRecipientCount>
     */
    private function recipientCounts(Blast $blast): ?array
    {
        if (! in_array($blast->status(), [BlastStatus::Draft, BlastStatus::Scheduled], true)) {
            return null;
        }
        $counts = $this->audience->counts($blast, $blast->channels());

        return array_map(static fn (BlastChannel $channel): BlastRecipientCount => new BlastRecipientCount($channel, $counts[$channel->value] ?? 0), $blast->channels());
    }
}
