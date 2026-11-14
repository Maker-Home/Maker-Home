<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentOutcomeUnknown;
use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentOutcome;
use App\Enums\Integrations\ProviderWork;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\People\Person;
use App\Services\Integrations\GuardedPaymentProvider;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Carries a charge out (docs/design.md PAY-16, section 8.2; decision 19 of the plan): the worker's half of
 * what {@see Charger} ordered, and the one place a charge's outcome is recorded. It holds the charge's
 * named lock for the whole of its work, so the job, a repeat of it and the settling job never work one
 * charge at once.
 *
 * An order is dropped unsent where it was made with the payer there and its life has passed. Otherwise
 * `sending` is committed, with the time, in a short transaction of its own; the provider is called outside
 * any transaction, under the charge's own id as its reference and an idempotency key made from it; and the
 * answer is recorded in a second transaction. An answer the guard kept after its time limit is an answer
 * like any other. An outcome that is not known leaves the charge in `sending`, and the next thing done with
 * it is to settle it through the guarded provider's {@see GuardedPaymentProvider::settleCharge()}, which
 * reads the charge at the provider by the system's own id: a charge found is recorded as it stands; none
 * found means none was made, and the same charge is sent again under the same key; a read that fails
 * leaves it as it was. A charge in `sending` is never recorded as failed by anything else, and never
 * charged under a new key. A refusal says nothing was done: `unavailable` puts the order back as ordered,
 * to be sent again, and any other is a charge that can never be made, recorded as failed with the reason
 * that it never works.
 *
 * A charge that succeeded is recorded on the ledger as a payment of its lines under the charge's id, so
 * the same charge recorded twice is one payment; where a line no longer owes what the charge paid of it,
 * the payment is recorded as awaiting the treasurer's decision ({@see Ledger::recordAwaitingDecision()}).
 * A charge that failed announces `payment.failed`. Its origin's follow-up is told in the same transaction
 * ({@see ChargeFollowUps}).
 */
final readonly class ChargeWorker
{
    /** How long the worker waits for another holder of a charge's lock, in seconds. */
    private const float LOCK_WAIT_SECONDS = 5.0;

    /**
     * @param  ConnectionInterface  $database  The two short transactions.
     * @param  NamedLock  $locks  Each charge's lock.
     * @param  ProviderRegistry  $registry  Hands out the provider, guarded.
     * @param  PaymentMethods  $methods  The tokens.
     * @param  Ledger  $ledger  Records a charge that succeeded.
     * @param  LedgerReader  $reader  What each line still owes.
     * @param  HookAnnouncer  $hooks  Announces a failed charge.
     * @param  ChargeFollowUps  $followUps  Told each outcome.
     * @param  SettingsReader  $settings  The life of an order made with the payer there.
     * @param  MembershipDays  $days  The day a payment is received on.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private ProviderRegistry $registry,
        private PaymentMethods $methods,
        private Ledger $ledger,
        private LedgerReader $reader,
        private HookAnnouncer $hooks,
        private ChargeFollowUps $followUps,
        private SettingsReader $settings,
        private MembershipDays $days,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * The name of a charge's lock, which the worker, the settling job and a provider's reports take before
     * they settle it.
     *
     * @param  string  $chargeId  The charge's public id.
     */
    public static function lockOf(string $chargeId): string
    {
        return 'payments.charge.'.$chargeId;
    }

    /**
     * Work one charge as far as it goes now: send an order, settle one sent or pending, leave one settled.
     * Called outside any transaction.
     *
     * @param  string  $chargeId  The charge's public id.
     *
     * @throws \LogicException Inside a transaction, which would hold a provider's call.
     */
    public function carryOut(string $chargeId): void
    {
        if ($this->database->transactionLevel() > 0) {
            throw new \LogicException('A charge is carried out outside any transaction.');
        }
        $lock = self::lockOf($chargeId);
        if (! $this->locks->takeForSession($lock, self::LOCK_WAIT_SECONDS)) {
            $this->log->info('A charge is being worked elsewhere', ['chargeId' => $chargeId]);

            return;
        }
        try {
            $charge = Charge::query()->where('public_id', $chargeId)->first();
            if ($charge === null) {
                return;
            }
            match ($charge->state) {
                PaymentsChargeState::Ordered => $this->send($charge),
                PaymentsChargeState::Sending => $this->settle($charge, true),
                PaymentsChargeState::Pending => $this->settle($charge, false),
                PaymentsChargeState::Succeeded, PaymentsChargeState::Failed, PaymentsChargeState::Dropped => null,
            };
        } finally {
            $this->locks->releaseSession($lock);
        }
    }

    /**
     * Send an order: drop it past its life, or commit `sending` and ask the provider.
     *
     * @param  Charge  $charge  The charge, ordered.
     */
    private function send(Charge $charge): void
    {
        if ($charge->payer_present && $this->pastLife($charge)) {
            $this->database->transaction(function () use ($charge): void {
                $fresh = $this->fresh($charge);
                if ($fresh->state === PaymentsChargeState::Ordered) {
                    $fresh->fill(['state' => PaymentsChargeState::Dropped, 'settled_at' => $this->clock->now()]);
                    $fresh->save();
                    $this->followUps->tell($fresh);
                    $this->log->info('Charge dropped unsent past its life', ['chargeId' => $fresh->public_id]);
                }
            });

            return;
        }
        $payments = $this->provider($charge, ProviderWork::Ongoing);
        if ($payments === null) {
            return;
        }
        $request = $this->request($charge);
        $sending = $this->database->transaction(function () use ($charge): bool {
            $fresh = $this->fresh($charge);
            if ($fresh->state !== PaymentsChargeState::Ordered) {
                return false;
            }
            $fresh->fill(['state' => PaymentsChargeState::Sending, 'sent_at' => $this->clock->now()]);
            $fresh->save();

            return true;
        });
        if (! $sending) {
            return;
        }
        $this->record($charge, $payments->chargeSavedMethod($request));
    }

    /**
     * Settle a charge sent or pending by reading it at its provider by the system's own id; a charge sent
     * that the provider does not have is sent again, under the same key.
     *
     * @param  Charge  $charge  The charge.
     * @param  bool  $sendWhenNone  Whether a charge the provider does not have is sent again: for one in `sending`.
     */
    private function settle(Charge $charge, bool $sendWhenNone): void
    {
        $payments = $this->provider($charge, ProviderWork::Past);
        if ($payments === null) {
            return;
        }
        $request = $this->request($charge);
        $read = $payments->settleCharge($request);
        if ($read === null && $sendWhenNone) {
            $again = $this->provider($charge, ProviderWork::Ongoing);
            if ($again === null) {
                return;
            }
            $this->database->transaction(function () use ($charge): void {
                $fresh = $this->fresh($charge);
                $fresh->fill(['sent_at' => $this->clock->now()]);
                $fresh->save();
            });
            $this->record($charge, $again->chargeSavedMethod($request));

            return;
        }
        if ($read === null) {
            $this->log->warning('A pending charge is not at its provider', ['chargeId' => $charge->public_id]);

            return;
        }
        $this->record($charge, $read);
    }

    /**
     * Record what the provider answered.
     *
     * @param  Charge  $charge  The charge.
     * @param  PaymentCharge|PaymentOutcomeUnknown|Refusal  $answer  What it answered.
     */
    private function record(Charge $charge, PaymentCharge|PaymentOutcomeUnknown|Refusal $answer): void
    {
        if ($answer instanceof PaymentOutcomeUnknown) {
            $this->log->warning('A charge\'s outcome is not known, and it is left to be settled by reading it', ['chargeId' => $charge->public_id, 'action' => $answer->action]);

            return;
        }
        $this->database->transaction(function () use ($charge, $answer): void {
            $fresh = $this->fresh($charge);
            if ($fresh->state->isSettled()) {
                return;
            }
            if ($answer instanceof Refusal) {
                $this->refused($fresh, $answer);

                return;
            }
            match ($answer->outcome) {
                PaymentOutcome::Succeeded => $this->succeeded($fresh, $answer),
                PaymentOutcome::Pending => $this->pending($fresh, $answer),
                PaymentOutcome::Failed => $this->failed($fresh, $answer->failureReason ?? PaymentFailureReason::ProviderFault, $answer->detail),
            };
        });
    }

    /**
     * A refusal: nothing was done. One the provider may take later puts the order back; any other can
     * never be made.
     *
     * @param  Charge  $charge  The charge, locked.
     * @param  Refusal  $refusal  The refusal.
     */
    private function refused(Charge $charge, Refusal $refusal): void
    {
        if ($refusal->code === RefusalCode::Unavailable) {
            $charge->state = PaymentsChargeState::Ordered;
            $charge->save();
            $this->log->warning('A charge was not taken now, and is ordered again', ['chargeId' => $charge->public_id]);

            return;
        }
        $this->failed($charge, PaymentFailureReason::NeverWorks, $refusal->code->value);
    }

    /**
     * A charge that succeeded: on the ledger as a payment of its lines, and its follow-up told.
     *
     * @param  Charge  $charge  The charge, locked.
     * @param  PaymentCharge  $answer  What the provider answered.
     *
     * @throws \LogicException When the ledger refuses the payment, which it does only for another currency.
     */
    private function succeeded(Charge $charge, PaymentCharge $answer): void
    {
        $parts = array_values(ChargeLine::query()->where('charge_id', $charge->id)->orderBy('position')->get()->all());
        $lines = InvoiceLine::query()->whereIn('id', array_map(static fn (ChargeLine $part): int => $part->invoice_line_id, $parts))->get()->keyBy('id');
        $figures = $this->reader->figures(array_map(static fn (ChargeLine $part): int => $part->invoice_line_id, $parts));
        $ordered = [];
        $asOrdered = true;
        foreach ($parts as $part) {
            $line = $lines->get($part->invoice_line_id);
            if ($line instanceof InvoiceLine) {
                $ordered[] = $line;
                $asOrdered = $asOrdered && $figures[$line->id]->owed() >= $part->amount;
            }
        }
        $payer = Person::query()->whereKey($charge->person_id)->firstOrFail();
        $provider = $this->methods->providerIdOf($charge->provider_id);
        $payment = new NewPayment($payer, new Money($charge->amount, $charge->currency), LedgerPaymentMethod::Provider, $charge->public_id, $this->days->today(), $ordered, providerId: $provider);
        $recorded = $asOrdered ? $this->ledger->recordPayment($payment) : $this->ledger->recordAwaitingDecision($payment);
        if ($recorded instanceof Refusal) {
            throw new \LogicException("The ledger refused a charge that succeeded: {$recorded->devMessage}");
        }
        $charge->fill(['state' => PaymentsChargeState::Succeeded, 'provider_reference' => $answer->providerReference, 'detail' => $answer->detail, 'settled_at' => $this->clock->now()]);
        $charge->save();
        $this->followUps->tell($charge);
        $this->log->info('Charge succeeded', ['chargeId' => $charge->public_id, 'paymentId' => $recorded->public_id, 'asOrdered' => $asOrdered]);
    }

    /**
     * A charge the provider took and has not settled.
     *
     * @param  Charge  $charge  The charge, locked.
     * @param  PaymentCharge  $answer  What the provider answered.
     */
    private function pending(Charge $charge, PaymentCharge $answer): void
    {
        $charge->fill(['state' => PaymentsChargeState::Pending, 'provider_reference' => $answer->providerReference, 'detail' => $answer->detail]);
        $charge->save();
        $this->log->info('Charge pending at its provider', ['chargeId' => $charge->public_id]);
    }

    /**
     * A charge that failed: announced, and its follow-up told.
     *
     * @param  Charge  $charge  The charge, locked.
     * @param  PaymentFailureReason  $reason  Why.
     * @param  ?string  $detail  The provider's own code, or the refusal's.
     */
    private function failed(Charge $charge, PaymentFailureReason $reason, ?string $detail): void
    {
        $charge->fill(['state' => PaymentsChargeState::Failed, 'failure_reason' => $reason, 'detail' => $detail, 'settled_at' => $this->clock->now()]);
        $charge->save();
        $payer = Person::query()->whereKey($charge->person_id)->value('public_id');
        $this->hooks->announce(HookName::PaymentFailed, ['chargeId' => $charge->public_id, 'personId' => is_string($payer) ? $payer : null, 'reason' => $reason->value]);
        $this->followUps->tell($charge);
        $this->log->info('Charge failed', ['chargeId' => $charge->public_id, 'reason' => $reason->value]);
    }

    /**
     * The charge's provider, guarded, for the work; null where it is not handed out now, which leaves the
     * charge as it is.
     *
     * @param  Charge  $charge  The charge.
     * @param  ProviderWork  $work  What it is wanted for.
     */
    private function provider(Charge $charge, ProviderWork $work): ?GuardedPaymentProvider
    {
        $installed = $this->methods->installedProvider($charge->provider_id);
        $handed = $installed === null ? null : $this->registry->paymentProvider($installed, $work);
        if (! $handed instanceof GuardedPaymentProvider) {
            $this->log->warning('A charge\'s provider is not handed out now, and the charge waits', ['chargeId' => $charge->public_id, 'state' => $charge->state->value]);

            return null;
        }

        return $handed;
    }

    /**
     * What the provider is asked: the charge under its own id, and the key made from it.
     *
     * @param  Charge  $charge  The charge.
     *
     * @throws \LogicException For a charge with no saved method, which this worker does not carry out.
     */
    private function request(Charge $charge): PaymentChargeRequest
    {
        $method = $this->methods->byKey($charge->payment_method_id);
        if ($method === null) {
            throw new \LogicException('A charge of a saved method names its method.');
        }

        return new PaymentChargeRequest($charge->public_id, 'charge:'.$charge->public_id, $this->methods->tokenOf($method), new Money($charge->amount, $charge->currency), $charge->description);
    }

    /**
     * The charge as it stands now, locked for the transaction.
     *
     * @param  Charge  $charge  The charge.
     */
    private function fresh(Charge $charge): Charge
    {
        return Charge::query()->whereKey($charge->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Whether an order made with the payer there has waited past its life.
     *
     * @param  Charge  $charge  The charge.
     */
    private function pastLife(Charge $charge): bool
    {
        $life = $this->settings->integer(PaymentsSettings::PAYER_PRESENT_LIFE_SECONDS);

        return $charge->ordered_at->addSeconds($life) < \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
