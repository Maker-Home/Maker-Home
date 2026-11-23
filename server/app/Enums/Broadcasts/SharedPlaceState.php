<?php

declare(strict_types=1);

namespace App\Enums\Broadcasts;

/**
 * Where the post of a broadcast to one shared place stands (docs/design.md MSG-8, MSG-12): worked out from the
 * message the send recorded for the place, and never kept.
 */
enum SharedPlaceState: string
{
    /** Not handed over yet: no send started, or its message waits, a retry among them. */
    case Waiting = 'waiting';

    /** A transport took it. */
    case Sent = 'sent';

    /** It was not handed over and will not be: the transport refused it, or its tries ran out. Nothing sends it again. */
    case Failed = 'failed';
}
