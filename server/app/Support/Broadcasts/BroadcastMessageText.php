<?php

declare(strict_types=1);

namespace App\Support\Broadcasts;

/**
 * One message of a broadcast as a transport is handed it (docs/design.md MSG-4): its subject, for an email, and
 * its text, plain, exactly as the recipient reads it.
 */
final readonly class BroadcastMessageText
{
    /**
     * @param  ?string  $subject  The subject line; null for a channel that has none.
     * @param  string  $text  The text.
     */
    public function __construct(
        public ?string $subject,
        #[\SensitiveParameter] public string $text,
    ) {}
}
