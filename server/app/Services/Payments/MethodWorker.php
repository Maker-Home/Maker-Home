<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Capabilities\PaymentOutcomeUnknown;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginWork;
use App\Enums\Payments\PaymentsRemovalState;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The worker's half of what {@see PaymentMethods} orders of a plugin (docs/design.md PAY-16, PAY-47,
 * PAY-48): removing a method's token at its payment company, and reading a method handed over by its new token.
 * Each holds the record's named lock for its whole work and calls the plugin outside any transaction.
 *
 * A removal names a saved method, or the plugin and the token of one a checkout saved at the company and
 * that was refused here. A removal commits `sending` first and `done` once the plugin answers that the payment company no longer holds the
 * token. An outcome that is not known leaves it in `sending`, and it is sent again later, since removing a
 * token a payment company no longer holds answers the same. A refusal says nothing was done and puts it back as
 * ordered; one for any reason but `unavailable` is logged at error, for an admin, since it will not
 * clear by itself. A plugin that takes no further removal, being history only or off, leaves it waiting,
 * and so is not switched off while it waits: a plugin is kept closing until its removals are done.
 *
 * A method handed over that its new company does not hold yet waits, and is read again on each run of the
 * settling job, since the company may still be bringing its methods in; it is given up, at error, only
 * once the setting's time since it was recorded has passed, or at once where the method it was handed
 * over from is no longer the saved one.
 */
final readonly class MethodWorker
{
    /** How long the worker waits for another holder of a record's lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The short transactions. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Each record's lock.
     * @param  PluginRegistry  $registry  Hands out the plugin, guarded.
     * @param  PaymentMethods  $methods  The methods.
     * @param  SettingsReader  $settings  How long a method handed over waits.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private PluginRegistry $registry,
        private PaymentMethods $methods,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Carry out the removal of a method at its payment company, as far as it goes now. Called outside any
     * transaction.
     *
     * @param  string  $removalId  The removal's public id.
     */
    public function remove(string $removalId): void
    {
        $this->locked('payments.removal.'.$removalId, function () use ($removalId): void {
            $removal = MethodRemoval::query()->where('public_id', $removalId)->first();
            if ($removal === null || $removal->state === PaymentsRemovalState::Done) {
                return;
            }
            $method = $this->methods->byKey($removal->payment_method_id);
            $installed = $method !== null ? $this->methods->pluginOf($method) : ($removal->plugin_id === null ? null : $this->methods->installedPlugin($removal->plugin_id));
            if ($method === null && $removal->plugin_id === null) {
                return;
            }
            $payments = $this->handed($installed, PluginWork::Ongoing, ['methodRemovalId' => $removal->public_id]);
            if ($payments === null) {
                return;
            }
            $token = $this->methods->tokenOfRemoval($removal);
            $this->connections->connection()->transaction(function () use ($removal): void {
                $fresh = MethodRemoval::query()->whereKey($removal->id)->lockForUpdate()->firstOrFail();
                $fresh->fill(['state' => PaymentsRemovalState::Sending, 'sent_at' => $this->clock->now()]);
                $fresh->save();
            });
            $answer = $payments->removeMethod($token);
            if ($answer instanceof PaymentOutcomeUnknown) {
                $this->log->warning('A removal\'s outcome is not known, and it is sent again later', ['methodRemovalId' => $removalId]);

                return;
            }
            $this->connections->connection()->transaction(function () use ($removal, $answer, $removalId): void {
                $fresh = MethodRemoval::query()->whereKey($removal->id)->lockForUpdate()->firstOrFail();
                if ($answer instanceof Refusal) {
                    $fresh->state = PaymentsRemovalState::Ordered;
                    $fresh->save();
                    $context = ['methodRemovalId' => $removalId, 'code' => $answer->code->value];
                    if ($answer->code === RefusalCode::Unavailable) {
                        $this->log->warning('A removal was not taken now, and is ordered again', $context);
                    } else {
                        $this->log->error('A removal was refused by its payment company, and waits for an admin', $context);
                    }

                    return;
                }
                $fresh->fill(['state' => PaymentsRemovalState::Done, 'done_at' => $this->clock->now()]);
                $fresh->save();
                $this->log->info('Payment method removed at its payment company', ['methodRemovalId' => $removalId]);
            });
        });
    }

    /**
     * Read a method handed over by its new token at its new payment company, and make it the saved one or give it
     * up. A read that cannot be made now, or that finds the token not held yet while the setting's time has
     * not passed, leaves it waiting. Called outside any transaction.
     *
     * @param  string  $methodId  The waiting method's public id.
     */
    public function readHandOver(string $methodId): void
    {
        $this->locked('payments.handOver.'.$methodId, function () use ($methodId): void {
            $waiting = $this->methods->find($methodId);
            if ($waiting === null || $waiting->saved_at !== null || $waiting->ended_at !== null) {
                return;
            }
            $payments = $this->plugin($waiting, PluginWork::New);
            if ($payments === null || ! $payments->plugin()->can(PaymentAbility::ReceivesHandedOverMethods)) {
                return;
            }
            $held = $payments->readHandedOverMethod($this->methods->tokenOf($waiting));
            if ($held instanceof Refusal) {
                $this->log->warning('A handed-over method could not be read now', ['paymentMethodId' => $methodId, 'code' => $held->code->value]);

                return;
            }
            if (! $held instanceof PaymentSavedMethod) {
                $from = $this->methods->byKey($waiting->handed_over_from_id);
                $waited = $waiting->created_at->addSeconds($this->settings->integer(PaymentsSettings::HAND_OVER_GIVE_UP_AFTER_SECONDS)) < CarbonImmutable::instance($this->clock->now());
                if ($from !== null && $from->isLive() && ! $waited) {
                    $this->log->info('A handed-over method is not held at its new payment company yet, and waits', ['paymentMethodId' => $methodId]);

                    return;
                }
                if ($waited) {
                    $this->log->error('A handed-over method was never held at its new payment company, and is given up', ['paymentMethodId' => $methodId]);
                }
            }
            $this->methods->settleHandOver($waiting, $held instanceof PaymentSavedMethod ? $held : null);
        });
    }

    /**
     * Run work under a session lock, once, where no other holder has it.
     *
     * @param  string  $lock  The lock's name.
     * @param  \Closure(): void  $work  The work.
     *
     * @throws \LogicException Inside a transaction, which would hold a plugin's call.
     */
    private function locked(string $lock, \Closure $work): void
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('A call to a payment company is made outside any transaction.');
        }
        if (! $this->locks->takeForSession($lock, self::LOCK_WAIT_SECONDS)) {
            return;
        }
        try {
            $work();
        } finally {
            $this->locks->releaseSession($lock);
        }
    }

    /**
     * A method's plugin, guarded, for the work; null where it is not handed out now.
     *
     * @param  PaymentMethod  $method  The method.
     * @param  PluginWork  $work  What it is wanted for.
     */
    private function plugin(PaymentMethod $method, PluginWork $work): ?GuardedPaymentPlugin
    {
        return $this->handed($this->methods->pluginOf($method), $work, ['paymentMethodId' => $method->public_id]);
    }

    /**
     * An installed plugin, guarded, for some work; null, logged, where it is not handed out now.
     *
     * @param  ?InstalledPlugin  $installed  The plugin; null where it is no longer installed.
     * @param  PluginWork  $work  The work.
     * @param  array<string, string>  $context  What the work is for, for the log.
     */
    private function handed(?InstalledPlugin $installed, PluginWork $work, array $context): ?GuardedPaymentPlugin
    {
        $handed = $installed === null ? null : $this->registry->paymentPlugin($installed, $work);
        if (! $handed instanceof GuardedPaymentPlugin) {
            $this->log->warning('A payment method\'s plugin is not handed out now, and its work waits', [...$context, 'code' => $handed instanceof Refusal ? $handed->code->value : RefusalCode::NotFound->value]);

            return null;
        }

        return $handed;
    }
}
