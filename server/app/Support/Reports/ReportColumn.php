<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;

/**
 * One column of a report (docs/design.md REP-1, REP-3, REP-7): its key, its title, what it holds, the
 * visibility class of a person's field it shows, whether it is totaled, and the permission its cells
 * ask. A cell of a column with a class is shown only to a caller who sees that class on the row's person,
 * and is empty otherwise, as a field of that class is on any answer (SEC-10). A cell of a column with a
 * permission is shown only to a reader who holds it for every record, and is empty otherwise, as a list
 * leaves out a field of a record the caller may not see; the column itself stays, for every reader.
 */
final readonly class ReportColumn
{
    /**
     * @param  string  $key  lowerCamelCase, unique within the report.
     * @param  string  $title  The heading a person reads.
     * @param  ReportColumnType  $type  What each cell holds.
     * @param  ?VisibilityClass  $visibility  The class of a person's field it shows; null for a column
     *                                        that shows nothing of a person.
     * @param  bool  $totaled  Whether it is totaled: a column of whole numbers is added up by the engine,
     *                         over the rows and over each group; a column of money is totaled by its
     *                         report, each currency apart ({@see ReportDefinition::moneyTotals()}).
     * @param  ?Permission  $shownWith  The permission a reader holds for every record to be given its
     *                                  cells, as a list asks it before it shows the field; null for none.
     *
     * @throws \InvalidArgumentException For a key that is not lowerCamelCase, or a total of a column that
     *                                   holds neither whole numbers nor money.
     */
    public function __construct(
        public string $key,
        public string $title,
        public ReportColumnType $type,
        public ?VisibilityClass $visibility = null,
        public bool $totaled = false,
        public ?Permission $shownWith = null,
    ) {
        if (preg_match('/^[a-z][A-Za-z0-9]{0,39}$/', $key) !== 1) {
            throw new \InvalidArgumentException("A report column's key is lowerCamelCase: {$key}.");
        }
        if ($totaled && $type !== ReportColumnType::Integer && $type !== ReportColumnType::Money) {
            throw new \InvalidArgumentException("Only a column of whole numbers or of money is totaled: {$key}.");
        }
    }
}
