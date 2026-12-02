<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A reply a person sent to a message a transport carried, as the transport read it from its outside system
 * (docs/design.md EVT-46). The transport reads it and decides nothing: the core finds the message it answers
 * and decides whether it is placed.
 */
final readonly class IncomingReply
{
    /**
     * @param  ?string  $reference  What names the message it answers: the reply token the message carried, or
     *                              the outside system's own id for it, as the transport answered it when it
     *                              took it; null where the product gave none, as a chat message sent outside
     *                              the thread of one.
     * @param  string  $from  Who sent it, in the outside system's own form: an address, or an account's id.
     * @param  string  $text  What they wrote, as plain text, with what the product quotes of earlier messages
     *                        and a signature cut away where the transport can tell them.
     * @param  int  $attachmentsDropped  How many attachments it carried, none of which is handed in.
     * @param  bool  $automatic  Whether the outside system's own signs say it was sent by a program, such as an
     *                           automatic answer or a bot, which is never placed.
     * @param  \DateTimeImmutable  $receivedAt  When the outside system received it.
     */
    public function __construct(
        public ?string $reference,
        public string $from,
        #[\SensitiveParameter] public string $text,
        public int $attachmentsDropped,
        public bool $automatic,
        public \DateTimeImmutable $receivedAt,
    ) {}
}
