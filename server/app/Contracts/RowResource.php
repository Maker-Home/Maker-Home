<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * A record that an operation may answer alone as the row a list would show of it (docs/design.md SEC-10,
 * MEM-22): the same session and the same fields a page of that list gives for it, with the fields read alone
 * left out, as the answer writer leaves them out of a row of a page. A record answered so says it here,
 * where it was made as a row, so that one made as a whole read and missing a field read alone is still a
 * fault.
 */
interface RowResource
{
    /**
     * Whether this record was made as a row of a list, and is written without its fields read alone.
     */
    public function isRow(): bool;
}
