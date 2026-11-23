<?php

declare(strict_types=1);

namespace App\Http\Resources\Events;

/**
 * One link an event lists of its own (docs/design.md EVT-11), such as an instructor's slides or a video: a
 * title and a web address, which a person opens from the event's page or their registration. Nothing fetches it.
 */
final readonly class EventLink
{
    /**
     * @param  string  $title  What it is called, one line.
     * @param  string  $address  The web address, http or https, as the browsers' parser writes it in ASCII.
     */
    public function __construct(
        public string $title,
        public string $address,
    ) {}
}
