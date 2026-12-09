<?php

declare(strict_types=1);

namespace App\Enums\ClassRequests;

/**
 * What the writer of a message about a class suggestion was to it when they wrote (docs/design.md EVT-17,
 * EVT-46), kept as a fact: the person who suggested it on one side, and a steward of its area or an admin who
 * manages every class request on the other.
 */
enum ClassRequestMessageWrittenAs: string
{
    /** The person who suggested the class. */
    case Member = 'member';

    /** A steward of the suggestion's area: a holder of the permission limited to that area. */
    case Steward = 'steward';

    /** An admin who manages every class request, or an integration key given the permission. */
    case Admin = 'admin';
}
