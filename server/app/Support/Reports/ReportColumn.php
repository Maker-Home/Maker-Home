<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;

/**
 * One column of a report (docs/design.md REP-1, REP-3, REP-7): its key, its title, what it holds, the
 * visibility class of a person's field it shows, and whether it is added up. A cell of a column with a
 * class is shown only to a caller who sees that class on the row's person, and is empty otherwise, as a
 * field of that class is on any answer (SEC-10).
 */
final readonly class ReportColumn
{
    /**
     * @param  string  $key  lowerCamelCase, unique within the report.
     * @param  string  $title  The heading a person reads.
     * @param  ReportColumnType  $type  What each cell holds.
     * @param  ?VisibilityClass  $visibility  The class of a person's field it shows; null for a column
     *                                        that shows nothing of a person.
     * @param  bool  $totaled  Whether it is added up, over the rows and over each group: only a column of
     *                         whole numbers is.
     *
     * @throws \InvalidArgumentException For a key that is not lowerCamelCase, or a total of a column that
     *                                   holds no whole numbers.
     */
    public function __construct(
        public string $key,
        public string $title,
        public ReportColumnType $type,
        public ?VisibilityClass $visibility = null,
        public bool $totaled = false,
    ) {
        if (preg_match('/^[a-z][A-Za-z0-9]{0,39}$/', $key) !== 1) {
            throw new \InvalidArgumentException("A report column's key is lowerCamelCase: {$key}.");
        }
        if ($totaled && $type !== ReportColumnType::Integer) {
            throw new \InvalidArgumentException("Only a column of whole numbers is added up: {$key}.");
        }
    }
}
