<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Contracts\Reports\DownloadableReport;
use App\Contracts\Reports\ReportDefinition;
use App\Contracts\Reports\SortedReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportPeriodType;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportSort;

/**
 * A report of the catalogue (REP-1, REP-4): what it shows, the written definition of each thing it counts,
 * its parameters and columns, the orders a list's report is run in, what it is run for, whether a run of it
 * is given as a file, and what running it needs, each parameter and order with the permissions it asks.
 */
#[Example(['key' => 'membershipCounts', 'name' => 'Members by plan', 'description' => 'How many members each plan has, by standing.', 'period' => 'day', 'comparesPeriods' => false, 'permission' => 'reports.membershipCounts.view', 'holdsPersonalData' => false, 'downloadable' => false, 'heavy' => false, 'rowClass' => null, 'pastDayClass' => null])]
final readonly class Report
{
    /**
     * @param  string  $key  Its key.
     * @param  string  $name  Its name.
     * @param  string  $description  What it shows.
     * @param  list<ReportNumberDefinition>  $numbers  The definition of every thing it counts or shows.
     * @param  list<ReportParameterDefinition>  $parameters  Its own parameters.
     * @param  list<ReportSortDefinition>  $sorts  The orders it may be run in, as `sort` takes them;
     *                                             empty for a report that takes no order.
     * @param  list<ReportColumnDefinition>  $columns  Its columns, in order.
     * @param  ReportPeriodType  $period  Whether it is run for a day or over a period.
     * @param  bool  $comparesPeriods  Whether a run may set the period before beside its own.
     * @param  Permission  $permission  The permission it needs beside `reports.reportRun.create`.
     * @param  bool  $holdsPersonalData  Whether it holds the personal data of more than one person, so a
     *                                   key needs the permission to export personal data to run it and a
     *                                   download of it is a personal export.
     * @param  bool  $downloadable  Whether a done run of it is given as a file
     *                              (`exportPersonalReportRun`): only the voting roll and the accounting
     *                              export are, since each is read into another system.
     * @param  bool  $heavy  Whether it is worked in the background, its run read once it is done.
     * @param  ?VisibilityClass  $rowClass  The private class a row about a person tells by being there: a caller
     *                                      is given only the rows of people on whom they see it. Null where a
     *                                      row tells nothing private of its person.
     * @param  ?VisibilityClass  $pastDayClass  The class a run for a day before today tells of every
     *                                          row: such a run is refused to a caller who does not see
     *                                          it for everyone. Null where a past day tells nothing more.
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $description,
        #[AtMost(ReportDefinition::MOST_PARTS)] public array $numbers,
        #[AtMost(ReportDefinition::MOST_PARTS)] public array $parameters,
        #[AtMost(ReportDefinition::MOST_PARTS)] public array $sorts,
        #[AtMost(ReportDefinition::MOST_PARTS)] public array $columns,
        public ReportPeriodType $period,
        public bool $comparesPeriods,
        public Permission $permission,
        public bool $holdsPersonalData,
        public bool $downloadable,
        public bool $heavy,
        public ?VisibilityClass $rowClass,
        public ?VisibilityClass $pastDayClass,
    ) {}

    /** The answer for a definition. */
    public static function of(ReportDefinition $definition): self
    {
        return new self(
            $definition->key(),
            $definition->name(),
            $definition->description(),
            array_map(static fn (ReportNumber $number): ReportNumberDefinition => new ReportNumberDefinition($number->name, $number->definition), $definition->numbers()),
            array_map(static fn (ReportParameter $parameter): ReportParameterDefinition => new ReportParameterDefinition($parameter->name, $parameter->description, $parameter->choices, $parameter->required, $parameter->filters, $parameter->permissions()), $definition->parameters()),
            $definition instanceof SortedReport ? array_map(static fn (ReportSort $sort): ReportSortDefinition => new ReportSortDefinition($sort->value, $sort->permissions()), $definition->sorts()) : [],
            self::columns($definition->columns()),
            $definition->period(),
            $definition->comparesPeriods(),
            $definition->permissions()[0],
            $definition->holdsPersonalData(),
            $definition instanceof DownloadableReport,
            $definition->isHeavy(),
            $definition->rowClass(),
            $definition->pastDayClass(),
        );
    }

    /**
     * The answers for columns.
     *
     * @param  list<ReportColumn>  $columns  The columns.
     * @return list<ReportColumnDefinition>
     */
    public static function columns(array $columns): array
    {
        return array_map(static fn (ReportColumn $column): ReportColumnDefinition => new ReportColumnDefinition($column->key, $column->title, $column->type, $column->visibility, $column->totaled), $columns);
    }
}
