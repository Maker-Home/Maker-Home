<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

/**
 * One link a session lists of its own (docs/design.md EVT-11), such as an instructor's slides or a video: a
 * title, a description and a URL, which a person opens from the session's page or their registration. Nothing fetches it.
 */
final readonly class SessionLink
{
    /**
     * @param  string  $title  What it is called, one line.
     * @param  string  $description  What it is, one line, shown under its title wherever it is listed; empty
     *                               for none.
     * @param  string  $url  The URL, http or https, as the browsers' parser writes it in ASCII.
     */
    public function __construct(
        public string $title,
        public string $description,
        public string $url,
    ) {}
}
