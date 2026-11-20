<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Enums\Catalogue\Permission;
use App\Support\Memberships\Money;
use App\Support\PublicId;

/**
 * One row as a report's definition gives it, before anything is taken out for the caller (docs/design.md
 * REP-7): the person it is about, where it is about one, and a value for each column, by key. A row
 * about a person is shown only to a caller the permission function lets see that person, and its cells
 * only in the classes the caller sees on them. A row that asks a permission is shown only to a reader who
 * holds it for every record, and is left out whole otherwise, as a column that asks one is emptied
 * ({@see ReportColumn::$shownWith}): it is for a row that exists only because of figures the reader may
 * not be given.
 */
final readonly class ReportRowValues
{
    /**
     * @param  ?PublicId  $personId  Whom the row is about; null for a row about nobody.
     * @param  array<string, string|int|bool|Money|null>  $cells  Each column's value, by its key; a
     *                                                            column not given is empty, and a
     *                                                            column of money holds an amount
     *                                                            with its currency.
     * @param  ?int  $groupCount  For a row of a group, how many rows are in it; null for a row that is
     *                            not a group.
     * @param  ?Permission  $shownWith  The permission a reader holds for every record to be given the
     *                                  row; null for none.
     */
    public function __construct(
        public ?PublicId $personId,
        public array $cells,
        public ?int $groupCount = null,
        public ?Permission $shownWith = null,
    ) {}
}
