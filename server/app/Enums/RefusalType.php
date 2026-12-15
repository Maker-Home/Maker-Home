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
    case InvalidArgument = 'invalidArgument';

    /** No credential came with a request that needs one, or the credential is not valid. */
    case NoCredential = 'noCredential';

    /** The caller may not use this operation, or may not be given a record it names, whether or not it exists (SEC-10). */
    case Forbidden = 'forbidden';

    /** The record does not exist, and the caller would be given it if it did (SEC-10). */
    case NotFound = 'notFound';

    /** The request clashes with the state of the record, such as a repeated key with a different body. */
    case Conflict = 'conflict';

    /**
     * A write that changes a record came without the record's version tag in `If-Match` (API-26, RFC 6585
     * section 3).
     */
    case PreconditionRequired = 'preconditionRequired';

    /**
     * The record changed since the caller read the version tag the write sent in `If-Match`, so nothing was
     * written (API-26, RFC 9110 sections 13.1.1 and 15.5.13).
     */
    case PreconditionFailed = 'preconditionFailed';

    /** A rule of the system refused it: a missing certification, a full session. */
    case Rule = 'rule';

    /** The caller has made too many requests of this session for now (SEC-7). */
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
     * limit, since each retry would lengthen the wait, never one of the server's own state, and never a
     * write's missing or stale version tag, which another caller's save or a client that read nothing first
     * brings about and which guesses nothing (API-26).
     */
    public function isFailure(): bool
    {
        return match ($this) {
            self::InvalidArgument, self::TooLarge, self::NoCredential, self::Forbidden, self::NotFound, self::Conflict, self::Rule => true,
            self::PreconditionRequired, self::PreconditionFailed, self::RateLimited, self::Unexpected, self::Unavailable => false,
        };
    }
}
