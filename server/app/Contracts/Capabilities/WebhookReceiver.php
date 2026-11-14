<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\WebhookReceiverAbility;
use App\Support\Refusal;

/**
 * A provider that receives calls from its outside system (docs/design.md INT-9, SEC-26, OPS-13): it
 * proves a call, names the record the call is about, and processes it. A provider whose manifest says
 * it receives calls implements this beside its capability's contract, and so has an address.
 *
 * At the door the core asks it to prove the call and stores what it said. A genuine call is answered at
 * once, with no body unless the receiver declares {@see WebhookReceiverAbility::AnswersWithText} and gave
 * the short text its sender reads ({@see CallAnswer}), and
 * processed by a queued job, in the order the calls about its record arrived. A call that can
 * be proven only by asking its sender back is stored unproven and proven by the job as its first step,
 * through {@see askBack()}, by a provider that declares {@see WebhookReceiverAbility::AsksBack}. Any
 * address that proof fetches is fixed in the provider's settings and never read from the call.
 * Processing the same call twice has no further effect. A receiver never writes a call's body, or
 * anything of it, to the log (LOG-3).
 */
interface WebhookReceiver
{
    /**
     * The contract's version (INT-12). It has a name of its own, since a provider that receives calls also
     * implements its capability's contract, which carries `VERSION`.
     */
    public const string RECEIVER_VERSION = '2';

    /**
     * Prove a call at the door, by its signature and a recent timestamp, and name the record it is about.
     *
     * @param  IncomingCall  $call  The call as it arrived, with its headers.
     * @return CallProof|Refusal Proven, with what to answer it with where its sender reads the answer; ask
     *                           back; or refused; a refusal with code `unavailable` when it cannot tell now.
     */
    public function prove(IncomingCall $call): CallProof|Refusal;

    /**
     * Prove a stored call by asking its sender back, as the job's first step. Only a receiver that
     * declares it asks back is asked. The call carries its body and its type, and no headers.
     *
     * @param  IncomingCall  $call  The call as it was stored.
     * @return CallProof|Refusal Proven or refused; a refusal with code `unavailable` when the sender cannot
     *                           be asked now, so the call holds its record until it is replayed.
     */
    public function askBack(IncomingCall $call): CallProof|Refusal;

    /**
     * Process a proven call: hand what it reports to the core services the provider was given.
     *
     * @param  IncomingCall  $call  The call as it was stored, with its body and its type and no headers.
     * @return ProcessedCall|Refusal A refusal when it cannot be processed now; the call then holds its
     *                               record until it is replayed.
     */
    public function process(IncomingCall $call): ProcessedCall|Refusal;
}
