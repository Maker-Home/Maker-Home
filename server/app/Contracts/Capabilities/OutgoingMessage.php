<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\MessageChannel;

/**
 * One message for a transport to carry (docs/design.md section 14.1, MSG-1, MSG-8, R82). The wording is
 * already filled in by the core; the transport only carries it. The subject and the text are plain
 * text, with nothing escaped for any product: the transport escapes what its product reads as markup or
 * as a mention, so every character shows as written. The HTML form, where there is one, is HTML.
 */
final readonly class OutgoingMessage
{
    /**
     * @param  string  $idempotencyKey  Made by the core from the row the message serves, so a retry never
     *                                  sends twice.
     * @param  MessageChannel  $channel  How it is carried.
     * @param  MessageRecipient  $to  Who it goes to.
     * @param  ?string  $subject  Its subject, as plain text, for a channel that has one.
     * @param  string  $text  Its text, as plain text.
     * @param  ?string  $html  Its HTML form, for a channel that takes one.
     *
     * @throws ProviderNonsense When the key or the text is empty.
     */
    public function __construct(
        public string $idempotencyKey,
        public MessageChannel $channel,
        public MessageRecipient $to,
        public ?string $subject,
        #[\SensitiveParameter] public string $text,
        #[\SensitiveParameter] public ?string $html = null,
    ) {
        if (trim($idempotencyKey) === '' || $text === '') {
            throw new ProviderNonsense('A message has an idempotency key and a text.');
        }
    }
}
