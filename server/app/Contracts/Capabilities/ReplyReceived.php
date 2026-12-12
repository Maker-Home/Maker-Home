<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What the core answers a reply a transport handed in (docs/design.md EVT-46): whether it was placed, and,
 * for one that was not, the fixed words the transport may send back to its sender where its channel can, as a
 * chat can in the chat channel the reply came from. Email sends nothing back, so an unknown token makes no mail to an
 * address that never wrote.
 */
final readonly class ReplyReceived
{
    /**
     * @param  bool  $placed  Whether it was placed in the thread of the message it answers.
     * @param  ?string  $words  For one not placed, what the sender may be told, plain text naming nothing of the
     *                          thread; null where nothing is said, and for one placed.
     */
    public function __construct(
        public bool $placed,
        public ?string $words = null,
    ) {}
}
