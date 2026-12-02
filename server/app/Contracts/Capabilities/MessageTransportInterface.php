<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\MessageTransportAbility;
use App\Support\Refusal;

/**
 * The `messageTransportInterface` capability (docs/design.md section 6.2, section 14.1): carries a message by
 * email, text or chat, to a person or to a shared place, and reports bounces and complaints back.
 *
 * Which channels it carries, whether it reaches shared places and whether it reports deliveries are its
 * declared abilities ({@see MessageTransportAbility}). A transport that reports deliveries also receives
 * calls ({@see WebhookReceiver}) and hands each report to the core's {@see DeliveryReports}, which it
 * takes by its constructor. A transport that keeps the members of its shared places declares that too, and
 * implements the calls of {@see PlaceMemberKeeper} (SLK-1); one that keeps an announcement in the persistent
 * part of a shared place, such as a channel's description, declares that and implements the calls of
 * {@see PersistentPlaceKeeper} (MSG-12). A transport that posts to shared places lists
 * the places a post may go to ({@see SharedPlacePoster}, MSG-12). A transport decides nothing about who is sent
 * what, nor who belongs in a place (P14).
 *
 * What it is handed is plain text: the subject and the text are exactly what the person is to read, and
 * the core escapes nothing in them for any product (MSG-1, R82). A transport sends them so that every
 * character shows as written, escaping whatever its own product would read as markup, a mention or a
 * link. The one form the core makes besides is an email's HTML, which is already escaped HTML. An email
 * transport writes a message's one-click unsubscribe address as the two headers mail applications read
 * ({@see OutgoingMessage}, MSG-5).
 *
 * Whether a message was handed over, and the outside system's id for it, are kept on the core's record of
 * the message and nowhere else (MSG-8, R101). The core holds a lock on the message while it hands it over
 * and hands over only a message that still waits, so it never hands one over twice; a transport keeps no
 * answer of its own, and passes the idempotency key to an outside system that takes one. A run that dies
 * between the outside system's answer and the record's write can send a message twice where the outside
 * system takes no key.
 */
interface MessageTransportInterface extends PluginInterface
{
    /** The contract's version (INT-12). */
    public const string VERSION = '7';

    /**
     * Carry one message, once: the core does not hand the same message over again while a run of it is
     * under way or once it is recorded as taken.
     *
     * @param  OutgoingMessage  $message  The message.
     * @return SentMessage|Refusal A refusal with code `noWorkingChannel` when the transport does not carry
     *                             the message's channel or type of recipient, or the outside system refuses
     *                             the recipient; `unavailable` when the outside system cannot take it now.
     */
    public function send(OutgoingMessage $message): SentMessage|Refusal;

    /**
     * Find the account a person has on the transport's channel by their email address (SLK-2, D149), for
     * the core to tie as a match. Only a transport that declares
     * {@see MessageTransportAbility::FindsAccountByEmail} is asked, and only with an address known to be
     * the person's.
     *
     * @param  string  $emailAddress  The person's email address.
     * @return string|Refusal|null The account's address on the channel, as a message to a person takes it;
     *                             null when no account has that email address, and null when more than
     *                             one has it, so nothing is tied and an admin ties the right one by hand
     *                             (R78); a refusal with code `unavailable` when it cannot tell now.
     */
    public function accountFor(string $emailAddress): string|Refusal|null;
}
