<?php

declare(strict_types=1);

namespace App\Contracts\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ReportPeriodKind;
use App\Services\Reports\ReportDefinitions;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * A report of the catalogue (docs/design.md REP-1 to REP-4, REP-8): what a part declares, in its own
 * service provider, through {@see ReportDefinitions::add()}, for each report or list it offers. The engine runs
 * it, keeps its result, takes out for each caller what that caller may not see, adds it up, exports it
 * and sends it on a schedule; a definition does none of that.
 *
 * A definition gives its rows for a query, every row it finds, and decides nothing about who reads them:
 * a row about a person names that person, and the engine asks the permission function about each, so a
 * person the caller may not be given is in no row and no total (REP-7). It reads only what was recorded,
 * so that a run for a past day gives what was true at that day's end (REP-2), and computes each thing it
 * counts as its written definition says, the same way wherever it appears (REP-1). A report over the
 * ledger reads the ledger's reader and adds nothing up a second way.
 */
interface ReportDefinition
{
    /**
     * The report's key, lowerCamelCase and unique across the catalogue: `peopleList`.
     */
    public function key(): string;

    /**
     * Its name, for a person.
     */
    public function name(): string;

    /**
     * What it shows, in a sentence or two.
     */
    public function description(): string;

    /**
     * The written definition of every thing it counts or shows (REP-1).
     *
     * @return list<ReportNumber>
     */
    public function numbers(): array;

    /**
     * Its parameters beyond its day or period.
     *
     * @return list<ReportParameter>
     */
    public function parameters(): array;

    /**
     * Its columns, in the order they are shown.
     *
     * @return list<ReportColumn>
     */
    public function columns(): array;

    /**
     * Whether it is run for one day or over a period.
     */
    public function period(): ReportPeriodKind;

    /**
     * Whether a run over a period may set the totals of the period just before beside its own (REP-9).
     * Only a report of a period does.
     */
    public function comparesPeriods(): bool;

    /**
     * The permission a caller needs to run it, beside `reports.report.run`. Where a relationship also
     * gives it, a caller who holds it only that way sees only the rows of the people it reaches.
     */
    public function permission(): Permission;

    /**
     * Whether it holds the personal data of more than one person (REP-7): every report with a column of
     * a person's field does, and the registry refuses one that says otherwise.
     */
    public function holdsPersonalData(): bool;

    /**
     * Whether it is heavy, so is worked by the worker and read once it is done (REP-8).
     */
    public function isHeavy(): bool;

    /**
     * Its rows for a query, every row it finds, in the order they are shown. It may stop once it has
     * found more than the most a run keeps, which it is told.
     *
     * @param  ReportQuery  $query  The days, the moment and the parameters.
     * @param  int  $limit  The most rows a run keeps; one more than that says there were more.
     * @return list<ReportRowValues>
     */
    public function rows(ReportQuery $query, int $limit): array;
}
