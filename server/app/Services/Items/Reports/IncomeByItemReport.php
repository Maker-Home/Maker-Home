<?php

declare(strict_types=1);

namespace App\Services\Items\Reports;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Items\Item;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\InvoiceLine;
use App\Services\Ledger\LedgerPeriods;
use App\Services\Reports\Money\MoneyReportWords;
use App\Support\Ledger\LedgerMovement;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * Income by item (docs/design.md SVC-7, REP-1, REP-4, D310): for each item and currency that money moved
 * for over a period, what was received, what was refunded and the net of the price of the item's lines
 * before tax, as the ledger read over the period gives them ({@see LedgerPeriods::movements()}), so it
 * counts exactly what income by type counts, on the day the money moved. A line is the item's where it
 * is for a holding of the item, or for the item itself where it was paid once. Taxes and credit are left
 * out, and so are the sales read in from a register (PAY-61), which are of no line and no item. Its rows
 * name nobody and yet tell what was paid for everything, so it is given only to a caller who lists every
 * payment ({@see WholeReport}).
 */
final readonly class IncomeByItemReport implements WholeReport
{
    /**
     * @param  LedgerPeriods  $periods  The ledger over a period.
     */
    public function __construct(private LedgerPeriods $periods) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'incomeByItem';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Income by item';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each item, what was received and refunded of its price before tax over a period, counted on the day the money moved. Taxes and credit are in income by type.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return ItemReportWords::incomeNumbers();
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
            new ReportColumn('item', 'Item', ReportColumnType::Text),
            new ReportColumn('received', 'Received', ReportColumnType::Money, totaled: true),
            new ReportColumn('refunded', 'Refunded', ReportColumnType::Money, totaled: true),
            new ReportColumn('net', 'Net', ReportColumnType::Money, totaled: true),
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
     * It sets the period before beside its own, as income by type does.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return true;
    }

    /**
     * The permission that lists the payments, as income by type's.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyPaymentView];
    }

    /**
     * Its rows name nobody.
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
     * A row names nobody; it tells money.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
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
     * What was received, refunded and the net of every item over the whole period, each currency apart.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $sums = ['received' => [], 'refunded' => [], 'net' => []];
        foreach ($this->byItem($query) as $group) {
            $sums['received'][$group['currency']] = ($sums['received'][$group['currency']] ?? 0) + $group['received'];
            $sums['refunded'][$group['currency']] = ($sums['refunded'][$group['currency']] ?? 0) + $group['refunded'];
            $sums['net'][$group['currency']] = ($sums['net'][$group['currency']] ?? 0) + $group['received'] - $group['refunded'];
        }

        return array_map(static fn (array $byCurrency): array => MoneyReportWords::totals($byCurrency), $sums);
    }

    /**
     * A row for each item and currency that money moved for, by the item's name, then the currency.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $rows = [];
        foreach ($this->byItem($query) as $group) {
            $rows[] = new ReportRowValues(null, [
                'item' => $group['name'],
                'received' => new Money($group['received'], $group['currency']),
                'refunded' => new Money($group['refunded'], $group['currency']),
                'net' => new Money($group['received'] - $group['refunded'], $group['currency']),
            ]);
            if (count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }

    /**
     * The price moved for each item and currency over the period, in the order of the rows: the ledger's
     * movements read once, and the items of their lines in three statements whatever their number (the
     * lines, the holdings, the items).
     *
     * @param  ReportQuery  $query  The period.
     * @return list<array{name: string, currency: string, received: int, refunded: int}>
     */
    private function byItem(ReportQuery $query): array
    {
        $prices = array_values(array_filter(
            $this->periods->movements($query->from, $query->to),
            static fn (LedgerMovement $movement): bool => ! $movement->isOutside() && ! $movement->isTax() && ! $movement->isCredit() && $movement->lineKey !== null,
        ));
        if ($prices === []) {
            return [];
        }
        $lineKeys = array_values(array_unique(array_map(static fn (LedgerMovement $movement): int => (int) $movement->lineKey, $prices)));
        /** @var array<int, string> $forRecords */
        $forRecords = InvoiceLine::query()->whereIn('id', $lineKeys)->pluck('for_record', 'id')->all();
        $recordIds = array_values(array_unique($forRecords));
        /** @var array<string, int> $holdingItems */
        $holdingItems = RecurringItem::query()->whereIn('public_id', $recordIds)->pluck('item_id', 'public_id')->all();
        $items = Item::query()->whereIn('public_id', $recordIds)->orWhereIn('id', array_values(array_unique($holdingItems)))->get();
        $byPublicId = [];
        $byKey = [];
        foreach ($items as $item) {
            $byPublicId[$item->public_id] = $item;
            $byKey[$item->id] = $item;
        }

        $groups = [];
        foreach ($prices as $movement) {
            $record = $forRecords[(int) $movement->lineKey] ?? null;
            $item = $record === null ? null : ($byPublicId[$record] ?? (isset($holdingItems[$record]) ? ($byKey[$holdingItems[$record]] ?? null) : null));
            if (! $item instanceof Item) {
                continue;
            }
            $key = $item->id."\0".$movement->currency;
            $groups[$key] ??= ['item' => $item->id, 'name' => $item->name, 'currency' => $movement->currency, 'received' => 0, 'refunded' => 0];
            $groups[$key]['received'] += $movement->received;
            $groups[$key]['refunded'] += $movement->givenBack;
        }
        usort($groups, static fn (array $one, array $other): int => [$one['name'], $one['item'], $one['currency']] <=> [$other['name'], $other['item'], $other['currency']]);

        return array_map(static fn (array $group): array => ['name' => $group['name'], 'currency' => $group['currency'], 'received' => $group['received'], 'refunded' => $group['refunded']], $groups);
    }
}
