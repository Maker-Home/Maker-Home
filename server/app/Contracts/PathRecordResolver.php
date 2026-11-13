<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Api\PathRecords;

/**
 * Turns one id in an operation's path into the record it names (docs/design.md SEC-10).
 *
 * The part that owns a path parameter, such as `personId`, registers its resolver once
 * ({@see PathRecords}), and every operation with that parameter is given the record.
 * An unknown id, an id of the wrong shape, or a record that does not belong to the records named before
 * it in the path, is null: the layer answers not found. Whether the caller may reach the record is not
 * asked here; the permission function is asked next.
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
}
