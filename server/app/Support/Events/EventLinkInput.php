<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * A link of an event as a caller sent it and it is kept (docs/design.md EVT-11): its title, and its web address
 * as the browsers' parser writes it in ASCII.
 */
final readonly class EventLinkInput
{
    /**
     * @param  string  $title  What it is called, one line.
     * @param  string  $address  The web address, read already as it is kept.
     */
    public function __construct(
        public string $title,
        public string $address,
    ) {}
}
