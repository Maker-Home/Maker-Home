<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentOutcomeUnknown;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PluginWork;
use App\Jobs\Checkouts\CompleteMethodCheckout;
use App\Models\Checkouts\Checkout;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\PaymentMethods;
use App\Support\Payments\PaymentsQueue;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Carries out a checkout that saves a method and charges nothing (docs/design.md PAY-9, PAY-46, section
 * 8.2): it has no charge, since a charge is above nothing, and its completion still calls the payment
 * company, so it is worked here, on the queue of calls to a payment company, as a charge is. It holds the
 * checkout's named lock for the whole of its work. It commits that the checkout was sent in a short
 * transaction of its own, calls the plugin outside any transaction with the entry kept for it and a key
 * made from the checkout's reference, and records the answer in a second transaction: the method saved,
 * as the payer's saved one or in place of it as the checkout asks, or the reason none was. An outcome that
 * is not known leaves it sent, and once the setting's time has passed it is sent again under the same key,
 * which answers what the first call did and saves once; a refusal that says nothing was done now leaves it
 * to be sent again later; any other refusal is a saving that never works. The entry is cleared in the
 * transaction that settles it. The settling job hands back every one that waits
 * ({@see pushWaiting()}).
 */
final readonly class MethodCheckoutWorker
{
    /** How long the worker waits for another holder of a checkout's lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /** How many rows each chunk of a walk reads. */
    private const int CHUNK = 500;

    /**
     * @param  ConnectionResolverInterface  $connections  The short transactions. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Each checkout's lock.
     * @param  PluginRegistry  $registry  Hands out the plugin, guarded.
     * @param  PaymentMethods  $methods  Saves the method, and the plugin a record names.
     * @param  CheckoutEntries  $entries  The entry it is completed with.
     * @param  CheckoutOutcomes  $outcomes  Told how it ended.
     * @param  Dispatcher  $jobs  Pushes the work again.
     * @param  PaymentsQueue  $queue  The queue it goes on.
     * @param  SettingsReader  $settings  How long a checkout sent is left alone.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private PluginRegistry $registry,
        private PaymentMethods $methods,
        private CheckoutEntries $entries,
        private CheckoutOutcomes $outcomes,
        private Dispatcher $jobs,
        private PaymentsQueue $queue,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * The name of a checkout's lock.
     *
     * @param  string  $checkoutId  The checkout's public id.
     */
    public static function lockOf(string $checkoutId): string
    {
        return 'checkouts.checkout.'.$checkoutId;
    }

    /**
     * Work one checkout that only saves a method as far as it goes now. One sent more recently than the
     * setting is left to the call that sent it. Called outside any transaction.
     *
     * @param  string  $checkoutId  The checkout's public id.
     *
     * @throws \LogicException Inside a transaction, which would hold a plugin's call.
     */
    public function carryOut(string $checkoutId): void
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('A checkout is carried out outside any transaction.');
        }
        $lock = self::lockOf($checkoutId);
        if (! $this->locks->takeForSession($lock, self::LOCK_WAIT_SECONDS)) {
            $this->log->info('A checkout is being worked elsewhere', ['checkoutId' => $checkoutId]);

            return;
        }
        try {
            $this->work($checkoutId);
        } finally {
            $this->locks->releaseSession($lock);
        }
    }

    /**
     * Push the worker's job for each checkout that only saves a method and waits: completed and never
     * sent, or sent longer ago than the setting with no answer recorded.
     *
     * @return int How many were pushed.
     */
    public function pushWaiting(): int
    {
        $before = CarbonImmutable::instance($this->clock->now())->subSeconds($this->settings->integer(PaymentsSettings::SETTLE_SENDING_AFTER_SECONDS))->format('Y-m-d H:i:s.uP');
        $pushed = 0;
        $waiting = Checkout::query()->where('amount', 0)->whereNotNull('completed_at')->whereNull('settled_at')
            ->where(static fn (Builder $query): Builder => $query->where('sent_at', '<', $before)->orWhere(static fn (Builder $never): Builder => $never->whereNull('sent_at')->where('completed_at', '<', $before)));
        foreach ($waiting->lazyById(self::CHUNK) as $checkout) {
            $this->jobs->dispatch((new CompleteMethodCheckout($checkout->public_id))->onQueue($this->queue->name));
            $pushed++;
        }
        $this->log->info('Checkouts that save a method pushed again', ['checkouts' => $pushed]);

        return $pushed;
    }

    /**
     * Send the checkout and record what its plugin answered.
     *
     * @param  string  $checkoutId  The checkout's public id.
     */
    private function work(string $checkoutId): void
    {
        $checkout = Checkout::query()->where('public_id', $checkoutId)->first();
        if ($checkout === null || ! $checkout->savesOnly() || $checkout->completed_at === null || $checkout->settled_at !== null) {
            return;
        }
        $after = $this->settings->integer(PaymentsSettings::SETTLE_SENDING_AFTER_SECONDS);
        if ($checkout->sent_at !== null && $checkout->sent_at->addSeconds($after) >= CarbonImmutable::instance($this->clock->now())) {
            $this->log->info('A checkout sent only now is left to the call that sent it', ['checkoutId' => $checkoutId]);

            return;
        }
        $installed = $this->methods->installedPlugin($checkout->plugin_id);
        $payments = $installed === null ? null : $this->registry->paymentPlugin($installed, PluginWork::New);
        $completion = $this->entries->completionOf($checkout);
        if (! $payments instanceof GuardedPaymentPlugin || $completion === null) {
            $this->log->warning('A checkout that saves a method cannot be sent now, and waits', ['checkoutId' => $checkoutId]);

            return;
        }
        $this->connections->connection()->transaction(function () use ($checkout): void {
            $fresh = Checkout::query()->whereKey($checkout->id)->lockForUpdate()->firstOrFail();
            $fresh->sent_at = CarbonImmutable::instance($this->clock->now());
            $fresh->save();
        });
        $answer = $payments->completeCheckout($completion);
        if ($answer instanceof PaymentOutcomeUnknown) {
            $this->log->warning('A checkout\'s outcome is not known, and it is sent again later under the same key', ['checkoutId' => $checkoutId]);

            return;
        }
        if ($answer instanceof Refusal && $answer->code === RefusalCode::Unavailable) {
            $this->log->warning('A checkout was not taken now, and is sent again later', ['checkoutId' => $checkoutId]);

            return;
        }
        $this->connections->connection()->transaction(function () use ($checkout, $answer, $installed): void {
            $fresh = Checkout::query()->whereKey($checkout->id)->lockForUpdate()->firstOrFail();
            if ($fresh->settled_at !== null) {
                return;
            }
            $saved = $answer instanceof PaymentCheckoutOutcome ? $answer->savedMethod : null;
            $reason = $answer instanceof PaymentCheckoutOutcome ? ($answer->failureReason ?? PaymentFailureReason::CompanyFault) : PaymentFailureReason::NeverWorks;
            $method = null;
            if ($saved !== null) {
                $payer = Person::query()->whereKey($fresh->person_id)->firstOrFail();
                try {
                    // A savepoint of its own, so a save that throws leaves the checkout's own write standing.
                    $made = $this->connections->connection()->transaction(fn (): PaymentMethod|Refusal => $fresh->method_saving === CheckoutMethodSaving::Replace ? $this->methods->replace($payer, $installed, $saved) : $this->methods->save($payer, $installed, $saved));
                } catch (\Throwable $thrown) {
                    $this->log->error('The method a checkout entered could not be saved, and its removal at the company is ordered', ['checkoutId' => $fresh->public_id, 'thrown' => $thrown::class]);
                    $made = new Refusal(RefusalCode::Unavailable, 'The method could not be saved.', $thrown::class);
                }
                if ($made instanceof Refusal) {
                    $this->log->warning('The method a checkout entered was not saved, and its removal at the company is ordered', ['checkoutId' => $fresh->public_id, 'code' => $made->code->value]);
                    $this->methods->orderRemovalOfToken($installed, $saved);
                    $reason = PaymentFailureReason::NeverWorks;
                } else {
                    $method = $made;
                }
            }
            $fresh->fill([
                'settled_at' => CarbonImmutable::instance($this->clock->now()),
                'saved_payment_method_id' => $method?->id,
                'failure_reason' => $method === null ? $reason : null,
                'encrypted_entry' => null,
            ]);
            $fresh->save();
            $this->outcomes->saved($fresh);
            $this->log->info($method === null ? 'A checkout saved no method' : 'A checkout saved its method', ['checkoutId' => $fresh->public_id]);
        });
    }
}
