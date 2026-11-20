<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What type of no a refusal is. The API layer maps each type to its HTTP status, and nothing else
 * chooses a status for a refusal.
 */
enum RefusalType: string
{
    /** The request could not be read: a missing or badly formed field. */
    case Malformed = 'malformed';

    /** No credential came with a request that needs one, or the credential is not valid. */
    case NoCredential = 'noCredential';

    /** The caller may not use this operation. */
    case Forbidden = 'forbidden';

    /** The record does not exist, or it is not the caller's: the two are answered alike (SEC-10). */
    case NotFound = 'notFound';

    /** The request clashes with the state of the record, such as a repeated key with a different body. */
    case Conflict = 'conflict';

    /** A rule of the system refused it: a missing certification, a full class. */
    case Rule = 'rule';

    /** The caller has made too many requests of this class for now (SEC-7). */
    case RateLimited = 'rateLimited';

    /** The request is larger than one request may be (SEC-17). */
    case TooLarge = 'tooLarge';

    /** Something failed that should not have: not the caller's doing, and the log has it (LOG-2). */
    case Unexpected = 'unexpected';

    /** The server cannot answer now, such as while it is down for maintenance. */
    case Unavailable = 'unavailable';

    /**
     * Whether a call answered with a refusal of this type fails, and so is counted against its source's
     * failure limit (docs/design.md SEC-7): every type a caller's own call brings about. Never one over a
     * limit, since each retry would lengthen the wait, and never one of the server's own state.
     */
    public function isFailure(): bool
    {
        return match ($this) {
            self::Malformed, self::TooLarge, self::NoCredential, self::Forbidden, self::NotFound, self::Conflict, self::Rule => true,
            self::RateLimited, self::Unexpected, self::Unavailable => false,
        };
    }
}
