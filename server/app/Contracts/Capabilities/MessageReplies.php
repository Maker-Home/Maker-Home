<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Refusal;

/**
 * Where a message transport that receives replies hands in the replies it hears of (docs/design.md EVT-46,
 * section 14.1). The core implements it and decides what a reply means: it finds the message the reply
 * answers by its reply token or by the external id the transport answered for it, then the thread that
 * message was a notice of, and places the reply there as its recipient's, or refuses it. The transport only
 * reports, from the handling of a webhook it received and verified, and sends back the words the core
 * answers with where its channel can. Only a transport that declares it receives replies is given it.
 */
interface MessageReplies
{
    /**
     * Receive one reply. Receiving the same reply twice is stopped at the door by the webhook's own event
     * id (INT-9).
     *
     * @param  IncomingReply  $reply  The reply.
     * @return ReplyReceived|Refusal Whether it was placed, with the words to send back for one that was not;
     *                               a refusal with code `unavailable` when the core cannot receive it now,
     *                               so the webhook is handled again.
     */
    public function receive(IncomingReply $reply): ReplyReceived|Refusal;
}
