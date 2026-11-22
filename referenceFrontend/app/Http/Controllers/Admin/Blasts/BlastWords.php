<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Blasts;

use App\ApiClient\Blast;
use App\ApiClient\BlastChannel;
use App\ApiClient\BlastChannelResults;
use App\ApiClient\BlastStatus;
use App\ApiClient\SharedPlaceState;
use App\ApiClient\WordingVersion;
use App\Support\Admin\Words;

/**
 * A blast's facts as the admin's blast screens say them (docs/design.md MSG-4, MSG-5): its status, its
 * channels, the sums of its results, the versions its channels carry, where each shared place's post
 * stands, and the sentence the window that sends it says first, of how many each channel reaches now.
 * Every figure is the server's: the sentence reads `recipientCounts` and adds nothing up, since one
 * person may be counted on two channels and a chat channel's count is of channels, not people. A value a
 * newer server sends that this frontend does not know reads as its own words.
 */
final class BlastWords
{
    /** The status each filter chip names, in the order the chips stand. */
    public const array STATUSES = [
        'draft' => 'Draft',
        'scheduled' => 'Scheduled',
        'sending' => 'Sending',
        'sent' => 'Sent',
        'canceled' => 'Canceled',
    ];

    /** What Edit, Send, Cancel send and Delete say on a blast an announcement holds: the server's refusal of them. */
    public const string OF_ANNOUNCEMENT = 'This blast sends an announcement. Change or retire the announcement instead.';

    /** The channels the form offers, in their fixed order. */
    public const array CHANNELS = [
        'email' => 'Email',
        'text' => 'Text',
        'chatChannel' => 'Chat channel',
    ];

    /**
     * What a status is called.
     *
     * @param  BlastStatus|string  $status  The status.
     */
    public static function status(BlastStatus|string $status): string
    {
        $value = $status instanceof BlastStatus ? $status->value : $status;

        return self::STATUSES[$value] ?? Words::of($value);
    }

    /**
     * The kit's badge for a status.
     *
     * @param  BlastStatus|string  $status  The status.
     */
    public static function badge(BlastStatus|string $status): string
    {
        return match ($status instanceof BlastStatus ? $status : BlastStatus::tryFrom($status)) {
            BlastStatus::Draft => 'badge bg-secondary-lt',
            BlastStatus::Scheduled => 'badge bg-info-lt',
            BlastStatus::Sending => 'badge bg-warning-lt',
            BlastStatus::Sent => 'badge bg-success-lt',
            default => 'badge bg-secondary-lt',
        };
    }

    /**
     * What a channel is called.
     *
     * @param  BlastChannel|string  $channel  The channel.
     */
    public static function channel(BlastChannel|string $channel): string
    {
        $value = $channel instanceof BlastChannel ? $channel->value : $channel;

        return self::CHANNELS[$value] ?? Words::of($value);
    }

    /**
     * The channels a blast goes by, in words, or a dash for none.
     *
     * @param  list<BlastChannel|string>  $channels  The channels.
     */
    public static function channels(array $channels): string
    {
        return $channels === [] ? '—' : implode(', ', array_map(self::channel(...), $channels));
    }

    /**
     * Whether a blast's send has started, so its results are figures and not yet a dash.
     *
     * @param  Blast  $blast  The blast.
     */
    public static function started(Blast $blast): bool
    {
        $status = $blast->status instanceof BlastStatus ? $blast->status : BlastStatus::tryFrom($blast->status);

        return $blast->startedAt !== null || in_array($status, [BlastStatus::Sending, BlastStatus::Sent], true);
    }

    /**
     * The sum over the channels of one figure of the results, or a dash before the send starts.
     *
     * @param  Blast  $blast  The blast, as the list or the read answers it.
     * @param  'recipients'|'delivered'  $figure  The figure.
     */
    public static function total(Blast $blast, string $figure): string
    {
        if (! self::started($blast)) {
            return '—';
        }

        return number_format(array_sum(array_map(static fn (BlastChannelResults $row): int => $figure === 'delivered' ? $row->delivered : $row->recipients, $blast->results)));
    }

    /**
     * The versions the test presses send, one for each version a channel of the blast carries: the long
     * one by email, the short one by text and by a chat channel.
     *
     * @param  list<BlastChannel|string>  $channels  The blast's channels.
     * @return list<WordingVersion>
     */
    public static function versions(array $channels): array
    {
        $values = array_map(static fn (BlastChannel|string $channel): string => $channel instanceof BlastChannel ? $channel->value : $channel, $channels);
        $versions = [];
        if (in_array(BlastChannel::Email->value, $values, true)) {
            $versions[] = WordingVersion::Long;
        }
        if (in_array(BlastChannel::Text->value, $values, true) || in_array(BlastChannel::ChatChannel->value, $values, true)) {
            $versions[] = WordingVersion::Short;
        }

        return $versions;
    }

    /**
     * The first sentence of the window that sends a blast: how many each channel it goes by reaches now,
     * from the server's counts alone, each part only for a channel it goes by, "nobody" for a count of 0,
     * and said plainly where the server gave no count.
     *
     * @param  Blast  $blast  The blast, read fresh.
     */
    public static function reach(Blast $blast): string
    {
        if ($blast->channels === []) {
            return 'This blast goes by no channel yet.';
        }
        if ($blast->recipientCounts === null) {
            return 'How many people this blast goes to could not be counted.';
        }
        $counts = [];
        foreach ($blast->recipientCounts as $count) {
            $counts[$count->channel instanceof BlastChannel ? $count->channel->value : $count->channel] = $count->recipients;
        }
        $parts = [];
        $peopleSaid = false;
        foreach ($blast->channels as $channel) {
            $value = $channel instanceof BlastChannel ? $channel->value : $channel;
            $count = $counts[$value] ?? null;
            if ($value === BlastChannel::ChatChannel->value) {
                $parts[] = match (true) {
                    $count === null => 'an unknown number of chat channels',
                    $count === 0 => 'no chat channels',
                    default => number_format($count).($count === 1 ? ' chat channel' : ' chat channels'),
                };

                continue;
            }
            $by = $value === BlastChannel::Email->value ? 'by email' : ($value === BlastChannel::Text->value ? 'by text' : 'by '.mb_strtolower(self::channel($channel)));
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

        return 'This blast goes to '.($parts === [] ? $last : implode(', ', $parts).' and '.$last).'.';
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
