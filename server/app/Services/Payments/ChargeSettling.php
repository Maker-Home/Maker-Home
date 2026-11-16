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
use App\Jobs\Payments\TellChargeFollowUp;
use App\Models\Payments\Charge;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use App\Support\Integrations\InstalledPlugin;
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
 * still within the setting is left alone, so a worker waiting on its plugin is never overtaken. Each type
 * and each state is read by a query of its own and walked whole, in chunks, so what stays stuck never
 * crowds out what is behind it. A charge stuck past the setting's age ({@see ChargeWorker::isStuck()}) is
 * reported at error on each run, naming it, so an admin is alerted and settles it by hand, and so is a
 * settled charge that a later report of its payment company contradicts. A charge settled longer ago than
 * {@see FOLLOW_UP_AFTER_SECONDS} whose follow-up is not recorded as told is pushed to be told again
 * ({@see TellChargeFollowUp}), which does so once under its lock. It decides
 * nothing: the worker reads each at its payment company under its lock, and a job pushed twice is worked
 * once.
 */
final readonly class ChargeSettling
{
    /** How many rows each chunk of a walk reads. */
    private const int CHUNK = 500;

    /** How long after a charge is settled its follow-up, not yet told, is pushed to be told again, in seconds. */
    public const int FOLLOW_UP_AFTER_SECONDS = 600;

    /**
     * @param  SettingsReader  $settings  How long a sent charge is left alone.
     * @param  ClockInterface  $clock  The time now.
     * @param  Dispatcher  $jobs  Pushes the worker's jobs.
     * @param  PaymentsQueue  $queue  The queue they go on.
     * @param  ChargeWorker  $worker  Whether a charge is stuck.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private SettingsReader $settings,
        private ClockInterface $clock,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private ChargeWorker $worker,
        private LoggerInterface $log,
    ) {}

    /**
     * How many charges a plugin has that are not yet settled, for whether it may be switched off.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function chargesWaitingAt(InstalledPlugin $plugin): int
    {
        return $plugin->recordId === null ? 0 : Charge::query()->where('plugin_id', $plugin->recordId)
            ->whereIn('state', [PaymentsChargeState::Ordered->value, PaymentsChargeState::Sending->value, PaymentsChargeState::Pending->value])->count();
    }

    /**
     * Push the worker's job for everything that waits, and report each charge that is stuck.
     *
     * @return int How many jobs were pushed.
     */
    public function pushWaiting(): int
    {
        $before = CarbonImmutable::instance($this->clock->now())->subSeconds($this->settings->integer(PaymentsSettings::SETTLE_SENDING_AFTER_SECONDS))->format('Y-m-d H:i:s.uP');
        $charges = 0;
        $stuck = 0;
        foreach ([
            Charge::query()->where('state', PaymentsChargeState::Pending->value),
            Charge::query()->where('state', PaymentsChargeState::Sending->value)->where('sent_at', '<', $before),
            Charge::query()->where('state', PaymentsChargeState::Ordered->value)->where('ordered_at', '<', $before),
        ] as $waiting) {
            foreach ($waiting->lazyById(self::CHUNK) as $charge) {
                $this->jobs->dispatch((new CarryOutCharge($charge->public_id))->onQueue($this->queue->name));
                $charges++;
                if ($this->worker->isStuck($charge)) {
                    $stuck++;
                    $this->log->error('A charge cannot be settled and waits for an admin to settle it by hand', ['chargeId' => $charge->public_id, 'state' => $charge->state->value]);
                }
            }
        }
        $contradicted = 0;
        foreach (Charge::query()->whereNotNull('reported_outcome')->lazyById(self::CHUNK) as $charge) {
            $contradicted++;
            $this->log->error('A payment report contradicts how a charge was settled, and it waits for an admin to settle it by hand', ['chargeId' => $charge->public_id, 'state' => $charge->state->value, 'reported' => $charge->reported_outcome?->value]);
        }
        $followUps = 0;
        $untold = Charge::query()->whereNull('follow_up_told_at')->whereNotNull('settled_at')
            ->where('settled_at', '<', CarbonImmutable::instance($this->clock->now())->subSeconds(self::FOLLOW_UP_AFTER_SECONDS)->format('Y-m-d H:i:s.uP'));
        foreach ($untold->lazyById(self::CHUNK) as $charge) {
            $this->jobs->dispatch((new TellChargeFollowUp($charge->public_id))->onQueue($this->queue->name));
            $followUps++;
        }
        $removals = 0;
        $removing = MethodRemoval::query()->where('state', '!=', PaymentsRemovalState::Done->value)
            ->where(static fn (Builder $query): Builder => $query->where('sent_at', '<', $before)->orWhere(static fn (Builder $never): Builder => $never->whereNull('sent_at')->where('ordered_at', '<', $before)));
        foreach ($removing->lazyById(self::CHUNK) as $removal) {
            $this->jobs->dispatch((new CarryOutMethodRemoval($removal->public_id))->onQueue($this->queue->name));
            $removals++;
        }
        $handOvers = 0;
        $waitingHandOvers = PaymentMethod::query()->whereNotNull('handed_over_from_id')->whereNull('saved_at')->whereNull('ended_at')->where('created_at', '<', $before);
        foreach ($waitingHandOvers->lazyById(self::CHUNK) as $method) {
            $this->jobs->dispatch((new CarryOutHandOver($method->public_id))->onQueue($this->queue->name));
            $handOvers++;
        }
        $this->log->info('Payment work waiting on plugins pushed again', ['charges' => $charges, 'stuck' => $stuck, 'contradicted' => $contradicted, 'followUps' => $followUps, 'removals' => $removals, 'handOvers' => $handOvers]);

        return $charges + $followUps + $removals + $handOvers;
    }
}
