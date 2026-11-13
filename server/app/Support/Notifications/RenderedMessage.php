<?php

declare(strict_types=1);

namespace App\Support\Notifications;

/**
 * A notification's wording filled in for one channel (docs/design.md NTF-1): what a transport is handed
 * and what a preview shows. It can hold a secret parameter, so it is never stored or logged (LOG-3).
 */
final readonly class RenderedMessage
{
    /**
     * @param  ?string  $subject  The subject, on a channel that has one.
     * @param  string  $text  The text.
     * @param  ?string  $html  The HTML form, on a channel that takes one.
     */
    public function __construct(
        public ?string $subject,
        #[\SensitiveParameter] public string $text,
        #[\SensitiveParameter] public ?string $html,
    ) {}
}
