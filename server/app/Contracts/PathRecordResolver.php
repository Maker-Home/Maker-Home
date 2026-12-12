<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Api\PathRecords;

/**
 * Turns one id in an operation's path into the record it names (docs/design.md SEC-10).
 *
 * The part that owns a path parameter, such as `personId`, registers its resolver once
 * ({@see PathRecords}), and every operation with that parameter is given the record.
 * An unknown id, an id of the wrong shape, or, for a part, a record that is not under the record before it in
 * the path, is null. Whether the caller may reach the record is not asked here: the layer judges each record as
 * it is resolved, the parent first, and answers an id that names nothing as the caller is permitted to be told.
 *
 * A parameter is a part of the one before it only where its resolver narrows to that record: it reads it in
 * the records before it and answers null for another parent's record as for an id of none, as a passkey is
 * found only among the passkeys of the person the path named. Such a resolver says so ({@see self::parentParameter()}).
 * An id of a part that names nothing is not found to whoever reached its parent. Every other parameter is
 * judged as a first record, wherever it stands in the path, a person named after another record among them.
 */
interface PathRecordResolver
{
    /**
     * The record an id names.
     *
     * @param  string  $value  The path segment, exactly as sent.
     * @param  array<string, object>  $resolvedBefore  The records of the parameters before it, by name.
     * @return ?object The record, or null when there is none to give.
     */
    public function resolve(string $value, array $resolvedBefore): ?object;

    /**
     * The parameter whose record this one is a part of, which it reads in `$resolvedBefore` and narrows to; null
     * where it narrows to none, a resolver that reads the record before it only to join its own to it among them.
     */
    public function parentParameter(): ?string;
}
