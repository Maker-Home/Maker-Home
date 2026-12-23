<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where the work that writes a record started.
 *
 * The API layer, the worker, an import and the command line each set the actor of their own origin.
 */
enum ActorOrigin: string
{
    /** A call to the API or a sign-in page. */
    case Request = 'request';

    /** A queued or scheduled job: the system's doing (AUD-4). */
    case Job = 'job';

    /** A record brought in by an import (AUD-4, MIG-22). */
    case Import = 'import';

    /** A command run on the server, for a named person (OPS-31). */
    case CommandLine = 'commandLine';
}
