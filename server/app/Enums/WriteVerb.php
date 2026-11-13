<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a statement writes a table, as the write guard reads it.
 */
enum WriteVerb: string
{
    /** INSERT, COPY ... FROM, and SELECT ... INTO, which makes and fills a table. */
    case Insert = 'insert';

    case Update = 'update';

    case Delete = 'delete';

    case Truncate = 'truncate';

    /** MERGE, which may insert, update and delete at once. */
    case Merge = 'merge';
}
