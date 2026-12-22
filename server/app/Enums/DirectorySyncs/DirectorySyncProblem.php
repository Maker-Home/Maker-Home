<?php

declare(strict_types=1);

namespace App\Enums\DirectorySyncs;

/**
 * What stopped a directory sync's last run, or held part of it over to the next (docs/design.md
 * SLK-4, SLK-11): each is said to an admin in one sentence, and the next run tries again.
 */
enum DirectorySyncProblem: string
{
    /** The chat service could not be asked, or did not answer as its documentation says, so nothing was changed. */
    case Unavailable = 'unavailable';

    /** The chat plugin no longer keeps the members of its channels, or is switched off. */
    case NotKept = 'notKept';

    /** The chat service would not let the channel be read: it was deleted or archived, or the app is not in it. */
    case ChannelUnreadable = 'channelUnreadable';

    /** More people left the set than one run removes, so the rest wait for the next runs. */
    case RemovalsLeftOver = 'removalsLeftOver';

    /**
     * The problem in a sentence an admin reads, naming the chat service.
     *
     * @param  string  $service  The chat service's name, as its plugin gives it.
     */
    public function sentence(string $service): string
    {
        return match ($this) {
            self::Unavailable => "{$service} could not be reached, or did not answer as expected. Nothing was changed, and the next sync tries again.",
            self::NotKept => "The {$service} plugin is not adding or removing people. Check that it is enabled and up to date.",
            self::ChannelUnreadable => "The channel could not be read. Check that it still exists and that the {$service} app is in it.",
            self::RemovalsLeftOver => 'More people left this part of the directory than one sync removes. The rest are removed by the next syncs.',
        };
    }
}
