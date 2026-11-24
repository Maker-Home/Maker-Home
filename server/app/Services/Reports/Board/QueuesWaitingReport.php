<?php

declare(strict_types=1);

namespace App\Services\Reports\Board;

use App\Contracts\Reports\WholeReport;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Memberships\MembershipDays;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueueSettings;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Reports\ReportsSettings;

/**
 * The queues waiting too long (docs/design.md REP-4, REP-5, QUE-2, P6): for each queue with an item whose
 * fact has held longer than the setting's days, how many such items it has and since when the oldest has
 * waited. A queue says only what waits now and keeps no past, so the report reads the present and takes
 * no day ({@see ReportPeriodType::Now}). Each queue's items are its reader's own ({@see QueueItems::facts()}),
 * counted when the report is run and never stored.
 *
 * A row is about a queue and names nobody, and yet counts items a person who works one queue may not be
 * given, so it is given only to a caller who manages the queues for every record ({@see WholeReport}).
 * The board's monthly send is this report and the board summary, two schedules to the same role.
 */
final readonly class QueuesWaitingReport implements WholeReport
{
    /**
     * @param  QueueSettings  $queues  Every declared queue.
     * @param  QueueItems  $items  Each queue's items now.
     * @param  SettingsReader  $settings  How many days is too long.
     * @param  MembershipDays  $days  The day of a moment.
     */
    public function __construct(
        private QueueSettings $queues,
        private QueueItems $items,
        private SettingsReader $settings,
        private MembershipDays $days,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'queuesWaiting';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Queues waiting too long';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each queue with something that has waited too long, how many items have, and since when the oldest has waited, as the queues stand when the report is run.';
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
            new ReportNumber('Queue', 'Each queue with an item that has waited too long, in the order of the list of queues.'),
            new ReportNumber('Items', 'The items in the queue when the report is run whose reason has held longer than the setting\'s days, as near as the records say.'),
            new ReportNumber('Waiting since', 'The day the oldest of those items began to wait, in the organization\'s time zone.'),
        ];
    }

    /**
     * It takes none.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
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
            new ReportColumn('queue', 'Queue', ReportColumnType::Text),
            new ReportColumn('items', 'Items', ReportColumnType::Integer, totaled: true),
            new ReportColumn('waitingSince', 'Waiting since', ReportColumnType::Date),
        ];
    }

    /**
     * It shows the queues as they stand when it is run, and takes no day.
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
     * The permission that manages the queues, held for every record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::SystemQueueView];
    }

    /**
     * It names nobody.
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
     * A row for each queue with an item that has waited longer than the setting's days at the query's
     * moment, which is the moment the report is run.
     *
     * @param  ReportQuery  $query  The moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $since = $query->at->modify('-'.$this->settings->integer(ReportsSettings::QUEUE_WAIT_DAYS).' days');
        $rows = [];
        foreach ($this->queues->all() as $queue) {
            $count = 0;
            $oldest = null;
            foreach ($this->items->facts($queue) as $fact) {
                if ($fact->since < $since) {
                    $count++;
                    $oldest = $oldest === null ? $fact->since : min($oldest, $fact->since);
                }
            }
            if ($oldest !== null) {
                $rows[] = new ReportRowValues(null, ['queue' => $queue->declaration->name, 'items' => $count, 'waitingSince' => $this->days->dayOf($oldest)]);
            }
            if (count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }
}
