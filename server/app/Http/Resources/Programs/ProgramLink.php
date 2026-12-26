<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

use App\Support\Contract\Example;

/**
 * One link a program lists of its own (EVT-11), such as a video every session of it uses or a page
 * to read before coming: a title, a description and a URL, which a person opens from a session's page or their registration,
 * after the program's documents and before the session's own links. Nothing fetches it.
 */
#[Example(['title' => 'Before you come', 'description' => 'What to wear and what to bring.', 'url' => 'https://www.example.org/cnc-router/before-you-come'])]
final readonly class ProgramLink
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
