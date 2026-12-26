<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

use App\Support\Contract\Example;

/**
 * One link a session lists of its own (EVT-11), such as an instructor's slides or a video: a
 * title, a description and a URL, which a person opens from the session's page or their registration. Nothing fetches it.
 */
#[Example(['title' => 'Slides', 'description' => 'The slides from the class.', 'url' => 'https://www.example.org/cnc-router/slides'])]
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
