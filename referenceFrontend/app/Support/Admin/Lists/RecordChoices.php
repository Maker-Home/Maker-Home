<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\Contracts\PooledReader;

/**
 * Where the choices of a filter of a record are read (docs/design.md ADM-1): the records a person may
 * filter the list by, such as the plans, each by its id with its name. The container makes it once for
 * the request, so it asks the API as the person signed in, and the bar asks for its read with the list's
 * own before it reads the choices ({@see ListBars::ask()}).
 */
interface RecordChoices extends PooledReader
{
    /**
     * The records to choose among.
     *
     * @return ?array<string, string> Each record's name by its id; null where they cannot be read for this
     *                                person, so the pill offers only Any.
     */
    public function choices(): ?array;
}
