<?php

declare(strict_types=1);

namespace App\Enums\Access;

/**
 * Why a tool session ended (docs/design.md ACC-9, ACC-8, ACC-24).
 */
enum ToolSessionEndReason: string
{
    /** The person pressed Done at the reader. */
    case Done = 'done';

    /** The person scanned again at the reader that opened it, on a tool that runs on and off. */
    case ScannedOff = 'scannedOff';

    /** Its time ran out: the reader's timer said so, or nothing was heard by its limit. */
    case TimeUp = 'timeUp';

    /** The reader reported the tool idle. */
    case Idle = 'idle';

    /**
     * The reader switched the tool off for a cause of its own, such as out of service, a fault or a
     * restart, or the reader was revoked, retired or set up again while the session was open.
     */
    case Stopped = 'stopped';

    /**
     * The reasons a reader may send when it ends a session itself: every reason but a scan off, which
     * only the access check records.
     *
     * @return list<self>
     */
    public static function reported(): array
    {
        return [self::Done, self::TimeUp, self::Idle, self::Stopped];
    }
}
