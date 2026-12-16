<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The shape of an id the server gives a record (docs/codingStandards.md, Database and data): exactly
 * {@see LENGTH} letters and digits. Every route pattern and every check of an id on the frontend reads it here,
 * and no other file writes the length.
 */
final class Ids
{
    /** The length of every id, in characters. */
    public const int LENGTH = 8;

    /** An id, as a route's pattern or a part of a larger pattern. */
    public const string PATTERN = '[A-Za-z0-9]{'.self::LENGTH.'}';

    /** A whole text that is an id. */
    public const string REGEX = '/^'.self::PATTERN.'\z/';
}
