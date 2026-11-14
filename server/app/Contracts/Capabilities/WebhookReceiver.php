<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\WebhookReceiverAbility;
use App\Support\Refusal;

/**
 * A plugin that receives calls from its outside system (docs/design.md INT-9, SEC-26, OPS-13): it
 * proves a call, names the record the call is about, and processes it. A plugin whose manifest says
 * it receives calls implements this beside its capability's contract, and so has an address.
 *
 * At the door the core asks it to prove the call and stores what it said. A genuine call is answered at
 * once, with no body unless the receiver declares {@see WebhookReceiverAbility::AnswersWithText} and gave
 * the short text its sender reads ({@see CallAnswer}), and
 * processed by a queued job, in the order the calls about its record arrived. A call that can
 * be proven only by asking its sender back is stored unproven and proven by the job as its first step,
 * through {@see askBack()}, by a plugin that declares {@see WebhookReceiverAbility::AsksBack}. Any
 * address that proof fetches is fixed in the plugin's settings and never read from the call.
 * Processing the same call twice has no further effect. A receiver never writes a call's body, or
 * anything of it, to the log (LOG-3).
 *
 * Of a call's body, the system keeps only what the receiver says is kept ({@see keep()}): the door asks it
 * of every call it stores, as the call arrived, and stores that and nothing else, encrypted under the
 * master key. {@see askBack()} and {@see process()} are handed what was kept, never the body as it
 * arrived, so a receiver keeps exactly what those two read. Of a card, nothing but the display hints a
 * saved method may carry (its brand, its last four digits, its expiry month and year) is ever kept. A
 * call that is refused keeps nothing. The manifest says, as `webhook.resendDays`, the longest its sender
 * may send a call again, so the sender's id outlives the call's body for at least that long.
 */
interface WebhookReceiver
{
    /**
     * The contract's version (INT-12). It has a name of its own, since a plugin that receives calls also
     * implements its capability's contract, which carries `VERSION`.
     */
    public const string RECEIVER_VERSION = '3';

    /**
     * Prove a call at the door, by its signature and a recent timestamp, and name the record it is about.
     *
     * @param  IncomingCall  $call  The call as it arrived, with its headers.
     * @return CallProof|Refusal Proven, with what to answer it with where its sender reads the answer; ask
     *                           back; or refused; a refusal with code `unavailable` when it cannot tell now.
     */
    public function prove(IncomingCall $call): CallProof|Refusal;

    /**
     * What of a call's body is kept: called by the door on every call it stores, as the call arrived,
     * after {@see prove()} answered proven or ask back and before anything is stored. The door stores
     * the answer in place of the body, and {@see askBack()} and {@see process()} are later handed it as
     * the call's body, with the call's type as it arrived. So the answer is what those two read and
     * nothing more, in a form they read: the whole body where they need it byte for byte, otherwise the
     * fields they read. It never holds a card's number or any of its first six digits, a fingerprint of
     * a card, the cardholder's name, a billing address or a security code in any form; of a card it may
     * hold only the display hints a saved method may carry. For a payment plugin the answer is held
     * to the card check a plugin's own text is held to, and one that fails it is the plugin's
     * nonsense: the call is then not stored, and is answered as one that cannot be taken now.
     *
     * @param  IncomingCall  $call  The call as it arrived, with its headers.
     * @return string|Refusal What is kept of its body; a refusal with code `unavailable` when the receiver
     *                        cannot tell now, so the call is not stored and its sender sends it again.
     */
    public function keep(IncomingCall $call): string|Refusal;

    /**
     * Prove a stored call by asking its sender back, as the job's first step. Only a receiver that
     * declares it asks back is asked. The call carries what {@see keep()} kept of its body, its type, and
     * no headers.
     *
     * @param  IncomingCall  $call  The call as it was stored.
     * @return CallProof|Refusal Proven or refused; a refusal with code `unavailable` when the sender cannot
     *                           be asked now, so the call holds its record until it is replayed.
     */
    public function askBack(IncomingCall $call): CallProof|Refusal;

    /**
     * Process a proven call: hand what it reports to the core services the plugin was given.
     *
     * @param  IncomingCall  $call  The call as it was stored: what {@see keep()} kept of its body, its type,
     *                              and the headers its manifest keeps.
     * @return ProcessedCall|Refusal A refusal when it cannot be processed now; the call then holds its
     *                               record until it is replayed.
     */
    public function process(IncomingCall $call): ProcessedCall|Refusal;
}
