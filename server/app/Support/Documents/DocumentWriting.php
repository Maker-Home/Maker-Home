<?php

declare(strict_types=1);

namespace App\Support\Documents;

use App\Support\PeopleSets\PeopleSetChoice;

/**
 * What one version of a document says and who it is for (docs/design.md CNT-1, CNT-4): its title, its body as
 * kept ({@see DocumentText}) and its audience, a set of people or null for everyone.
 */
final readonly class DocumentWriting
{
    /**
     * @param  string  $title  The title.
     * @param  string  $body  The body, every line ended by a line feed.
     * @param  ?PeopleSetChoice  $audience  The set it is for; null for everyone.
     */
    public function __construct(
        public string $title,
        public string $body,
        public ?PeopleSetChoice $audience,
    ) {}

    /**
     * Whether it says the same as another, to the byte, for the same audience.
     *
     * @param  self  $other  The other.
     */
    public function sameAs(self $other): bool
    {
        return $this->title === $other->title && $this->body === $other->body
            && $this->audience?->key === $other->audience?->key && $this->audience?->recordId === $other->audience?->recordId;
    }
}
