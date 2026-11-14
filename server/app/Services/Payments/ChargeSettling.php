<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\SettingsReader;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsRemovalState;
use App\Jobs\Payments\CarryOutCharge;
use App\Jobs\Payments\CarryOutHandOver;
use App\Jobs\Payments\CarryOutMethodRemoval;
use App\Jobs\Payments\SettlePendingCharges;
use App\Models\Payments\Charge;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use App\Support\Integrations\InstalledProvider;
use App\Support\Payments\PaymentsQueue;
use App\Support\Payments\PaymentsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * What waits on a payment company, handed back to the worker (docs/design.md PAY-16): the work of
 * {@see SettlePendingCharges}. A charge that is pending is pushed each run; one sent, or ordered, longer
 * ago than the setting is pushed too, as is a removal not done and a hand-over not read in that time. One
 * still within the setting is left alone, so a worker waiting on its provider is never overtaken. It
 * decides nothing: the worker reads each at its provider under its lock, and a job pushed twice is worked
 * once.
 */
final readonly class ChargeSettling
{
    /** The most of each kind one run pushes, so a run stays short; the rest are pushed by the next. */
    private const int MOST_EACH_RUN = 500;

    /**
     * @param  SettingsReader  $settings  How long a sent charge is left alone.
     * @param  ClockInterface  $clock  The time now.
     * @param  Dispatcher  $jobs  Pushes the worker's jobs.
     * @param  PaymentsQueue  $queue  The queue they go on.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private SettingsReader $settings,
        private ClockInterface $clock,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private LoggerInterface $log,
    ) {}

    /**
     * How many charges a provider has that are not yet settled, for whether it may be switched off.
     *
     * @param  InstalledProvider  $provider  The provider.
     */
    public function chargesWaitingAt(InstalledProvider $provider): int
    {
        return $provider->recordId === null ? 0 : Charge::query()->where('provider_id', $provider->recordId)
            ->whereIn('state', [PaymentsChargeState::Ordered->value, PaymentsChargeState::Sending->value, PaymentsChargeState::Pending->value])->count();
    }

    /**
     * Push the worker's job for everything that waits.
     *
     * @return int How many jobs were pushed.
     */
    public function pushWaiting(): int
    {
        $before = CarbonImmutable::instance($this->clock->now())->subSeconds($this->settings->integer(PaymentsSettings::SETTLE_SENDING_AFTER_SECONDS))->format('Y-m-d H:i:s.uP');
        $charges = Charge::query()
            ->where(static function (Builder $query) use ($before): void {
                $query->where('state', PaymentsChargeState::Pending->value)
                    ->orWhere(static fn (Builder $sent): Builder => $sent->where('state', PaymentsChargeState::Sending->value)->where('sent_at', '<', $before))
                    ->orWhere(static fn (Builder $ordered): Builder => $ordered->where('state', PaymentsChargeState::Ordered->value)->where('ordered_at', '<', $before));
            })
            ->orderBy('id')->limit(self::MOST_EACH_RUN)->pluck('public_id')->all();
        foreach ($charges as $chargeId) {
            $this->jobs->dispatch((new CarryOutCharge((string) $chargeId))->onQueue($this->queue->name));
        }
        $removals = MethodRemoval::query()->where('state', '!=', PaymentsRemovalState::Done->value)
            ->where(static fn (Builder $query): Builder => $query->where('sent_at', '<', $before)->orWhere(static fn (Builder $never): Builder => $never->whereNull('sent_at')->where('ordered_at', '<', $before)))
            ->orderBy('id')->limit(self::MOST_EACH_RUN)->pluck('public_id')->all();
        foreach ($removals as $removalId) {
            $this->jobs->dispatch((new CarryOutMethodRemoval((string) $removalId))->onQueue($this->queue->name));
        }
        $handOvers = PaymentMethod::query()->whereNotNull('handed_over_from_id')->whereNull('saved_at')->whereNull('ended_at')->where('created_at', '<', $before)
            ->orderBy('id')->limit(self::MOST_EACH_RUN)->pluck('public_id')->all();
        foreach ($handOvers as $methodId) {
            $this->jobs->dispatch((new CarryOutHandOver((string) $methodId))->onQueue($this->queue->name));
        }
        $pushed = count($charges) + count($removals) + count($handOvers);
        $this->log->info('Payment work waiting on providers pushed again', ['charges' => count($charges), 'removals' => count($removals), 'handOvers' => count($handOvers)]);

        return $pushed;
    }
}
