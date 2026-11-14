<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

use App\Enums\Integrations\MessageChannel;

/**
 * What a message travels on, as a notification names it (docs/design.md NTF-2): email to a person, a
 * direct message at a chat transport, or a post to a shared place at a chat transport. Text, the portal
 * and the reader's display are channels the design names that have no transport here yet; each is one
 * more case when it has.
 */
enum Channel: string
{
    /** Email to a person. */
    case Email = 'email';

    /** A direct message at a chat transport. */
    case ChatDirectMessage = 'chatDirectMessage';

    /** A post to a shared place at a chat transport. */
    case ChatChannel = 'chatChannel';

    /**
     * How a transport carries a message on this channel.
     */
    public function carriedAs(): MessageChannel
    {
        return match ($this) {
            self::Email => MessageChannel::Email,
            self::ChatDirectMessage, self::ChatChannel => MessageChannel::Chat,
        };
    }

    /**
     * Which version of a notification's wording a message on this channel is made from (D201, R277): a
     * fact of the channel, never chosen for one notification. A channel added later says which.
     */
    public function carries(): WordingVersion
    {
        return match ($this) {
            self::Email => WordingVersion::Long,
            self::ChatDirectMessage, self::ChatChannel => WordingVersion::Short,
        };
    }

    /**
     * Whether it goes to a shared place, where nothing personal is ever sent (SLK-9).
     */
    public function isShared(): bool
    {
        return $this === self::ChatChannel;
    }
}
