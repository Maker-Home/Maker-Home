<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\PaymentFailureReason;
use App\ApiClient\PaymentsCharge;
use App\ApiClient\PaymentsChargeState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Contracts\Pause;
use Illuminate\Contracts\Session\Session;

/**
 * Waits for the charge that registering ordered (docs/design.md PAY-16, EVT-3): the server orders it and
 * a worker carries it out, so the panel reads it (`readCharge`) until it is settled and only then says
 * what came of it. The press that registered reads it a few times, a short pause apart, before it
 * answers the browser. A charge still not settled by then is remembered in the browser's session for its
 * session, and the session's page reads it once on each showing until it is, then says the result and
 * forgets it. Nothing here orders anything: a read or a reload never charges again.
 */
final readonly class ChargeWait
{
    /** How many times the press reads the charge before it answers the browser. */
    public const int READS = 8;

    /** The pause between two reads, in milliseconds. */
    public const int PAUSE_MILLISECONDS = 500;

    /** The session key under which the charge still being settled is kept, by its session's id. */
    public const string SESSION = 'events.charges';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Pause  $pause  The pause between two reads.
     * @param  Session  $session  The browser's session, for the charge still being settled.
     */
    public function __construct(
        private ApiPool $pool,
        private Pause $pause,
        private Session $session,
    ) {}

    /**
     * Read a charge until it is settled, or {@see READS} times.
     *
     * @param  PaymentsCharge  $charge  The charge as ordering it answered.
     */
    public function settle(PaymentsCharge $charge): ChargeOutcome
    {
        $outcome = self::outcomeOf($charge);
        for ($read = 1; $read < self::READS && $outcome->waiting(); $read++) {
            $this->pause->for(self::PAUSE_MILLISECONDS);
            $outcome = $this->check($charge->id);
        }

        return $outcome;
    }

    /**
     * Read a charge once.
     *
     * @param  string  $chargeId  The charge.
     */
    public function check(string $chargeId): ChargeOutcome
    {
        $read = $this->pool->readCharge($chargeId)->answer();
        if ($read instanceof Refusal) {
            return in_array($read->error->code, [RefusalCode::NotFound->value, RefusalCode::PermissionMissing->value], true) ? ChargeOutcome::gone() : ChargeOutcome::waitingOn($chargeId);
        }

        return self::outcomeOf($read);
    }

    /**
     * Keep a charge still being settled for its session's page.
     *
     * @param  string  $sessionId  The session.
     * @param  string  $chargeId  The charge.
     */
    public function remember(string $sessionId, string $chargeId): void
    {
        $this->session->put(self::SESSION.'.'.$sessionId, $chargeId);
    }

    /**
     * The charge still being settled for a session's page; null for none.
     *
     * @param  string  $sessionId  The session.
     */
    public function remembered(string $sessionId): ?string
    {
        $kept = $this->session->get(self::SESSION.'.'.$sessionId);

        return is_string($kept) && $kept !== '' ? $kept : null;
    }

    /**
     * Forget the charge kept for a session's page.
     *
     * @param  string  $sessionId  The session.
     */
    public function forget(string $sessionId): void
    {
        $this->session->forget(self::SESSION.'.'.$sessionId);
    }

    /**
     * What a charge as the server answers it comes to.
     *
     * @param  PaymentsCharge  $charge  The charge.
     */
    private static function outcomeOf(PaymentsCharge $charge): ChargeOutcome
    {
        return match ($charge->state) {
            PaymentsChargeState::Succeeded => ChargeOutcome::taken(),
            PaymentsChargeState::Failed => ChargeOutcome::notTaken(self::failedWords($charge->failureReason)),
            PaymentsChargeState::Dropped => ChargeOutcome::notTaken(ChargeOutcome::NOT_TAKEN),
            default => ChargeOutcome::waitingOn($charge->id),
        };
    }

    /**
     * What the person is told of a charge that failed, by the reason the server gives: that the card
     * was not charged, so they are not registered, and what to do.
     *
     * @param  PaymentFailureReason|string|null  $reason  Why it failed.
     */
    private static function failedWords(PaymentFailureReason|string|null $reason): string
    {
        return match ($reason) {
            PaymentFailureReason::TryAgainLater, PaymentFailureReason::ProviderFault => ChargeOutcome::TRY_LATER,
            PaymentFailureReason::NeverWorks => ChargeOutcome::DECLINED,
            PaymentFailureReason::PayerMustAct => ChargeOutcome::ASK_THE_BANK,
            default => ChargeOutcome::NOT_TAKEN,
        };
    }
}
