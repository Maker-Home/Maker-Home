<?php

declare(strict_types=1);

namespace App\Services\ShadowBilling;

use App\Contracts\Reports\ReportDefinition;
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
use App\Support\ShadowBilling\ComparedCharge;

/**
 * Shadow billing by day, declared as a report (docs/design.md MIG-15, REP-3): for each day of a period,
 * how many terms fell due here for what the import source bills and what they would have come to, and
 * how many renewal invoices the source raised and what they came to, as the comparison pairs them
 * ({@see ShadowComparison}). It needs the permission to read shadow billing, and its rows name nobody.
 */
final readonly class ShadowBillingReport implements ReportDefinition
{
    /**
     * @param  ShadowComparison  $comparison  The comparison.
     */
    public function __construct(private ShadowComparison $comparison) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'shadowBilling';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Shadow billing';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each day, what this system would have charged for the memberships the import source bills, beside what the source charged.';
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
            new ReportNumber('Expected', 'A term of a membership the import source bills that fell due on the day, priced as this system would have charged it, tax included. Nothing was charged for it here.'),
            new ReportNumber('Charged', 'A renewal invoice the import source raised on the day, as an import brought it, tax included, counted where it is set beside a term expected or where nothing here expected it.'),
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
            new ReportColumn('day', 'Day', ReportColumnType::Date),
            new ReportColumn('expectedCount', 'Expected', ReportColumnType::Integer, totaled: true),
            new ReportColumn('expectedTotal', 'Expected total', ReportColumnType::Money, totaled: true),
            new ReportColumn('chargedCount', 'Charged', ReportColumnType::Integer, totaled: true),
            new ReportColumn('chargedTotal', 'Charged total', ReportColumnType::Money, totaled: true),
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
     * The permission to read shadow billing.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyBillerSwitchView];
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
     * A row names nobody, so it tells nothing of a person.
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
     * What was expected and what was charged over the period, each currency apart.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $expected = [];
        $charged = [];
        foreach ($this->comparison->compare() as $charge) {
            if ($charge->expected !== null && self::within($query, $charge->expected->onDay)) {
                $expected[$charge->expected->total->currency] = ($expected[$charge->expected->total->currency] ?? 0) + $charge->expected->total->amount;
            }
            if ($charge->charged !== null && self::within($query, $charge->charged->raisedOn)) {
                $charged[$charge->charged->total->currency] = ($charged[$charge->charged->total->currency] ?? 0) + $charge->charged->total->amount;
            }
        }

        return ['expectedTotal' => self::amounts($expected), 'chargedTotal' => self::amounts($charged)];
    }

    /**
     * A row for each day of the period with something expected or charged, and each currency, in order.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        /** @var array<string, array{day: string, currency: string, expectedCount: int, expectedTotal: int, chargedCount: int, chargedTotal: int}> $days */
        $days = [];
        $add = static function (string $day, Money $total, string $count, string $sum) use (&$days): void {
            $key = $day.' '.$total->currency;
            $days[$key] ??= ['day' => $day, 'currency' => $total->currency, 'expectedCount' => 0, 'expectedTotal' => 0, 'chargedCount' => 0, 'chargedTotal' => 0];
            $days[$key][$count]++;
            $days[$key][$sum] += $total->amount;
        };
        foreach ($this->comparison->compare() as $charge) {
            self::tally($query, $charge, $add);
        }
        ksort($days);
        $rows = [];
        foreach ($days as $day) {
            $rows[] = new ReportRowValues(null, [
                'day' => $day['day'],
                'expectedCount' => $day['expectedCount'],
                'expectedTotal' => new Money($day['expectedTotal'], $day['currency']),
                'chargedCount' => $day['chargedCount'],
                'chargedTotal' => new Money($day['chargedTotal'], $day['currency']),
            ]);
            if (count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }

    /**
     * Count a row of the comparison under the day each side of it falls on, within the period.
     *
     * @param  ReportQuery  $query  The period.
     * @param  ComparedCharge  $charge  The row.
     * @param  \Closure(string, Money, string, string): void  $add  Counts one side under its day.
     */
    private static function tally(ReportQuery $query, ComparedCharge $charge, \Closure $add): void
    {
        if ($charge->expected !== null && self::within($query, $charge->expected->onDay)) {
            $add($charge->expected->onDay, $charge->expected->total, 'expectedCount', 'expectedTotal');
        }
        if ($charge->charged !== null && self::within($query, $charge->charged->raisedOn)) {
            $add($charge->charged->raisedOn, $charge->charged->total, 'chargedCount', 'chargedTotal');
        }
    }

    /**
     * Whether a day is in the period.
     *
     * @param  ReportQuery  $query  The period.
     * @param  string  $day  The day, `Y-m-d`.
     */
    private static function within(ReportQuery $query, string $day): bool
    {
        return $day >= $query->from && $day <= $query->to;
    }

    /**
     * Amounts by currency, as money, in the order of their currencies.
     *
     * @param  array<string, int>  $byCurrency  The amounts.
     * @return list<Money>
     */
    private static function amounts(array $byCurrency): array
    {
        ksort($byCurrency);
        $amounts = [];
        foreach ($byCurrency as $currency => $amount) {
            $amounts[] = new Money($amount, (string) $currency);
        }

        return $amounts;
    }
}
