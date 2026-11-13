<?php

declare(strict_types=1);

namespace App\Enums\Contract;

/**
 * What a text field of an answer holds, where its type alone does not say (docs/design.md API-6): the
 * contract's `format` of a string. A moment needs none, since a `DateTimeInterface` field is written as
 * a UTC date and time; a day, an email address and an address on the web are text and say so.
 */
enum StringFormat: string
{
    /** A day, in ISO 8601: `2000-01-31`. */
    case Date = 'date';

    /** An email address. */
    case Email = 'email';

    /** An absolute address on the web. */
    case Uri = 'uri';
}
