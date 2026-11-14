<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Through which credential the actor came (AUD-1).
 */
enum CredentialKind: string
{
    /** A person's token from signing in. */
    case Token = 'token';

    /** A person's own personal token (API-18). */
    case PersonalToken = 'personalToken';

    /** An integration key (API-22). */
    case IntegrationKey = 'integrationKey';

    /** A shell on the server (OPS-31). */
    case CommandLine = 'commandLine';

    /** No credential: the system by itself, or a public call. */
    case None = 'none';

    // The sign-in part.

    /** A single-purpose link's token, for one record (SEC-32). */
    case Link = 'link';

    /** A hand-over's token, for the person whose forms are filled in (SEC-33). */
    case HandOver = 'handOver';
}
