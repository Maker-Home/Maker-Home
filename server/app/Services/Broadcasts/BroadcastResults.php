<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\DestinationState;
use App\Enums\Notifications\MessageState;
use App\Http\Resources\Broadcasts\BroadcastChannelResults;
use App\Models\Broadcasts\Broadcast;
use App\Models\MailingLists\ListUnsubscribe;
use App\Models\Notifications\Message;

/**
 * What came of a broadcast's send (MSG-4, MSG-8): counted when asked from its messages' states,
 * its recipients that no message was recorded for yet and the unsubscribes made from links its emails
 * carried, and never kept (P6). A test is no message of the send, and is counted nowhere.
 */
final readonly class BroadcastResults
{
    /**
     * @param  BroadcastRecipients  $recipients  The recipients not reached yet.
     */
    public function __construct(private BroadcastRecipients $recipients) {}

    /**
     * The results of some broadcasts, read in a fixed number of statements however many there are.
     *
     * @param  list<Broadcast>  $broadcasts  The broadcasts.
     * @return array<int, list<BroadcastChannelResults>> By the broadcasts' row keys, a row for each channel
     *                                                   each goes by.
     */
    public function of(array $broadcasts): array
    {
        $keys = array_map(static fn (Broadcast $broadcast): int => $broadcast->id, $broadcasts);
        $states = [];
        $unsubscribed = [];
        $waiting = [];
        if ($keys !== []) {
            $rows = Message::query()->whereIn('broadcast_id', $keys)->where('test', false)
                ->groupBy('broadcast_id', 'channel', 'state')->selectRaw('broadcast_id, channel, state, count(*) AS messages')->toBase()->get();
            foreach ($rows as $row) {
                $states[(int) $row->broadcast_id][(string) $row->channel][(string) $row->state] = (int) $row->messages;
            }
            $rows = ListUnsubscribe::query()->whereIn('broadcast_id', $keys)->groupBy('broadcast_id')
                ->selectRaw('broadcast_id, count(DISTINCT message_address_id) AS addresses')->toBase()->get();
            foreach ($rows as $row) {
                $unsubscribed[(int) $row->broadcast_id] = (int) $row->addresses;
            }
            $waiting = $this->recipients->waitingCounts($keys);
        }
        $results = [];
        foreach ($broadcasts as $broadcast) {
            $results[$broadcast->id] = array_map(
                static fn (BroadcastChannel $channel): BroadcastChannelResults => self::row($channel, $states[$broadcast->id][$channel->value] ?? [], $waiting[$broadcast->id][$channel->value] ?? 0, $unsubscribed[$broadcast->id] ?? 0),
                $broadcast->channels(),
            );
        }

        return $results;
    }

    /**
     * Where the post to each of a broadcast's destinations stands, from the message its send recorded for the
     * destination, a test left out: waiting while none is recorded or it waits, sent once a transport took it,
     * failed where it will not be handed over. Read in one statement, and never kept (P6).
     *
     * @return array<string, DestinationState> By the transport's row key and the destination, as
     *                                         `key:destination`; a destination with no message is not named.
     */
    public function destinationStates(Broadcast $broadcast): array
    {
        $rows = Message::query()->where('broadcast_id', $broadcast->id)->where('test', false)->whereNotNull('destination')
            ->orderBy('id')->get(['plugin_id', 'destination', 'state']);
        $states = [];
        foreach ($rows as $row) {
            $states[$row->plugin_id.':'.$row->destination] = match (true) {
                $row->state === MessageState::Failed => DestinationState::Failed,
                $row->state->wasTaken() => DestinationState::Sent,
                default => DestinationState::Waiting,
            };
        }

        return $states;
    }

    /**
     * Whether a message of a broadcast's send still waits to be handed over.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     */
    public function anyMessageWaiting(Broadcast $broadcast): bool
    {
        return Message::query()->where('broadcast_id', $broadcast->id)->where('test', false)->where('state', MessageState::Waiting->value)->exists();
    }

    /**
     * Whether a message of a broadcast's send on one channel still waits to be handed over.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  BroadcastChannel  $channel  The channel.
     */
    public function anyMessageWaitingOn(Broadcast $broadcast, BroadcastChannel $channel): bool
    {
        return Message::query()->where('broadcast_id', $broadcast->id)->where('test', false)->where('channel', $channel->channel()->value)
            ->where('state', MessageState::Waiting->value)->exists();
    }

    /**
     * Whether any message of a broadcast is on record, a test included.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     */
    public function anyMessage(Broadcast $broadcast): bool
    {
        return Message::query()->where('broadcast_id', $broadcast->id)->exists();
    }

    /**
     * One channel's row.
     *
     * @param  BroadcastChannel  $channel  The channel.
     * @param  array<string, int>  $states  Its messages, by state.
     * @param  int  $notRecorded  Its recipients that no message was recorded for yet.
     * @param  int  $unsubscribed  The addresses unsubscribed from links the broadcast's emails carried.
     */
    private static function row(BroadcastChannel $channel, array $states, int $notRecorded, int $unsubscribed): BroadcastChannelResults
    {
        $count = static fn (MessageState ...$of): int => array_sum(array_map(static fn (MessageState $state): int => $states[$state->value] ?? 0, $of));

        return new BroadcastChannelResults(
            $channel,
            array_sum($states) + $notRecorded,
            $count(MessageState::Waiting) + $notRecorded,
            $count(MessageState::Sent, MessageState::Delivered, MessageState::Bounced, MessageState::Complained),
            $count(MessageState::Delivered),
            $count(MessageState::Bounced),
            $count(MessageState::Complained),
            $count(MessageState::Failed),
            $channel === BroadcastChannel::Email ? $unsubscribed : null,
        );
    }
}
