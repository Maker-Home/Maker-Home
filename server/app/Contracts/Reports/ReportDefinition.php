<?php

declare(strict_types=1);

namespace App\Contracts\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Reports\ReportDefinitions;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * A report of the catalogue (REP-1 to REP-4, REP-8): what a part declares, in its own
 * service provider, through {@see ReportDefinitions::add()}, for each report or list it offers. The engine runs
 * it, keeps its result, takes out for each caller what that caller may not see, adds it up, exports it
 * and sends it on a schedule; a definition does none of that.
 *
 * A definition gives its rows for a query, every row it finds, and decides nothing about who reads them:
 * a row about a person names that person, and the engine asks the permission function about each, so a
 * person the caller may not be given is in no row and no total (REP-7). It reads only what was recorded,
 * so that a run for a past day gives what was true at that day's end (REP-2), and computes each thing it
 * counts as its written definition says, the same way wherever it appears (REP-1). A report over the
 * ledger reads the ledger's reader and adds nothing up a second way: its money columns carry their
 * currency, and their totals, each currency apart, are the definition's own ({@see moneyTotals()}). The
 * engine adds up only counts.
 *
 * What a run tells besides its cells is declared too, so the engine can refuse or leave it out: the class
 * a row tells by being there ({@see rowClass()}), the class of the field each parameter filters on
 * ({@see ReportParameter::$filters}), and the class a run for a day before today tells
 * ({@see pastDayClass()}).
 */
interface ReportDefinition
{
    /** The most columns, numbers, parameters or orders a definition has, each counted apart, which the catalogue of reports refuses past as a definition is first read. */
    public const int MOST_PARTS = 25;

    /** The report's key, lowerCamelCase and unique across the catalogue: `peopleList`. */
    public function key(): string;

    /** Its name, for a person. */
    public function name(): string;

    /** What it shows, in a sentence or two. */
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

    /** Whether it is run for one day or over a period. */
    public function period(): ReportPeriodType;

    /**
     * Whether a run over a period may set the totals of the period just before beside its own (REP-9).
     * Only a report of a period does.
     */
    public function comparesPeriods(): bool;

    /**
     * The permissions a caller needs to run it, beside `reports.reportRun.create`: its every-record key, and its mine
     * twin where a relationship also gives it, so a caller who holds it only that way sees only the rows of the
     * people it reaches.
     *
     * @return list<Permission>
     */
    public function permissions(): array;

    /**
     * Whether it holds the personal data of more than one person (REP-7): every report with a column of
     * a person's field does, and the registry refuses one that says otherwise.
     */
    public function holdsPersonalData(): bool;

    /** Whether it is heavy, so is worked by the worker and read once it is done (REP-8). */
    public function isHeavy(): bool;

    /**
     * The visibility class of a person's private fields a row about a person tells by being there: a row is
     * kept only for a caller who sees this class on its person (SEC-10, REP-7). A list of memberships tells
     * that its holder holds one, which is of the class `account`; null for a row that tells nothing private of
     * its person, which the report's own permission gives. A report whose rows are people says so
     * ({@see PeopleRows}).
     */
    public function rowClass(): ?VisibilityClass;

    /**
     * The visibility class a run for a day before today tells of every row, beside its cells: a list kept
     * to the records on file by that day tells the day each was made. A run for such a day is refused to
     * a caller who does not see this class for everyone. Null where a past day tells nothing more.
     */
    public function pastDayClass(): ?VisibilityClass;

    /**
     * The totals of its totaled money columns for a query, each currency apart, by the column's key, read
     * from the ledger's reader over every row the query finds, so a total is neither short when a run
     * is cut nor added across currencies. Asked only where it has a totaled money column; a report with
     * none answers an empty array.
     *
     * @param  ReportQuery  $query  The days, the moment and the parameters.
     * @return array<string, list<Money>>
     */
    public function moneyTotals(ReportQuery $query): array;

    /**
     * Its rows for a query, every row it finds, in the order they are shown, a money column's cell an
     * amount with its currency. It stops once it has found one more than the most a run keeps, which it
     * is told, and gives no more than that.
     *
     * @param  ReportQuery  $query  The days, the moment and the parameters.
     * @param  int  $limit  The most rows a run keeps; one more than that says there were more.
     * @return list<ReportRowValues>
     */
    public function rows(ReportQuery $query, int $limit): array;
}
