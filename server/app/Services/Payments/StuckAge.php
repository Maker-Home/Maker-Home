<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\SettingsReader;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Support\Payments\PaymentsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;

/**
 * Whether a charge or a refund is stuck (docs/design.md PAY-10, PAY-16, R637), the one decider of it: sent
 * or pending at its payment company, and first sent longer ago than the setting
 * `paymentsChargeStuckAfterSeconds`, so an admin is alerted and may settle it by hand. Sending it again
 * never makes it younger. A charge's age is counted from its first send, else its last, else its order;
 * a refund's from its first send, else its last, else its confirmation, else its order. Nothing is stored:
 * it is worked out when it is asked, of one record or as a filter of a list.
 */
final readonly class StuckAge
{
    /** A charge's moment its age is counted from, in SQL. */
    private const string CHARGE_SINCE_SQL = 'coalesce(first_sent_at, sent_at, ordered_at)';

    /** A refund's moment its age is counted from, in SQL. */
    private const string REFUND_SINCE_SQL = 'coalesce(first_sent_at, sent_at, confirmed_at, ordered_at)';

    /**
     * @param  SettingsReader  $settings  The age past which a charge or a refund is stuck.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(private SettingsReader $settings, private ClockInterface $clock) {}

    /**
     * Whether a charge is stuck.
     *
     * @param  Charge  $charge  The charge.
     */
    public function charge(Charge $charge): bool
    {
        if ($charge->state !== PaymentsChargeState::Sending && $charge->state !== PaymentsChargeState::Pending) {
            return false;
        }

        return ($charge->first_sent_at ?? $charge->sent_at ?? $charge->ordered_at) < $this->counted();
    }

    /**
     * Whether a refund is stuck.
     *
     * @param  RefundOrder  $order  The order.
     */
    public function refund(RefundOrder $order): bool
    {
        if ($order->state !== PaymentReportsRefundState::Sending && $order->state !== PaymentReportsRefundState::Pending) {
            return false;
        }

        return ($order->first_sent_at ?? $order->sent_at ?? $order->confirmed_at ?? $order->ordered_at) < $this->counted();
    }

    /**
     * Keep to the charges that are stuck, or to those that are not.
     *
     * @param  Builder<Charge>  $charges  The charges.
     * @param  bool  $stuck  Whether to keep those stuck; false keeps the others.
     * @return Builder<Charge>
     */
    public function charges(Builder $charges, bool $stuck): Builder
    {
        return $this->kept($charges, [PaymentsChargeState::Sending->value, PaymentsChargeState::Pending->value], self::CHARGE_SINCE_SQL, $stuck);
    }

    /**
     * Keep to the refunds that are stuck, or to those that are not.
     *
     * @param  Builder<RefundOrder>  $orders  The orders.
     * @param  bool  $stuck  Whether to keep those stuck; false keeps the others.
     * @return Builder<RefundOrder>
     */
    public function refunds(Builder $orders, bool $stuck): Builder
    {
        return $this->kept($orders, [PaymentReportsRefundState::Sending->value, PaymentReportsRefundState::Pending->value], self::REFUND_SINCE_SQL, $stuck);
    }

    /**
     * Keep to the records in a sent or pending state whose age is past the setting, or to the others.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query  The records.
     * @param  list<string>  $waiting  The states of one sent or pending.
     * @param  literal-string  $sinceSql  The moment its age is counted from, in SQL.
     * @param  bool  $stuck  Whether to keep those stuck; false keeps the others.
     * @return Builder<TModel>
     */
    private function kept(Builder $query, array $waiting, string $sinceSql, bool $stuck): Builder
    {
        // To the microsecond, as the moments are kept and as one record is judged.
        $counted = $this->counted()->format('Y-m-d H:i:s.uP');
        $condition = static function (Builder $query) use ($waiting, $sinceSql, $counted): void {
            $query->whereIn('state', $waiting)->whereRaw($sinceSql.' < ?', [$counted]);
        };

        return $stuck ? $query->where($condition) : $query->whereNot($condition);
    }

    /**
     * The moment before which a record sent or pending is stuck: now, less the setting's age.
     */
    private function counted(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->subSeconds($this->settings->integer(PaymentsSettings::STUCK_AFTER_SECONDS));
    }
}
