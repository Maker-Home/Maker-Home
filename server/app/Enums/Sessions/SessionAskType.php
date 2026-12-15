<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * What a session asks of a person who comes (docs/design.md EVT-12, AGR-4, AGE-4). Each is stated here and checked at registration.
 */
enum SessionAskType: string
{
    /** It is for members alone. */
    case MembersOnly = 'membersOnly';

    /** An age band comes only with a guardian, or not at all. */
    case Age = 'age';

    /** The agreements the session asks to be signed, each current: those its place requires and its program's documents. */
    case Agreements = 'agreements';
}
