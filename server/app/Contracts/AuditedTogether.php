<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * A record some of whose columns are written in the trail with another (docs/design.md AUD-1): every entry
 * of an update that changes the one names the others too, before and after, even where they did not
 * change, so each such change carries its own value of them. A person's legal name is written with why it
 * changed, so an entry of a change of the name holds its reason even where it is the last change's.
 */
interface AuditedTogether
{
    /**
     * Each column, with the columns every entry that changes it names too.
     *
     * @return array<string, list<string>> Column name to the column names written with it.
     */
    public static function auditWrittenTogether(): array;
}
