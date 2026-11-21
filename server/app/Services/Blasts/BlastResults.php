<?php

declare(strict_types=1);

namespace App\Services\Blasts;

use App\Enums\Blasts\BlastChannel;
use App\Enums\Blasts\SharedPlaceState;
use App\Enums\Notifications\MessageState;
use App\Http\Resources\Blasts\BlastChannelResults;
use App\Models\Blasts\Blast;
use App\Models\MailingLists\ListUnsubscribe;
use App\Models\Notifications\Message;

/**
 * What came of a blast's send (docs/design.md MSG-4, MSG-8): counted when asked from its messages' states,
 * its recipients that no message was recorded for yet and the unsubscribes made from links its emails
 * carried, and never kept (P6). A test is no message of the send, and is counted nowhere.
 */
final readonly class BlastResults
{
    /**
     * @param  BlastRecipients  $recipients  The recipients not reached yet.
     */
    public function __construct(private BlastRecipients $recipients) {}

    /**
     * The results of some blasts, read in a fixed number of statements however many there are.
     *
     * @param  list<Blast>  $blasts  The blasts.
     * @return array<int, list<BlastChannelResults>> By the blasts' row keys, a row for each channel each goes by.
     */
    public function of(array $blasts): array
    {
        $keys = array_map(static fn (Blast $blast): int => $blast->id, $blasts);
        $states = [];
        $unsubscribed = [];
        $waiting = [];
        if ($keys !== []) {
            $rows = Message::query()->whereIn('blast_id', $keys)->where('test', false)
                ->groupBy('blast_id', 'channel', 'state')->selectRaw('blast_id, channel, state, count(*) AS messages')->toBase()->get();
            foreach ($rows as $row) {
                $states[(int) $row->blast_id][(string) $row->channel][(string) $row->state] = (int) $row->messages;
            }
            $rows = ListUnsubscribe::query()->whereIn('blast_id', $keys)->groupBy('blast_id')
                ->selectRaw('blast_id, count(DISTINCT message_address_id) AS addresses')->toBase()->get();
            foreach ($rows as $row) {
                $unsubscribed[(int) $row->blast_id] = (int) $row->addresses;
            }
            $waiting = $this->recipients->waitingCounts($keys);
        }
        $results = [];
        foreach ($blasts as $blast) {
            $results[$blast->id] = array_map(
                static fn (BlastChannel $channel): BlastChannelResults => self::row($channel, $states[$blast->id][$channel->value] ?? [], $waiting[$blast->id][$channel->value] ?? 0, $unsubscribed[$blast->id] ?? 0),
                $blast->channels(),
            );
        }

        return $results;
    }

    /**
     * Where the post to each of a blast's shared places stands, from the message its send recorded for the
     * place, a test left out: waiting while none is recorded or it waits, sent once a transport took it,
     * failed where it will not be handed over. Read in one statement, and never kept (P6).
     *
     * @param  Blast  $blast  The blast.
     * @return array<string, SharedPlaceState> By the transport's row key and the place, as `key:place`; a place with no message is not named.
     */
    public function placeStates(Blast $blast): array
    {
        $rows = Message::query()->where('blast_id', $blast->id)->where('test', false)->whereNotNull('place')
            ->orderBy('id')->get(['plugin_id', 'place', 'state']);
        $states = [];
        foreach ($rows as $row) {
            $states[$row->plugin_id.':'.$row->place] = match (true) {
                $row->state === MessageState::Failed => SharedPlaceState::Failed,
                $row->state->wasTaken() => SharedPlaceState::Sent,
                default => SharedPlaceState::Waiting,
            };
        }

        return $states;
    }

    /**
     * Whether a message of a blast's send still waits to be handed over.
     *
     * @param  Blast  $blast  The blast.
     */
    public function anyMessageWaiting(Blast $blast): bool
    {
        return Message::query()->where('blast_id', $blast->id)->where('test', false)->where('state', MessageState::Waiting->value)->exists();
    }

    /**
     * Whether a message of a blast's send on one channel still waits to be handed over.
     *
     * @param  Blast  $blast  The blast.
     * @param  BlastChannel  $channel  The channel.
     */
    public function anyMessageWaitingOn(Blast $blast, BlastChannel $channel): bool
    {
        return Message::query()->where('blast_id', $blast->id)->where('test', false)->where('channel', $channel->channel()->value)
            ->where('state', MessageState::Waiting->value)->exists();
    }

    /**
     * Whether any message of a blast is on record, a test included.
     *
     * @param  Blast  $blast  The blast.
     */
    public function anyMessage(Blast $blast): bool
    {
        return Message::query()->where('blast_id', $blast->id)->exists();
    }

    /**
     * One channel's row.
     *
     * @param  BlastChannel  $channel  The channel.
     * @param  array<string, int>  $states  Its messages, by state.
     * @param  int  $notRecorded  Its recipients that no message was recorded for yet.
     * @param  int  $unsubscribed  The addresses unsubscribed from links the blast's emails carried.
     */
    private static function row(BlastChannel $channel, array $states, int $notRecorded, int $unsubscribed): BlastChannelResults
    {
        $count = static fn (MessageState ...$of): int => array_sum(array_map(static fn (MessageState $state): int => $states[$state->value] ?? 0, $of));

        return new BlastChannelResults(
            $channel,
            array_sum($states) + $notRecorded,
            $count(MessageState::Waiting) + $notRecorded,
            $count(MessageState::Sent, MessageState::Delivered, MessageState::Bounced, MessageState::Complained),
            $count(MessageState::Delivered),
            $count(MessageState::Bounced),
            $count(MessageState::Complained),
            $count(MessageState::Failed),
            $channel === BlastChannel::Email ? $unsubscribed : null,
        );
    }
}
