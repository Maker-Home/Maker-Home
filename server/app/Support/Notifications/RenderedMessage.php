<?php

declare(strict_types=1);

namespace App\Support\Notifications;

/**
 * One version of a notification's wording filled in (docs/design.md NTF-1, D201): what a transport is handed
 * and what a preview shows. It can hold a secret parameter, so it is never stored or logged (LOG-3).
 */
final readonly class RenderedMessage
{
    /**
     * @param  ?string  $subject  The subject, in the long version; null in the short one.
     * @param  string  $text  The text.
     * @param  ?string  $html  The HTML form, of the long version, which email carries; null in the short one.
     */
    public function __construct(
        public ?string $subject,
        #[\SensitiveParameter] public string $text,
        #[\SensitiveParameter] public ?string $html,
    ) {}
}
