<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Broadcasts\BroadcastRecipient;
use App\Support\People\PersonMerge;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * A send's recipients as they were worked out when it started (docs/design.md MSG-4, D154, D226): the
 * working table `broadcast_recipients`, and its one writer and reader.
 *
 * One row for each channel and each address, number or shared place, so a recipient worked out twice is
 * one row: the unique key on the broadcast, the channel and the destination holds that, whoever writes. A row
 * names the message recorded for it once the run that paces the send reaches it, and the link to manage
 * subscriptions its email carried, so an unsubscribe from that link is told to the broadcast. What was handed
 * over is on each message's record, never here. A broadcast's rows are purged once its send ended and the
 * links its emails carried have run out.
 */
final readonly class BroadcastRecipients
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes and reads the table.
     * @param  ClockInterface  $clock  When a row is written.
     * @param  PublicIdGenerator  $ids  Each row's own id, by which a merge's census finds it.
     */
    public function __construct(
        private WorkingStore $store,
        private ClockInterface $clock,
        private PublicIdGenerator $ids,
    ) {}

    /**
     * Write a send's recipients, each once: one written already is left as it is.
     *
     * @param  int  $broadcastKey  The broadcast's row key.
     * @param  list<BroadcastRecipient>  $recipients  The recipients.
     * @return int How many rows were written now.
     */
    public function write(int $broadcastKey, array $recipients): int
    {
        $written = 0;
        $now = CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT_FORMAT);
        foreach (array_chunk($recipients, 500) as $chunk) {
            $values = [];
            $bindings = [];
            foreach ($chunk as $recipient) {
                $values[] = '(?, ?, ?, ?, ?, ?, ?::timestamptz)';
                array_push($bindings, $this->ids->next()->value, $broadcastKey, $recipient->channel->value, $recipient->destination, $recipient->personKey, $recipient->pluginRecordId, $now);
            }
            $written += $this->store->statement(
                WorkingTable::BroadcastRecipients,
                'INSERT INTO broadcast_recipients (public_id, broadcast_id, channel, destination, person_id, plugin_id, created_at) VALUES '.implode(', ', $values)
                .' ON CONFLICT (broadcast_id, channel, destination) DO NOTHING',
                $bindings,
            );
        }

        return $written;
    }

    /**
     * The recipients of one channel of a send that no message was recorded for yet, the first written first.
     *
     * @param  int  $broadcastKey  The broadcast's row key.
     * @param  BroadcastChannel  $channel  The channel.
     * @param  int  $most  The most to answer.
     * @return list<array{id: int, recipient: BroadcastRecipient}>
     */
    public function waiting(int $broadcastKey, BroadcastChannel $channel, int $most): array
    {
        if ($most <= 0) {
            return [];
        }
        $rows = $this->store->table(WorkingTable::BroadcastRecipients)->where('broadcast_id', $broadcastKey)->where('channel', $channel->value)
            ->whereNull('message_id')->orderBy('id')->limit($most)->get(['id', 'channel', 'destination', 'person_id', 'plugin_id']);
        $waiting = [];
        foreach ($rows as $row) {
            $waiting[] = [
                'id' => (int) $row->id,
                'recipient' => new BroadcastRecipient(
                    BroadcastChannel::from((string) $row->channel),
                    (string) $row->destination,
                    $row->person_id === null ? null : (int) $row->person_id,
                    $row->plugin_id === null ? null : (int) $row->plugin_id,
                ),
            ];
        }

        return $waiting;
    }

    /**
     * How many recipients of each channel of a send no message was recorded for yet.
     *
     * @param  list<int>  $broadcastKeys  The broadcasts' row keys.
     * @return array<int, array<string, int>> By broadcast row key, then by channel.
     */
    public function waitingCounts(array $broadcastKeys): array
    {
        if ($broadcastKeys === []) {
            return [];
        }
        $counts = [];
        $rows = $this->store->table(WorkingTable::BroadcastRecipients)->whereIn('broadcast_id', $broadcastKeys)->whereNull('message_id')
            ->groupBy('broadcast_id', 'channel')->selectRaw('broadcast_id, channel, count(*) AS waiting')->get();
        foreach ($rows as $row) {
            $counts[(int) $row->broadcast_id][(string) $row->channel] = (int) $row->waiting;
        }

        return $counts;
    }

    /**
     * Whether any recipient of a send has no message recorded for it yet.
     *
     * @param  int  $broadcastKey  The broadcast's row key.
     */
    public function anyWaiting(int $broadcastKey): bool
    {
        return $this->store->table(WorkingTable::BroadcastRecipients)->where('broadcast_id', $broadcastKey)->whereNull('message_id')->exists();
    }

    /**
     * Name the message recorded for a recipient, where none was named yet.
     *
     * @param  int  $rowId  The recipient's row.
     * @param  int  $messageKey  The message's row key.
     * @return bool Whether it was named now.
     */
    public function recorded(int $rowId, int $messageKey): bool
    {
        return $this->store->statement(WorkingTable::BroadcastRecipients, 'UPDATE broadcast_recipients SET message_id = ? WHERE id = ? AND message_id IS NULL', [$messageKey, $rowId]) === 1;
    }

    /**
     * Name the link to manage subscriptions that a recipient's message carried, the latest where it was
     * made again for a try that came after.
     *
     * @param  int  $messageKey  The message's row key.
     * @param  string  $linkId  The link's public id.
     */
    public function carried(int $messageKey, string $linkId): void
    {
        $this->store->statement(WorkingTable::BroadcastRecipients, 'UPDATE broadcast_recipients SET link_id = ? WHERE message_id = ?', [$linkId, $messageKey]);
    }

    /**
     * The row key of the broadcast whose email carried a link to manage subscriptions; null where none did, or
     * its row was purged.
     *
     * @param  string  $linkId  The link's public id.
     */
    public function broadcastOfLink(string $linkId): ?int
    {
        $broadcastKey = $this->store->table(WorkingTable::BroadcastRecipients)->where('link_id', $linkId)->value('broadcast_id');

        return $broadcastKey === null ? null : (int) $broadcastKey;
    }

    /**
     * Remove the recipients of the sends that ended before a moment, finished or canceled.
     *
     * @param  \DateTimeInterface  $endedBefore  The moment.
     * @return int How many rows were removed.
     */
    public function purgeEndedBefore(\DateTimeInterface $endedBefore): int
    {
        return $this->store->statement(
            WorkingTable::BroadcastRecipients,
            'DELETE FROM broadcast_recipients WHERE broadcast_id IN (SELECT id FROM broadcasts WHERE coalesce(finished_at, canceled_at) < ?::timestamptz)',
            [CarbonImmutable::instance($endedBefore)->utc()->format(self::MOMENT_FORMAT)],
        );
    }

    /**
     * Move the recipients of the merged person to the person kept, inside the merge's transaction.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveForMerge(PersonMerge $merge): void
    {
        $this->store->statement(WorkingTable::BroadcastRecipients, 'UPDATE broadcast_recipients SET person_id = ? WHERE person_id = ?', [$merge->to->id, $merge->from->id]);
    }
}
