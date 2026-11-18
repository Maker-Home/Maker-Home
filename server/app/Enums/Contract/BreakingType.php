<?php

declare(strict_types=1);

namespace App\Enums\Contract;

/**
 * The types of change that break a client built on the released contract (docs/design.md API-2, D171).
 * Adding an operation, an optional input, an answer field or a value of a list passes. One more type,
 * {@see self::Looser}, breaks no client: it is a protection made weaker, which the check fails too, until
 * a release of the contract accepts it.
 */
enum BreakingType: string
{
    /** An operation, a parameter, a body or a field is gone. */
    case Removed = 'removed';

    /** An operation keeps its method and path under another id. */
    case Renamed = 'renamed';

    /** A value is of another type, format or shape than it was. */
    case TypeChanged = 'typeChanged';

    /** An input that a client could leave out must now be sent. */
    case MadeRequired = 'madeRequired';

    /** A field that every answer carried can now be missing. */
    case MadeOptional = 'madeOptional';

    /** A value of a list of allowed values is gone. */
    case EnumValueRemoved = 'enumValueRemoved';

    /** The permission, a scope, the reauthentication or a field's visibility asks more of the caller. */
    case Stricter = 'stricter';

    /** A status the operation answered is no longer answered. */
    case StatusRemoved = 'statusRemoved';

    /** An input's default is another, or is gone, or is given where there was none: a caller who leaves the input out is answered otherwise. */
    case DefaultChanged = 'defaultChanged';

    /** An operation's permission, scopes, reauthentication or rate limit class protects it less than it did. */
    case Looser = 'looser';
}
