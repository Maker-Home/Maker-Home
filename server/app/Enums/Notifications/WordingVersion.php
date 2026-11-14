<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * Which of a notification's two wordings a message is made from (docs/design.md NTF-1, D201, R277). Each
 * channel carries one of the two, as a fact of the channel ({@see Channel::carries()}), and a
 * notification is never worded for a channel.
 */
enum WordingVersion: string
{
    /** The long version: a subject line and a body. Email carries it. */
    case Long = 'long';

    /** The short version: a body alone. A chat message carries it, to one person or to a shared place. */
    case Short = 'short';

    /**
     * Whether a wording of this version has a subject line.
     */
    public function hasSubject(): bool
    {
        return match ($this) {
            self::Long => true,
            self::Short => false,
        };
    }
}
