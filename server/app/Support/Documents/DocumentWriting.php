<?php

declare(strict_types=1);

namespace App\Support\Documents;

/**
 * What one version of a document says (docs/design.md CNT-4, CNT-7): its title and its body as kept
 * ({@see DocumentText}). Who may read the document and where it is listed are the document's, in no version.
 */
final readonly class DocumentWriting
{
    /**
     * @param  string  $title  The title.
     * @param  string  $body  The body, every line ended by a line feed.
     */
    public function __construct(
        public string $title,
        public string $body,
    ) {}

    /**
     * Whether it says the same as another, to the byte.
     *
     * @param  self  $other  The other.
     */
    public function sameAs(self $other): bool
    {
        return $this->title === $other->title && $this->body === $other->body;
    }
}
