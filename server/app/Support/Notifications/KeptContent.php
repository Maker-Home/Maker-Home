<?php

declare(strict_types=1);

namespace App\Support\Notifications;

/**
 * What a message said, as its record keeps it (docs/design.md MSG-8, LOG-3, SEC-32): the subject and the
 * plain text of the version the channel carries, as they were handed to the transport, with each secret
 * parameter written as its name. It is made by filling the wording in a second time from masked values,
 * never by changing the text that went, so it holds no secret and may be kept.
 */
final readonly class KeptContent
{
    /**
     * @param  ?string  $subject  The subject, of the long version; null for the short one.
     * @param  string  $body  The text.
     */
    public function __construct(
        public ?string $subject,
        public string $body,
    ) {}

    /**
     * The content a rendering of masked values gives.
     *
     * @param  RenderedMessage  $rendered  The wording filled in with every secret parameter masked.
     */
    public static function of(RenderedMessage $rendered): self
    {
        return new self($rendered->subject, $rendered->text);
    }
}
