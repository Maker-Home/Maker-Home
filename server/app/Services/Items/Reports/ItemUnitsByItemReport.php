<?php

declare(strict_types=1);

namespace App\Services\Items\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Items\Item;
use App\Models\Items\ItemUnit;
use App\Models\Items\ItemWaitlistEntry;
use App\Models\Items\RecurringItem;
use App\Models\Items\UnitRelease;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\Eloquent\Builder;

/**
 * The units of each extra item (docs/design.md SVC-7, SVC-10, REP-1 to REP-3): for each item that hands
 * out numbered units and had one on file on a day, how many it had, how many of them were occupied at that
 * day's end, how many were free and how many entries stood on its waitlist, totaled. A row is about an item and names nobody, so the report
 * holds no personal data; it needs the permission that reads the units and who has each.
 */
final readonly class ItemUnitsByItemReport implements ReportDefinition
{
    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'itemUnitsByItem';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Units by service';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each service with numbered units, how many units it had on a day, how many were occupied at the end of it, how many were free and how many were waiting for one.';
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
            new ReportNumber('Units', 'The units of the service on file by the end of the day and not deleted by then.'),
            new ReportNumber('Occupied', 'Those units taken by a holding on file by the end of the day, whose take was not undone and which no admin had confirmed found empty by then, whether or not the holding was paid for.'),
            new ReportNumber('Free', 'Units less occupied. Services are named as they are now.'),
            ItemReportWords::waitingNumber(),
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
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('item', 'Service', ReportColumnType::Text),
            new ReportColumn('units', 'Units', ReportColumnType::Integer, totaled: true),
            new ReportColumn('occupied', 'Occupied', ReportColumnType::Integer, totaled: true),
            new ReportColumn('free', 'Free', ReportColumnType::Integer, totaled: true),
            new ReportColumn('waiting', 'Waiting', ReportColumnType::Integer, totaled: true),
        ];
    }

    /**
     * It is run for a day.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Day;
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
     * The permission that reads the units and who has each.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersItemUnitView];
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
     * No row is about a person; the class is the one an item's holding tells, asked of none.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Account;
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
     * One row for each item with a unit on file and not deleted at the query's moment, by name, in four
     * statements whatever the number of items: the units, the occupied units, the waitlists and the items.
     *
     * @param  ReportQuery  $query  The day.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $at = $query->atText();
        $units = [];
        foreach (self::liveUnits($at)->groupBy('item_id')->selectRaw('item_id, count(*) as units')->toBase()->get() as $row) {
            $units[(int) $row->item_id] = (int) $row->units;
        }
        if ($units === []) {
            return [];
        }
        $occupied = [];
        foreach (RecurringItem::query()
            ->whereIn('item_id', array_keys($units))
            ->whereNotNull('item_unit_id')
            ->where('created_at', '<=', $at)
            ->where(static fn (Builder $running): Builder => $running->whereNull('undone_at')->orWhere('undone_at', '>', $at))
            ->whereNotIn('id', UnitRelease::query()->where('confirmed_at', '<=', $at)->select('recurring_item_id'))
            ->whereIn('item_unit_id', self::liveUnits($at)->select('id'))
            ->groupBy('item_id')->selectRaw('item_id, count(distinct item_unit_id) as occupied')->toBase()->get() as $row) {
            $occupied[(int) $row->item_id] = (int) $row->occupied;
        }
        $waiting = [];
        foreach (ItemWaitlistEntry::query()
            ->whereIn('item_id', array_keys($units))
            ->where('created_at', '<=', $at)
            ->where(static fn (Builder $standing): Builder => $standing->whereNull('ended_at')->orWhere('ended_at', '>', $at))
            ->groupBy('item_id')->selectRaw('item_id, count(*) as waiting')->toBase()->get() as $row) {
            $waiting[(int) $row->item_id] = (int) $row->waiting;
        }
        $rows = [];
        foreach (Item::query()->whereIn('id', array_keys($units))->where('numbered', true)->orderBy('name')->orderBy('id')->get() as $item) {
            $count = $units[$item->id];
            $taken = min($occupied[$item->id] ?? 0, $count);
            $rows[] = new ReportRowValues(null, ['item' => $item->name, 'units' => $count, 'occupied' => $taken, 'free' => $count - $taken, 'waiting' => $waiting[$item->id] ?? 0]);
            if (count($rows) > $limit) {
                return $rows;
            }
        }

        return $rows;
    }

    /**
     * The units on file at a moment and not deleted by then.
     *
     * @param  string  $at  The moment, as the database compares it.
     * @return Builder<ItemUnit>
     */
    private static function liveUnits(string $at): Builder
    {
        return ItemUnit::query()->where('created_at', '<=', $at)->where(static fn (Builder $live): Builder => $live->whereNull('retired_at')->orWhere('retired_at', '>', $at));
    }
}
