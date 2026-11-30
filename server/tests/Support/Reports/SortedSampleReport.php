<?php

declare(strict_types=1);

namespace Tests\Support\Reports;

use App\Contracts\Reports\SortedReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportPeriodType;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Reports\ReportSort;

/**
 * A report a test declares that may be run in the orders the test gives: a {@see SampleReport} in all
 * else, so a test can save, share and run a view in an order on a field a caller may not see.
 */
final readonly class SortedSampleReport implements SortedReport
{
    /**
     * @param  SampleReport  $sample  The report in all but its orders.
     * @param  list<ReportSort>  $sorts  Its orders.
     */
    public function __construct(
        private SampleReport $sample,
        private array $sorts,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return $this->sample->key();
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return $this->sample->name();
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return $this->sample->description();
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return $this->sample->numbers();
    }

    /**
     * Its parameters.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return $this->sample->parameters();
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return $this->sample->columns();
    }

    /**
     * What it is run for.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return $this->sample->period();
    }

    /**
     * Whether it compares periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return $this->sample->comparesPeriods();
    }

    /**
     * The permission it was made with, alone.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return $this->sample->permissions();
    }

    /**
     * Whether it holds personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return $this->sample->holdsPersonalData();
    }

    /**
     * Whether it is heavy.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return $this->sample->isHeavy();
    }

    /**
     * The class a row tells.
     */
    #[\Override]
    public function rowClass(): ?VisibilityClass
    {
        return $this->sample->rowClass();
    }

    /**
     * The class a past day tells.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return $this->sample->pastDayClass();
    }

    /**
     * Its orders.
     *
     * @return list<ReportSort>
     */
    #[\Override]
    public function sorts(): array
    {
        return $this->sorts;
    }

    /**
     * Its money totals.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return $this->sample->moneyTotals($query);
    }

    /**
     * Its rows.
     *
     * @param  ReportQuery  $query  The query.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        return $this->sample->rows($query, $limit);
    }
}
