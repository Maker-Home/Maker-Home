<?php

declare(strict_types=1);

namespace App\Services\AccessCards\Reports;

use App\Contracts\Reports\WholeReport;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * How much the access card is still used, over a period (docs/design.md ACC-22, ACC-13, REP-4): for each
 * tool or area with an allowed entry in it, by the place the access record keeps for each check, the
 * entries by access card, all entries, and the card's share of them. The totals of the two counts head
 * it. Only an allowed check is an entry, and an entry made where the hardware was at no tool or area is
 * not counted. A row is about a place and names nobody, so it holds no personal data; it is read from the
 * access record alone, in one statement through the record's index on the moment of each check, and
 * stores nothing.
 *
 * A steward may hold the record's permission for their own areas alone; a row of another area would tell
 * them what their permission does not, so the report is run only by a caller who holds it for every
 * record ({@see WholeReport}).
 */
final readonly class AccessCardUseReport implements WholeReport
{
    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The statement of the rows. Its bindings, in order: the card's type, the period's first moment and
     * its last, then the most rows.
     */
    private const string ROWS = <<<'SQL'
        SELECT coalesce(tools.name, areas.name) AS name, counted.card_entries, counted.entries
        FROM (
            SELECT tool_id, area_id,
                count(*) FILTER (WHERE credential_type = ?) AS card_entries,
                count(*) AS entries
            FROM access_records
            WHERE allowed AND action = 'start' AND checked_at >= ? AND checked_at <= ? AND (tool_id IS NOT NULL OR area_id IS NOT NULL)
            GROUP BY tool_id, area_id
        ) counted
        LEFT JOIN tools ON tools.id = counted.tool_id
        LEFT JOIN areas ON areas.id = counted.area_id
        ORDER BY coalesce(tools.name, areas.name), counted.tool_id NULLS LAST, counted.area_id
        LIMIT ?
        SQL;

    /**
     * @param  MembershipDays  $days  Where the period starts.
     * @param  ConnectionResolverInterface  $connections  Reads the rows. Its default connection is asked at each call.
     */
    public function __construct(
        private MembershipDays $days,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'accessCardUse';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Access card use';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each tool and area, how many entries in the period used an access card, out of all entries there.';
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
            new ReportNumber('Place', 'The tool or area the reader was located at when it asked, named as it is now. A place with no entry in the period has no row.'),
            new ReportNumber('Entries by access card', 'The checks there in the period that were allowed and were made with an access card.'),
            new ReportNumber('Entries', 'The checks there in the period that were allowed, with any credential. A refused check is not an entry, and a check made where the reader was at no tool or area is not counted.'),
            new ReportNumber('Card share (%)', 'Entries by access card as a share of all entries there, in percent, rounded to the nearest whole number.'),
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
     * Its columns: the two counts are totaled, and their totals head it.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('place', 'Place', ReportColumnType::Text),
            new ReportColumn('cardEntries', 'Entries by access card', ReportColumnType::Integer, totaled: true),
            new ReportColumn('entries', 'Entries', ReportColumnType::Integer, totaled: true),
            new ReportColumn('cardShare', 'Card share (%)', ReportColumnType::Integer),
        ];
    }

    /**
     * It is run over a period.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Period;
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
     * The permission that reads the access record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessAccessRecordView];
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
     * A past day tells nothing of a person.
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
     * One row for each tool or area with an allowed entry in the period, by name.
     *
     * @param  ReportQuery  $query  The days and the moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $from = $this->days->startOf($query->from)->format(self::MOMENT_FORMAT);
        $rows = [];
        foreach ($this->connections->connection()->select(self::ROWS, [AccessCredentialType::AccessCard->value, $from, $query->atText(), $limit + 1]) as $row) {
            /** @var object{name: string, card_entries: int|string, entries: int|string} $row */
            $card = (int) $row->card_entries;
            $entries = (int) $row->entries;
            $rows[] = new ReportRowValues(null, [
                'place' => $row->name,
                'cardEntries' => $card,
                'entries' => $entries,
                'cardShare' => (int) round(100 * $card / $entries),
            ]);
        }

        return $rows;
    }
}
