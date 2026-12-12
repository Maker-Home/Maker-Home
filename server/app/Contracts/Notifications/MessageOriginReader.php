<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Services\Notifications\MessageOrigins;
use App\Support\Notifications\MessageWriter;

/**
 * Who wrote the messages that a part's records caused (docs/design.md MSG-8, P6): the part that keeps the
 * record a message was sent for, an admin's message, a registration's thread or a broadcast, reads its
 * writer from that record, so nothing about the writer is kept twice. A part registers its reader with
 * {@see MessageOrigins} from its own service provider.
 */
interface MessageOriginReader
{
    /**
     * Who wrote the messages of some origins, read in one statement.
     *
     * @param  list<string>  $origins  The origins: for a notification, the origin its messages were recorded
     *                                 with; for a broadcast's messages, the broadcast's row key as text.
     * @return array<array-key, MessageWriter> By origin, a broadcast's row key as an integer; one the part keeps no record of is left out.
     */
    public function getWriters(array $origins): array;
}
