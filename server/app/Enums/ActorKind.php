<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Who did it, as the contract's audit entry names it (AUD-1, AUD-4, OPS-31).
 */
enum ActorKind: string
{
    /** A person, signed in. */
    case Person = 'person';

    /** An integration key on its own. */
    case IntegrationKey = 'integrationKey';

    /** The system by itself, with a cause; or a public call that no credential came with. */
    case System = 'system';

    /** The command line on the server, for a named person. */
    case CommandLine = 'commandLine';

    // The sign-in part.

    /** A single-purpose link that stands for an address and no person (R56). */
    case Link = 'link';
}
