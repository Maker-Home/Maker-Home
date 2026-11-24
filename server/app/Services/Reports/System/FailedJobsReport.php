<?php

declare(strict_types=1);

namespace App\Services\Reports\System;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\JobQueue\JobQueueItems;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The jobs failed for good now (docs/design.md REP-4, OPS-4, section 5.5): for each type of work with a
 * failed item, how many there are and the days the first and the last of them failed. They are read as
 * the job queue reads its failed items ({@see JobQueueItems::failedByType()}), the payload's facts block
 * by the same code, and no error text and nothing a job carried is read; nothing is stored.
 *
 * A failed item leaves when it is tried again, so the report shows the queue as it stands when it is run
 * ({@see ReportPeriodType::Now}). A row is about a type of work and names nobody, so it holds no personal
 * data. A count over every item is run only by a caller who holds the queue's permission for every
 * record ({@see WholeReport}).
 */
final readonly class FailedJobsReport implements WholeReport
{
    /**
     * @param  JobQueueItems  $items  The job queue's items.
     * @param  MembershipDays  $days  The day each failed.
     */
    public function __construct(
        private JobQueueItems $items,
        private MembershipDays $days,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'failedJobs';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Failed jobs';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each type of job, how many have failed and not been tried again, and when the first and the last of them failed, as the queue stands when the report is run.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('Job', 'Each type of job with a failed item, by its name.'),
            new ReportNumber('Failed', 'The items of it that failed for good and have not been tried again. An item tried again leaves the count.'),
            new ReportNumber('First failed', 'The day the first of them failed.'),
            new ReportNumber('Last failed', 'The day the last of them failed.'),
        ];
    }

    /**
     * It has no parameter of its own.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
    }

    /**
     * Its columns: the failed items are totaled.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('job', 'Job', ReportColumnType::Text),
            new ReportColumn('failed', 'Failed', ReportColumnType::Integer, totaled: true),
            new ReportColumn('firstFailed', 'First failed', ReportColumnType::Date),
            new ReportColumn('lastFailed', 'Last failed', ReportColumnType::Date),
        ];
    }

    /**
     * It shows the queue as it stands when it is run.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Now;
    }

    /**
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that reads the job queue.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::SystemJobView];
    }

    /**
     * It holds no personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * No row is about a person; the class is a name's, asked of none.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * It is never run for a past day.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * One row for each type of job with a failed item, by the type's name.
     *
     * @param  ReportQuery  $query  The moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $rows = [];
        foreach (array_slice($this->items->failedByType(), 0, $limit + 1) as $type) {
            $rows[] = new ReportRowValues(null, [
                'job' => $type['type'],
                'failed' => $type['failed'],
                'firstFailed' => $this->days->dayOf($type['first']),
                'lastFailed' => $this->days->dayOf($type['last']),
            ]);
        }

        return $rows;
    }
}
