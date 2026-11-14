<?php

declare(strict_types=1);

namespace Tests\Support\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodKind;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Closure;

/**
 * A report a test declares: a person's name, a group, a count that is added up and a day of birth, with
 * the rows a test gives for each query, and the queries it was asked, so a test can see what the engine
 * asked for and what it took out.
 */
final class SampleReport implements ReportDefinition
{
    /** @var list<ReportQuery> The queries it was asked, in order. */
    public array $asked = [];

    /**
     * @param  string  $key  Its key, the test's own.
     * @param  ReportPeriodKind  $period  What it is run for.
     * @param  bool  $heavy  Whether it is heavy.
     * @param  Permission  $permission  The permission it needs.
     * @param  Closure(ReportQuery): list<ReportRowValues>  $rows  Its rows for a query.
     * @param  bool  $personal  Whether it holds personal data: without it, no column shows a person's field.
     * @param  ?bool  $saysPersonal  What it says of holding personal data, where that is not what it holds.
     */
    public function __construct(
        private readonly string $key,
        private readonly ReportPeriodKind $period,
        private readonly bool $heavy,
        private readonly Permission $permission,
        private readonly Closure $rows,
        private readonly bool $personal = true,
        private readonly ?bool $saysPersonal = null,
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
        return [new ReportParameter('colour', 'A colour.', ['red', 'blue'])];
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
            new ReportColumn('name', 'Name', ReportColumnType::Text, $this->personal ? VisibilityClass::Name : null),
            new ReportColumn('group', 'Group', ReportColumnType::Text),
            new ReportColumn('count', 'Count', ReportColumnType::Integer, totaled: true),
            new ReportColumn('dateOfBirth', 'Date of birth', ReportColumnType::Date, $this->personal ? VisibilityClass::Age : null),
        ];
    }

    /**
     * What it is run for.
     */
    #[\Override]
    public function period(): ReportPeriodKind
    {
        return $this->period;
    }

    /**
     * A report of a period compares periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return $this->period === ReportPeriodKind::Period;
    }

    /**
     * The permission it needs.
     */
    #[\Override]
    public function permission(): Permission
    {
        return $this->permission;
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
     * The rows the test gives.
     *
     * @param  ReportQuery  $query  The query.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $this->asked[] = $query;

        return ($this->rows)($query);
    }
}
