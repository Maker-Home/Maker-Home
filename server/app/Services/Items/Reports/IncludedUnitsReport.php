<?php

declare(strict_types=1);

namespace App\Services\Items\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Items\IncludedUnitType;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Certifications\Certification;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Items\UnitRelease;
use App\Models\Memberships\Plan;
use App\Models\Permissions\Role;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\Eloquent\Builder;

/**
 * The units included by plan, role and certification (docs/design.md SVC-11, REP-1, REP-2, REP-4): for a
 * day, one row for each row of an item's included units, offered now and there by the day or held under on
 * the day, with how many units it gives and how many holdings had a term under it covering the day and
 * their unit not yet found empty, totaled. A row is about
 * an item and names nobody, so the report holds no personal data; it needs the permission under which an
 * item's included units are shown, so it shows nothing of a row the item's own answer would not.
 */
final readonly class IncludedUnitsReport implements ReportDefinition
{
    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'includedUnits';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Included units';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each item, the units a plan, a role or a certification includes without charge, and how many holdings were held under each on a day.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return ItemReportWords::includedUnitNumbers();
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
            new ReportColumn('item', 'Item', ReportColumnType::Text),
            new ReportColumn('type', 'Type', ReportColumnType::Text),
            new ReportColumn('includedWith', 'Included with', ReportColumnType::Text),
            new ReportColumn('units', 'Units', ReportColumnType::Integer),
            new ReportColumn('held', 'Held', ReportColumnType::Integer, totaled: true),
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
     * The permission under which an item's included units are shown.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersItemEdit];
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
     * One row for each row of included units offered now and there by the day's end, or held under on the
     * day, a holding counted until its unit is found empty as the one decider counts it, by
     * item name, then plan, role and certification, then name, in at most five statements whatever the
     * number of rows: the holdings counted by row, the rows with their item, and the names of the plans,
     * the roles and the certifications they name, each once.
     *
     * @param  ReportQuery  $query  The day.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $at = $query->atText();
        $day = $query->to;
        $held = [];
        foreach (RecurringItemPeriod::query()
            ->whereNotNull('item_included_unit_id')
            ->where('starts_on', '<=', $day)->where('ends_on', '>=', $day)
            ->where('created_at', '<=', $at)
            ->whereIn('recurring_item_id', RecurringItem::query()->where('created_at', '<=', $at)
                ->where(static fn (Builder $running): Builder => $running->whereNull('undone_at')->orWhere('undone_at', '>', $at))
                ->whereNotIn('id', UnitRelease::query()->where('created_at', '<=', $at)->select('recurring_item_id'))
                ->select('id'))
            ->groupBy('item_included_unit_id')->selectRaw('item_included_unit_id, count(distinct recurring_item_id) as held')->toBase()->get() as $row) {
            $held[(int) $row->item_included_unit_id] = (int) $row->held;
        }
        /** @var list<ItemIncludedUnit> $included */
        $included = array_values(ItemIncludedUnit::query()
            ->join('items', 'items.id', '=', 'item_included_units.item_id')
            ->where(static fn (Builder $listed): Builder => $listed
                ->where(static fn (Builder $offered): Builder => $offered->where('item_included_units.offered', true)->where('item_included_units.created_at', '<=', $at))
                ->orWhereIn('item_included_units.id', array_keys($held)))
            ->orderBy('items.name')->orderBy('items.id')
            ->get(['item_included_units.*', 'items.name as item_name'])->all());
        $names = $this->namesOf($included);
        $rows = [];
        foreach ($included as $place => $row) {
            $type = $row->type();
            $rows[] = ['place' => $place, 'type' => $type, 'name' => $names[$type->value][$row->recordKey()] ?? '', 'row' => $row];
        }
        $rank = array_flip(array_map(static fn (IncludedUnitType $type): string => $type->value, IncludedUnitType::cases()));
        // The rows come by item; within an item, by type in the order of its cases, then by name.
        usort($rows, static fn (array $one, array $other): int => [(string) $one['row']->getAttribute('item_name'), $one['row']->item_id, $rank[$one['type']->value], $one['name'], $one['row']->id]
            <=> [(string) $other['row']->getAttribute('item_name'), $other['row']->item_id, $rank[$other['type']->value], $other['name'], $other['row']->id]);
        $answer = [];
        foreach (array_slice($rows, 0, $limit + 1) as $listed) {
            $row = $listed['row'];
            $answer[] = new ReportRowValues(null, [
                'item' => (string) $row->getAttribute('item_name'),
                'type' => self::typeWord($listed['type']),
                'includedWith' => $listed['name'],
                'units' => $row->units,
                'held' => $held[$row->id] ?? 0,
            ]);
        }

        return $answer;
    }

    /**
     * The names of the plans, the roles and the certifications some rows name, as they are now, each type
     * read once.
     *
     * @param  list<ItemIncludedUnit>  $rows  The rows.
     * @return array<string, array<int, string>> By type, then by row key.
     */
    private function namesOf(array $rows): array
    {
        $keys = [];
        foreach ($rows as $row) {
            $keys[$row->type()->value][] = $row->recordKey();
        }
        $names = [];
        foreach ($keys as $type => $ofType) {
            $query = match (IncludedUnitType::from($type)) {
                IncludedUnitType::Plan => Plan::query(),
                IncludedUnitType::Role => Role::query(),
                IncludedUnitType::Certification => Certification::query(),
            };
            foreach ($query->whereKey(array_values(array_unique($ofType)))->toBase()->get(['id', 'name']) as $record) {
                $names[$type][(int) $record->id] = (string) $record->name;
            }
        }

        return $names;
    }

    /**
     * The word a person reads for a type of row.
     *
     * @param  IncludedUnitType  $type  The type.
     */
    private static function typeWord(IncludedUnitType $type): string
    {
        return match ($type) {
            IncludedUnitType::Plan => 'Plan',
            IncludedUnitType::Role => 'Role',
            IncludedUnitType::Certification => 'Certification',
        };
    }
}
