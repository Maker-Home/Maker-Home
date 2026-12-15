<?php

declare(strict_types=1);

namespace App\Enums\Contract;

/**
 * What an operation's limit by target is counted by (docs/design.md SEC-7, API-10, R47): the value of
 * one of its inputs, the record one of its path's parameters names, or the caller. The contract writes it
 * as `by` in `x-rateLimitTarget`.
 */
enum RateLimitTargetType: string
{
    /** The value of a field of the input, read as it was sent. */
    case Field = 'field';

    /** The id one parameter of the path names, read as it was sent. */
    case PathRecord = 'pathRecord';

    /** The caller's own person, or where the caller has none, the caller's address as it is worked out. */
    case Caller = 'caller';

    /**
     * An address a person typed for their own messages, the value of a field of the input: counted under one
     * count that every operation and every session aimed at that address shares, by its own setting (SEC-14).
     */
    case TypedAddress = 'typedAddress';
}
