<?php

declare(strict_types=1);

namespace App\Enums\Channels;

/**
 * What stopped an automatic channel's last run, or held part of it over to the next (docs/design.md
 * SLK-4, SLK-11): each is said to an admin in one sentence, and the next run tries again.
 */
enum AutomaticChannelProblem: string
{
    /** The chat service could not be asked, so nothing was changed. */
    case Unavailable = 'unavailable';

    /** The chat plugin no longer keeps the members of its channels, or is switched off. */
    case NotKept = 'notKept';

    /** The chat service would not let the channel be read: it was deleted or archived, or the app is not in it. */
    case ChannelUnreadable = 'channelUnreadable';

    /** More people no longer qualify than one run removes, so the rest wait for the next runs. */
    case RemovalsLeftOver = 'removalsLeftOver';

    /**
     * The problem in a sentence an admin reads.
     */
    public function sentence(): string
    {
        return match ($this) {
            self::Unavailable => 'The chat service could not be reached. Nothing was changed, and the next run tries again.',
            self::NotKept => 'The chat plugin does not add or remove people now. Check that it is enabled and up to date.',
            self::ChannelUnreadable => 'The channel could not be read. Check that it still exists and that the app is in it.',
            self::RemovalsLeftOver => 'More people no longer qualify than one run removes. The rest are removed by the next runs.',
        };
    }
}
