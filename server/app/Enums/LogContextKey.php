<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The names under which the facts every log line carries are kept in Laravel's Context
 * (docs/codingStandards.md, Logging).
 *
 * Laravel adds everything in the Context to each log record and carries it into every queued job, so a
 * fact is set once, where it becomes known, and never passed to a log call. Where a request came from is
 * three facts, as in the audit trail: the address stated, the address of the connection, and what
 * vouched for the first.
 */
enum LogContextKey: string
{
    /** The request id: one per API request, per queued job's origin, and per command run. */
    case RequestId = 'requestId';

    /** The person or integration key acting. */
    case Actor = 'actor';

    /** The address the caller stated, when a key that may state one did. */
    case StatedAddress = 'statedAddress';

    /** The address of the connection. */
    case ConnectionAddress = 'connectionAddress';

    /** What vouched for the stated address. */
    case AddressVouchedBy = 'addressVouchedBy';

    /** The frontend's key that vouched for the stated address, when one did. */
    case VouchingIntegrationKeyId = 'vouchingIntegrationKeyId';

    /**
     * The id a frontend gave its own request when it made this call, as the frontend's key stated it, so a
     * click is followed from the frontend's log into the server's (LOG-2).
     */
    case FrontendRequestId = 'frontendRequestId';

    /** The job being worked. */
    case Job = 'job';

    /** The hook being worked. */
    case Hook = 'hook';
}
