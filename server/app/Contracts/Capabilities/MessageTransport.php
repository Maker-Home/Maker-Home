<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Refusal;

/**
 * The `messageTransport` capability (docs/design.md section 6.2, section 14.1): carries a message by
 * email, text or chat, to a person or to a shared place, and reports bounces and complaints back.
 *
 * Which channels it carries, whether it reaches shared places and whether it reports deliveries are its
 * declared abilities ({@see MessageTransportAbility}). A transport that reports deliveries also receives
 * calls ({@see WebhookReceiver}) and hands each report to the core's {@see DeliveryReports}, which it
 * takes by its constructor. A transport decides nothing about who is sent what (P14).
 */
interface MessageTransport extends Provider
{
    /** The contract's version (INT-12). */
    public const string VERSION = '1';

    /**
     * Carry one message. A repeat with the same idempotency key carries nothing again and answers as the
     * first did.
     *
     * @param  OutgoingMessage  $message  The message.
     * @return SentMessage|Refusal A refusal with code `noWorkingChannel` when the transport does not carry
     *                             the message's channel or kind of recipient, or the outside system refuses
     *                             the recipient; `unavailable` when the outside system cannot take it now.
     */
    public function send(OutgoingMessage $message): SentMessage|Refusal;
}
