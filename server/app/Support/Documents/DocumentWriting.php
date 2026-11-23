<?php

declare(strict_types=1);

namespace App\Support\Documents;

use App\Support\WebAddress;

/**
 * What one version of a document says (docs/design.md CNT-4, CNT-7): its title and its body as kept
 * ({@see DocumentText}); or, for a link, its title and its web address, with an empty body. Who may read the document and where it is listed are the document's, in no version.
 */
final readonly class DocumentWriting
{
    /**
     * @param  string  $title  The title.
     * @param  string  $body  The body, every line ended by a line feed; empty for a link.
     * @param  ?string  $linkAddress  The web address of a link, as kept; null for every other version.
     */
    public function __construct(
        public string $title,
        public string $body,
        public ?string $linkAddress = null,
    ) {}

    /**
     * A link: its title and its web address, as kept.
     *
     * @param  string  $title  The title.
     * @param  string  $address  The address, as {@see WebAddress::read()} keeps it.
     */
    public static function link(string $title, string $address): self
    {
        return new self($title, '', $address);
    }

    /**
     * Whether it says the same as another, to the byte.
     *
     * @param  self  $other  The other.
     */
    public function sameAs(self $other): bool
    {
        return $this->title === $other->title && $this->body === $other->body && $this->linkAddress === $other->linkAddress;
    }
}
