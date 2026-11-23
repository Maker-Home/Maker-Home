<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\Broadcast;
use App\ApiClient\BroadcastChannel;
use App\ApiClient\BroadcastChannelResults;
use App\ApiClient\BroadcastStatus;
use App\ApiClient\SharedPlaceState;
use App\ApiClient\WordingVersion;
use App\Support\Admin\Words;

/**
 * A broadcast's facts as the admin's broadcast screens say them (docs/design.md MSG-4, MSG-5): its status, its
 * channels, the sums of its results, the versions its channels carry, where each shared place's post
 * stands, and the sentence the window that sends it says first, of how many each channel reaches now.
 * Every figure is the server's: the sentence reads `recipientCounts` and adds nothing up, since one
 * person may be counted on two channels and a chat channel's count is of channels, not people. A value a
 * newer server sends that this frontend does not know reads as its own words.
 */
final class BroadcastWords
{
    /** The status each filter chip names, in the order the chips stand. */
    public const array STATUSES = [
        'draft' => 'Draft',
        'scheduled' => 'Scheduled',
        'sending' => 'Sending',
        'sent' => 'Sent',
        'canceled' => 'Canceled',
    ];

    /** What Edit, Send, Cancel send and Delete say on a broadcast an announcement holds: the server's refusal of them. */
    public const string OF_ANNOUNCEMENT = 'This broadcast sends an announcement. Change or retire the announcement instead.';

    /** The channels the form offers, in their fixed order. */
    public const array CHANNELS = [
        'email' => 'Email',
        'text' => 'Text',
        'chatChannel' => 'Chat channel',
    ];

    /**
     * What a status is called.
     *
     * @param  BroadcastStatus|string  $status  The status.
     */
    public static function status(BroadcastStatus|string $status): string
    {
        $value = $status instanceof BroadcastStatus ? $status->value : $status;

        return self::STATUSES[$value] ?? Words::of($value);
    }

    /**
     * The kit's badge for a status.
     *
     * @param  BroadcastStatus|string  $status  The status.
     */
    public static function badge(BroadcastStatus|string $status): string
    {
        return match ($status instanceof BroadcastStatus ? $status : BroadcastStatus::tryFrom($status)) {
            BroadcastStatus::Draft => 'badge bg-secondary-lt',
            BroadcastStatus::Scheduled => 'badge bg-info-lt',
            BroadcastStatus::Sending => 'badge bg-warning-lt',
            BroadcastStatus::Sent => 'badge bg-success-lt',
            default => 'badge bg-secondary-lt',
        };
    }

    /**
     * What a channel is called.
     *
     * @param  BroadcastChannel|string  $channel  The channel.
     */
    public static function channel(BroadcastChannel|string $channel): string
    {
        $value = $channel instanceof BroadcastChannel ? $channel->value : $channel;

        return self::CHANNELS[$value] ?? Words::of($value);
    }

    /**
     * The channels a broadcast goes by, in words, or a dash for none.
     *
     * @param  list<BroadcastChannel|string>  $channels  The channels.
     */
    public static function channels(array $channels): string
    {
        return $channels === [] ? '—' : implode(', ', array_map(self::channel(...), $channels));
    }

    /**
     * Whether a broadcast's send has started, so its results are figures and not yet a dash.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     */
    public static function started(Broadcast $broadcast): bool
    {
        $status = $broadcast->status instanceof BroadcastStatus ? $broadcast->status : BroadcastStatus::tryFrom($broadcast->status);

        return $broadcast->startedAt !== null || in_array($status, [BroadcastStatus::Sending, BroadcastStatus::Sent], true);
    }

    /**
     * The sum over the channels of one figure of the results, or a dash before the send starts.
     *
     * @param  Broadcast  $broadcast  The broadcast, as the list or the read answers it.
     * @param  'recipients'|'delivered'  $figure  The figure.
     */
    public static function total(Broadcast $broadcast, string $figure): string
    {
        if (! self::started($broadcast)) {
            return '—';
        }

        return number_format(array_sum(array_map(static fn (BroadcastChannelResults $row): int => $figure === 'delivered' ? $row->delivered : $row->recipients, $broadcast->results)));
    }

    /**
     * The versions the test presses send, one for each version a channel of the broadcast carries: the long
     * one by email, the short one by text and by a chat channel.
     *
     * @param  list<BroadcastChannel|string>  $channels  The broadcast's channels.
     * @return list<WordingVersion>
     */
    public static function versions(array $channels): array
    {
        $values = array_map(static fn (BroadcastChannel|string $channel): string => $channel instanceof BroadcastChannel ? $channel->value : $channel, $channels);
        $versions = [];
        if (in_array(BroadcastChannel::Email->value, $values, true)) {
            $versions[] = WordingVersion::Long;
        }
        if (in_array(BroadcastChannel::Text->value, $values, true) || in_array(BroadcastChannel::ChatChannel->value, $values, true)) {
            $versions[] = WordingVersion::Short;
        }

        return $versions;
    }

    /**
     * The first sentence of the window that sends a broadcast: how many each channel it goes by reaches now,
     * from the server's counts alone, each part only for a channel it goes by, "nobody" for a count of 0,
     * and said plainly where the server gave no count.
     *
     * @param  Broadcast  $broadcast  The broadcast, read fresh.
     */
    public static function reach(Broadcast $broadcast): string
    {
        if ($broadcast->channels === []) {
            return 'This broadcast goes by no channel yet.';
        }
        if ($broadcast->recipientCounts === null) {
            return 'How many people this broadcast goes to could not be counted.';
        }
        $counts = [];
        foreach ($broadcast->recipientCounts as $count) {
            $counts[$count->channel instanceof BroadcastChannel ? $count->channel->value : $count->channel] = $count->recipients;
        }
        $parts = [];
        $peopleSaid = false;
        foreach ($broadcast->channels as $channel) {
            $value = $channel instanceof BroadcastChannel ? $channel->value : $channel;
            $count = $counts[$value] ?? null;
            if ($value === BroadcastChannel::ChatChannel->value) {
                $parts[] = match (true) {
                    $count === null => 'an unknown number of chat channels',
                    $count === 0 => 'no chat channels',
                    default => number_format($count).($count === 1 ? ' chat channel' : ' chat channels'),
                };

                continue;
            }
            $by = $value === BroadcastChannel::Email->value ? 'by email' : ($value === BroadcastChannel::Text->value ? 'by text' : 'by '.mb_strtolower(self::channel($channel)));
            if ($count === null) {
                $parts[] = 'an unknown number '.$by;
            } elseif ($count === 0) {
                $parts[] = 'nobody '.$by;
            } else {
                $parts[] = number_format($count).($peopleSaid ? '' : ($count === 1 ? ' person' : ' people')).' '.$by;
                $peopleSaid = true;
            }
        }
        $last = array_pop($parts);

        return 'This broadcast goes to '.($parts === [] ? $last : implode(', ', $parts).' and '.$last).'.';
    }

    /**
     * A shared place's state in words.
     *
     * @param  SharedPlaceState|string  $state  The state, or the text of one this client does not know.
     */
    public static function placeState(SharedPlaceState|string $state): string
    {
        return match ($state) {
            SharedPlaceState::Waiting => 'Waiting',
            SharedPlaceState::Sent => 'Sent',
            SharedPlaceState::Failed => 'Failed',
            default => Words::of($state),
        };
    }

    /**
     * The badge's classes for a shared place's state.
     *
     * @param  SharedPlaceState|string  $state  The state.
     */
    public static function placeBadge(SharedPlaceState|string $state): string
    {
        return match ($state) {
            SharedPlaceState::Sent => 'badge bg-success-lt',
            SharedPlaceState::Failed => 'badge bg-danger-lt',
            default => 'badge bg-secondary-lt',
        };
    }
}
