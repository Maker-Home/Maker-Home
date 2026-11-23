<?php

declare(strict_types=1);

namespace App\Enums\Broadcasts;

use App\Enums\Notifications\Channel;
use App\Enums\Notifications\WordingVersion;

/**
 * A channel a broadcast goes by (docs/design.md MSG-4, D102, D206): by email to the lists' addresses, by text to
 * those of the lists' people who agreed to texts, or as one post to each shared place chosen.
 */
enum BroadcastChannel: string
{
    /** By email, the long version, to each address of the lists once. */
    case Email = 'email';

    /** By text, the short version, to each number of the lists' people who agreed to texts, once. */
    case Text = 'text';

    /** As a post, the short version, to each shared place chosen, once. */
    case ChatChannel = 'chatChannel';

    /**
     * The channel of the record of messages it is.
     */
    public function channel(): Channel
    {
        return match ($this) {
            self::Email => Channel::Email,
            self::Text => Channel::Text,
            self::ChatChannel => Channel::ChatChannel,
        };
    }

    /**
     * The version of the broadcast it carries.
     */
    public function version(): WordingVersion
    {
        return $this->channel()->carries();
    }

    /**
     * The broadcast channel a channel of the record of messages is; null for a direct message, which a broadcast
     * sends only as a test.
     *
     * @param  Channel  $channel  The channel.
     */
    public static function ofChannel(Channel $channel): ?self
    {
        return self::tryFrom($channel->value);
    }
}
