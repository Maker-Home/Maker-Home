<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\WebhookReceiverAbility;
use App\Support\Refusal;

/**
 * A plugin that receives incoming webhooks from its outside system (docs/design.md INT-9, SEC-26, OPS-13):
 * it verifies a webhook, names the record the webhook is about, and handles it. A plugin whose manifest
 * says it receives webhooks implements this beside its capability's contract, and so has an address.
 *
 * At the door the core asks it to verify the webhook and stores what it said. A genuine webhook is answered
 * at once, with no body unless the receiver declares {@see WebhookReceiverAbility::RespondsWithBody} and
 * gave the short body its sender reads ({@see WebhookResponse}), and handled by a queued job, in the order
 * the webhooks about its record arrived. A webhook that can be verified only by asking its sender is stored
 * unverified and verified by the job as its first step, through {@see verifyWithSender()}, by a plugin
 * that declares {@see WebhookReceiverAbility::VerifiesWithSender}. Any address that verification fetches is
 * fixed in the plugin's settings and never read from the webhook. Handling the same webhook twice has no
 * further effect. A receiver never writes a webhook's body, or anything of it, to the log (LOG-3).
 *
 * Of a webhook's body, the system keeps only what the receiver says is kept ({@see redact()}): the door
 * asks it of every webhook it stores, as the webhook arrived, and stores that and nothing else, encrypted
 * under the master key. {@see verifyWithSender()} and {@see handle()} are handed what was kept, never the
 * body as it arrived, so a receiver keeps exactly what those two read. Of a card, nothing but the display
 * hints a saved method may carry (its brand, its last four digits, its expiry month and year) is ever kept.
 * A webhook that is refused keeps nothing. The manifest says, as `webhook.resendDays`, the longest its
 * sender may send a webhook again, so the sender's event id outlives the webhook's body for at least that
 * long.
 */
interface WebhookReceiver
{
    /**
     * The contract's version (INT-12). It has a name of its own, since a plugin that receives webhooks
     * also implements its capability's contract, which carries `VERSION`.
     */
    public const string RECEIVER_VERSION = '4';

    /**
     * Verify a webhook at the door, by its signature and a recent timestamp, and name the record it is about.
     *
     * @param  IncomingWebhook  $webhook  The webhook as it arrived, with its headers.
     * @return WebhookVerification|Refusal Verified, with what to respond with where its sender reads the
     *                                     response; to be verified with its sender; or refused; a refusal
     *                                     with code `unavailable` when it cannot tell now.
     */
    public function verify(IncomingWebhook $webhook): WebhookVerification|Refusal;

    /**
     * What of a webhook's body is kept: called by the door on every webhook it stores, as the webhook
     * arrived, after {@see verify()} answered verified or to be verified with its sender, and before
     * anything is stored. The door stores the answer in place of the body, and {@see verifyWithSender()}
     * and {@see handle()} are later handed it as the webhook's body, with the webhook's type as it arrived.
     * So the answer is what those two read and nothing more, in a form they read: the whole body where they
     * need it byte for byte, otherwise the fields they read. It never holds a card's number or any of its
     * first six digits, a fingerprint of a card, the cardholder's name, a billing address or a security
     * code in any form; of a card it may hold only the display hints a saved method may carry. For a
     * payment plugin the answer is held to the card check a plugin's own text is held to, and one that
     * fails it is the plugin's nonsense: the webhook is then not stored, and is answered as one that cannot
     * be taken now.
     *
     * @param  IncomingWebhook  $webhook  The webhook as it arrived, with its headers.
     * @return string|Refusal What is kept of its body; a refusal with code `unavailable` when the receiver
     *                        cannot tell now, so the webhook is not stored and its sender sends it again.
     */
    public function redact(IncomingWebhook $webhook): string|Refusal;

    /**
     * Verify a stored webhook by asking its sender, as the job's first step. Only a receiver that declares
     * it verifies with the sender is asked. The webhook carries what {@see redact()} kept of its body, its
     * type, and no headers.
     *
     * @param  IncomingWebhook  $webhook  The webhook as it was stored.
     * @return WebhookVerification|Refusal Verified or refused; a refusal with code `unavailable` when the
     *                                     sender cannot be asked now, so the webhook holds its record until
     *                                     it is replayed.
     */
    public function verifyWithSender(IncomingWebhook $webhook): WebhookVerification|Refusal;

    /**
     * Handle a verified webhook: hand what it reports to the core services the plugin was given.
     *
     * @param  IncomingWebhook  $webhook  The webhook as it was stored: what {@see redact()} kept of its body,
     *                                    its type, and the headers its manifest keeps.
     * @return WebhookResult|Refusal A refusal when it cannot be handled now; the webhook then holds its
     *                               record until it is replayed.
     */
    public function handle(IncomingWebhook $webhook): WebhookResult|Refusal;
}
