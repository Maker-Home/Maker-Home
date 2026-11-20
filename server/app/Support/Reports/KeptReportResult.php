<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Enums\Catalogue\Permission;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * What a run found, as kept (docs/design.md REP-7, REP-9): every row its definition gave, up to the most
 * a run keeps, whether there were more, the rows of the period before where they were asked for, and the
 * totals of its money columns as its definition gave them, each currency apart, for the run and for the
 * period before. It is written to the run's row as JSON and read back the same way. A row that asks a
 * permission keeps it; a row kept with none, as every row kept before rows could ask one, asks none.
 */
final readonly class KeptReportResult
{
    /**
     * @param  list<ReportRowValues>  $rows  The rows, in order.
     * @param  bool  $truncated  Whether the definition found more than the run keeps.
     * @param  ?list<ReportRowValues>  $previous  The rows of the period before; null where not asked.
     * @param  array<string, list<Money>>  $moneyTotals  Each totaled money column's total in each
     *                                                   currency, by the column's key.
     * @param  ?array<string, list<Money>>  $previousMoneyTotals  The same of the period before; null
     *                                                            where not asked.
     */
    public function __construct(
        public array $rows,
        public bool $truncated,
        public ?array $previous = null,
        public array $moneyTotals = [],
        public ?array $previousMoneyTotals = null,
    ) {}

    /**
     * The result as the JSON value its row keeps.
     *
     * @return array{rows: list<array{p: ?string, c: array<string, string|int|bool|array{a: int, c: string}|null>, s?: string}>, truncated: bool, previous: ?list<array{p: ?string, c: array<string, string|int|bool|array{a: int, c: string}|null>, s?: string}>, money: array<string, list<array{a: int, c: string}>>, previousMoney: ?array<string, list<array{a: int, c: string}>>}
     */
    public function toStored(): array
    {
        return [
            'rows' => self::rowsToStored($this->rows),
            'truncated' => $this->truncated,
            'previous' => $this->previous === null ? null : self::rowsToStored($this->previous),
            'money' => self::totalsToStored($this->moneyTotals),
            'previousMoney' => $this->previousMoneyTotals === null ? null : self::totalsToStored($this->previousMoneyTotals),
        ];
    }

    /**
     * The result its row kept.
     *
     * @param  array<array-key, mixed>  $stored  The decoded JSON.
     *
     * @throws \UnexpectedValueException When it is not what {@see toStored()} writes.
     */
    public static function fromStored(array $stored): self
    {
        $rows = $stored['rows'] ?? null;
        $previous = $stored['previous'] ?? null;
        $money = $stored['money'] ?? [];
        $previousMoney = $stored['previousMoney'] ?? null;
        if (! is_array($rows) || ($previous !== null && ! is_array($previous)) || ! is_array($money) || ($previousMoney !== null && ! is_array($previousMoney))) {
            throw new \UnexpectedValueException('A kept report result holds no rows.');
        }

        return new self(
            self::rowsFromStored($rows),
            ($stored['truncated'] ?? false) === true,
            $previous === null ? null : self::rowsFromStored($previous),
            self::totalsFromStored($money),
            $previousMoney === null ? null : self::totalsFromStored($previousMoney),
        );
    }

    /**
     * Rows as kept, each with the permission it asks where it asks one.
     *
     * @param  list<ReportRowValues>  $rows  The rows.
     * @return list<array{p: ?string, c: array<string, string|int|bool|array{a: int, c: string}|null>, s?: string}>
     */
    private static function rowsToStored(array $rows): array
    {
        return array_map(static fn (ReportRowValues $row): array => [
            'p' => $row->personId?->value,
            'c' => array_map(static fn (string|int|bool|Money|null $value): string|int|bool|array|null => $value instanceof Money ? self::moneyToStored($value) : $value, $row->cells),
            ...($row->shownWith === null ? [] : ['s' => $row->shownWith->value]),
        ], $rows);
    }

    /**
     * Rows from what was kept.
     *
     * @param  array<array-key, mixed>  $stored  The kept rows.
     * @return list<ReportRowValues>
     *
     * @throws \UnexpectedValueException For a row that is not as kept.
     */
    private static function rowsFromStored(array $stored): array
    {
        $rows = [];
        foreach ($stored as $row) {
            if (! is_array($row) || ! is_array($row['c'] ?? null)) {
                throw new \UnexpectedValueException('A kept report row holds no cells.');
            }
            $person = $row['p'] ?? null;
            $cells = [];
            foreach ($row['c'] as $key => $value) {
                $cells[(string) $key] = match (true) {
                    is_string($value), is_int($value), is_bool($value) => $value,
                    is_array($value) => self::moneyFromStored($value),
                    default => null,
                };
            }
            $personId = is_string($person) ? PublicId::fromText($person) : null;
            if ($personId instanceof Refusal) {
                throw new \UnexpectedValueException('A kept report row names a person by no id this system gives.');
            }
            $shownWith = $row['s'] ?? null;
            $permission = is_string($shownWith) ? Permission::tryFrom($shownWith) : null;
            if ($shownWith !== null && $permission === null) {
                throw new \UnexpectedValueException('A kept report row asks a permission this system does not have.');
            }
            $rows[] = new ReportRowValues($personId, $cells, shownWith: $permission);
        }

        return $rows;
    }

    /**
     * Money totals as kept.
     *
     * @param  array<string, list<Money>>  $totals  By column.
     * @return array<string, list<array{a: int, c: string}>>
     */
    private static function totalsToStored(array $totals): array
    {
        return array_map(static fn (array $amounts): array => array_map(self::moneyToStored(...), $amounts), $totals);
    }

    /**
     * Money totals from what was kept.
     *
     * @param  array<array-key, mixed>  $stored  By column.
     * @return array<string, list<Money>>
     *
     * @throws \UnexpectedValueException For a total that is not as kept.
     */
    private static function totalsFromStored(array $stored): array
    {
        $totals = [];
        foreach ($stored as $column => $amounts) {
            if (! is_array($amounts)) {
                throw new \UnexpectedValueException('A kept report total holds no amounts.');
            }
            $totals[(string) $column] = array_values(array_map(static fn (mixed $amount): Money => is_array($amount) ? self::moneyFromStored($amount) : throw new \UnexpectedValueException('A kept amount is not an amount.'), $amounts));
        }

        return $totals;
    }

    /**
     * An amount as kept.
     *
     * @param  Money  $money  The amount.
     * @return array{a: int, c: string}
     */
    private static function moneyToStored(Money $money): array
    {
        return ['a' => $money->amount, 'c' => $money->currency];
    }

    /**
     * An amount from what was kept.
     *
     * @param  array<array-key, mixed>  $stored  The kept amount.
     *
     * @throws \UnexpectedValueException For one that is not as kept.
     */
    private static function moneyFromStored(array $stored): Money
    {
        $amount = $stored['a'] ?? null;
        $currency = $stored['c'] ?? null;
        if (! is_int($amount) || ! is_string($currency)) {
            throw new \UnexpectedValueException('A kept amount holds no amount and currency.');
        }

        return new Money($amount, $currency);
    }
}
