<?php

declare(strict_types=1);

namespace Tests\Support\Reports;

use App\Contracts\Reports\DownloadableReport;
use App\Contracts\Reports\RowPermissionReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Closure;

/**
 * A report a test declares: a person's name, a group, a count that is added up and a day of birth, and
 * where the test asks, an amount of money its own totals are given for, with the rows a test gives for
 * each query, and the queries it was asked, so a test can see what the engine asked for and what it took
 * out. It keeps to the limit it is given, as every definition does: one row more than the limit at most.
 * Where the test asks, it declares permissions its rows may ask; otherwise none. It is given as a file, as
 * the voting roll and the accounting export are, so a test reaches the file a run is written as.
 */
final class SampleReport implements DownloadableReport, RowPermissionReport
{
    /** @var list<ReportQuery> The queries it was asked, in order. */
    public array $asked = [];

    /**
     * @param  string  $key  Its key, the test's own.
     * @param  ReportPeriodType  $period  What it is run for.
     * @param  bool  $heavy  Whether it is heavy.
     * @param  Permission  $permission  The permission it needs.
     * @param  Closure(ReportQuery): list<ReportRowValues>  $rows  Its rows for a query.
     * @param  bool  $personal  Whether it holds personal data: without it, no column shows a person's field.
     * @param  ?bool  $saysPersonal  What it says of holding personal data, where that is not what it holds.
     * @param  VisibilityClass  $rowClass  The class a row tells by being there.
     * @param  ?Closure(ReportQuery): array<string, list<Money>>  $moneyTotals  Its money totals for a
     *                                                                          query; null for a report
     *                                                                          with no money column.
     * @param  ?VisibilityClass  $colourFilters  The class of a person's field its one parameter filters on.
     * @param  list<Permission>  $rowPermissions  The permissions its rows may ask.
     * @param  int  $moreColumns  How many columns of a count it has beside its own.
     */
    public function __construct(
        private readonly string $key,
        private readonly ReportPeriodType $period,
        private readonly bool $heavy,
        private readonly Permission $permission,
        private readonly Closure $rows,
        private readonly bool $personal = true,
        private readonly ?bool $saysPersonal = null,
        private readonly ?VisibilityClass $rowClass = null,
        private readonly ?Closure $moneyTotals = null,
        private readonly ?VisibilityClass $colourFilters = null,
        private readonly array $rowPermissions = [],
        private readonly int $moreColumns = 0,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return $this->key;
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Sample report';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Counts a test gives.';
    }

    /**
     * What it counts.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [new ReportNumber('Count', 'What the test gives.')];
    }

    /**
     * One parameter, with choices.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [new ReportParameter('colour', 'A colour.', ['red', 'blue'], filters: $this->colourFilters)];
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('name', 'Name', ReportColumnType::Text, $this->personal ? VisibilityClass::Profile : null),
            new ReportColumn('group', 'Group', ReportColumnType::Text),
            new ReportColumn('count', 'Count', ReportColumnType::Integer, totaled: true),
            new ReportColumn('dateOfBirth', 'Date of birth', ReportColumnType::Date, $this->personal ? VisibilityClass::Private : null),
            ...($this->moneyTotals === null ? [] : [new ReportColumn('amount', 'Amount', ReportColumnType::Money, $this->personal ? VisibilityClass::Money : null, totaled: true)]),
            ...array_map(static fn (int $number): ReportColumn => new ReportColumn("more{$number}", "More {$number}", ReportColumnType::Integer), $this->moreColumns === 0 ? [] : range(1, $this->moreColumns)),
        ];
    }

    /**
     * What it is run for.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return $this->period;
    }

    /**
     * A report of a period compares periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return $this->period === ReportPeriodType::Period;
    }

    /**
     * The permission it was made with, and that permission's mine twin where the catalogue has one, as a report
     * declares it beside its every-record key.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        $twin = $this->permission->mine();

        return $twin === null ? [$this->permission] : [$this->permission, $twin];
    }

    /**
     * It holds personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return $this->saysPersonal ?? $this->personal;
    }

    /**
     * Whether it is heavy.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return $this->heavy;
    }

    /**
     * The class a row tells by being there.
     */
    #[\Override]
    public function rowClass(): ?VisibilityClass
    {
        return $this->rowClass;
    }

    /**
     * The permissions the test says its rows may ask.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function rowPermissions(): array
    {
        return $this->rowPermissions;
    }

    /**
     * A past day tells nothing more.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The money totals the test gives.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return $this->moneyTotals === null ? [] : ($this->moneyTotals)($query);
    }

    /**
     * The rows the test gives, one more than the limit at most.
     *
     * @param  ReportQuery  $query  The query.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $this->asked[] = $query;

        return array_slice(($this->rows)($query), 0, $limit + 1);
    }
}
