<?php

declare(strict_types=1);

namespace App\Support\Pages;

use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A change to a page (docs/design.md CNT-1, CNT-4): each part sent, and nothing else. What is not sent
 * stays as the page stands. Where it names the version it was made from, it is made only while the page
 * still stands at that version.
 */
final readonly class PageChange
{
    /**
     * @param  ?string  $title  The new title; null where none was sent.
     * @param  ?string  $body  The new body, every line ended by a line feed; null where none was sent.
     * @param  bool  $setsAudience  Whether an audience was sent.
     * @param  ?PeopleSetChoice  $audience  The audience sent; null for everyone, or where none was sent.
     * @param  ?int  $fromVersion  The number of the version the change was made from; null where none was named.
     */
    public function __construct(
        public ?string $title = null,
        public ?string $body = null,
        public bool $setsAudience = false,
        public ?PeopleSetChoice $audience = null,
        public ?int $fromVersion = null,
    ) {}

    /**
     * What the page says after the change.
     *
     * @param  PageWriting  $current  What it says now.
     */
    public function applyTo(PageWriting $current): PageWriting
    {
        return new PageWriting(
            $this->title ?? $current->title,
            $this->body ?? $current->body,
            $this->setsAudience ? $this->audience : $current->audience,
        );
    }
}
