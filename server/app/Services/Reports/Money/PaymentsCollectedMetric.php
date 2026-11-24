<?php

declare(strict_types=1);

namespace App\Services\Reports\Money;

use App\Contracts\Metrics\MetricSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Metrics\MetricUnit;
use App\Services\Ledger\LedgerPeriods;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Metrics\MetricDefinition;
use App\Support\Metrics\MetricValue;

/**
 * The money collected this month (docs/design.md REP-1, REP-4, QUE-1, PAY-41, D310, P6): what was received
 * over the calendar month of today, in the organization's days, less what was refunded and what credit was
 * paid out over it, each counted on the day the money moved, as the ledger read over a period sums them
 * ({@see LedgerPeriods::totalsByMonth()}): the ledger's payments alone. Income by type gives the same net
 * for the same days over the ledger's accounts, and counts the sales read in from a register beside them. Only
 * money of the organization's currency counts, and no two currencies are added. The month before is read
 * in the same statements, for the value before. It is asked with `money.payment.list`, as the money
 * reports are.
 */
final readonly class PaymentsCollectedMetric implements MetricSource
{
    /** Its key. */
    public const string KEY = 'paymentsCollected';

    /** The statements of the ledger's sums: payments, refunds and payouts. */
    private const int TOTALS_STATEMENTS = 3;

    /** The statements of reading the settings, the currency and the time zone among them, once a process. */
    private const int SETTINGS_STATEMENTS = 2;

    /**
     * @param  LedgerPeriods  $periods  The ledger over a period.
     * @param  LedgerReader  $reader  The organization's currency.
     * @param  MembershipDays  $days  The organization's days.
     */
    public function __construct(
        private LedgerPeriods $periods,
        private LedgerReader $reader,
        private MembershipDays $days,
    ) {}

    /**
     * Its one metric.
     *
     * @return list<MetricDefinition>
     */
    #[\Override]
    public function metrics(): array
    {
        return [
            new MetricDefinition(self::KEY, 'Payments collected', 'Money received this calendar month, less what was refunded and what credit was paid out this month, in the organization\'s currency, each counted on the day the money moved.', MetricUnit::Money, Permission::MoneyPaymentView),
        ];
    }

    /**
     * The ledger's three sums, and reading the currency.
     */
    #[\Override]
    public function statements(): int
    {
        return self::TOTALS_STATEMENTS + self::SETTINGS_STATEMENTS;
    }

    /**
     * Work out this month's net and the month before's.
     *
     * @param  list<string>  $keys  The keys asked for.
     * @param  \DateTimeImmutable  $now  The moment.
     * @return list<MetricValue>
     */
    #[\Override]
    public function read(array $keys, \DateTimeImmutable $now): array
    {
        if (! in_array(self::KEY, $keys, true)) {
            return [];
        }
        $today = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->days->dayOf($now), new \DateTimeZone('UTC'));
        if ($today === false) {
            throw new \LogicException('Today is not a day.');
        }
        $first = $today->modify('first day of this month');
        $before = $first->modify('first day of previous month');
        $totals = $this->periods->totalsByMonth($before->format('Y-m-d'), $first->format('Y-m-t'));
        $currency = $this->reader->currency();
        $net = static function (\DateTimeImmutable $month) use ($totals, $currency): int {
            $moved = $totals[$month->format('Y-m')][$currency] ?? null;

            return $moved === null ? 0 : $moved['received'] - $moved['refunded'] - $moved['paidOut'];
        };

        return [new MetricValue(self::KEY, $net($first), $currency, null, $net($before), $first->format('Y-m-d'), $first->format('Y-m-t'))];
    }
}
