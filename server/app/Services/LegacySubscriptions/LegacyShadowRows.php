<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Enums\LegacySubscriptions\LegacyShadowRowType;
use App\Enums\WorkingTable;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Services\Audit\WorkingStore;
use App\Support\Memberships\Money;
use Psr\Clock\ClockInterface;

/**
 * What a subscription's reports would have done while the import source still bills its membership
 * (docs/design.md MIG-37, D154): the working table `legacy_shadow_rows`, and its one writer and reader. A
 * row writes nothing to the ledger and acts on nothing; it is there to be set beside the source before the
 * switch. One report, or one day a payment was expected, writes one row of each type, however often it is
 * taken.
 */
final readonly class LegacyShadowRows
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes and reads the table.
     * @param  ClockInterface  $clock  When a row is written.
     */
    public function __construct(private WorkingStore $store, private ClockInterface $clock) {}

    /**
     * Write a row, unless the same was written before.
     *
     * @param  LegacySubscription  $subscription  The subscription.
     * @param  LegacyShadowRowType  $type  What would have been done.
     * @param  string  $onDay  The day it would have taken effect, `Y-m-d`.
     * @param  ?Money  $amount  The amount it names; null for none.
     * @param  ?string  $reportId  The public id of the report it follows; null where none did, as for a payment that did not come.
     * @return bool Whether it was written now.
     */
    public function write(LegacySubscription $subscription, LegacyShadowRowType $type, string $onDay, ?Money $amount, ?string $reportId): bool
    {
        return $this->store->statement(
            WorkingTable::LegacyShadowRows,
            'INSERT INTO legacy_shadow_rows (legacy_subscription_id, legacy_subscription_report_uuid, type, amount, currency, on_day, written_at) '
                ."VALUES (?, ?, ?, ?, ?, ?::date, ?::timestamptz) ON CONFLICT (legacy_subscription_id, type, on_day, coalesce(legacy_subscription_report_uuid, '')) DO NOTHING",
            [$subscription->public_id, $reportId, $type->value, $amount?->amount, $amount?->currency, $onDay, $this->clock->now()->format(self::MOMENT_FORMAT)],
        ) === 1;
    }

    /**
     * The rows of a subscription, oldest first.
     *
     * @param  string  $subscriptionId  The subscription's public id.
     * @return list<array{type: LegacyShadowRowType, onDay: string, amount: ?Money, reportId: ?string}>
     */
    public function of(string $subscriptionId): array
    {
        $rows = [];
        foreach ($this->store->table(WorkingTable::LegacyShadowRows)->where('legacy_subscription_id', $subscriptionId)->orderBy('on_day')->orderBy('id')->get() as $row) {
            $amount = is_numeric($row->amount ?? null) && is_string($row->currency ?? null) ? new Money((int) $row->amount, $row->currency) : null;
            $rows[] = [
                'type' => LegacyShadowRowType::from((string) $row->type),
                'onDay' => (string) $row->on_day,
                'amount' => $amount,
                'reportId' => is_string($row->legacy_subscription_report_uuid ?? null) ? $row->legacy_subscription_report_uuid : null,
            ];
        }

        return $rows;
    }
}
