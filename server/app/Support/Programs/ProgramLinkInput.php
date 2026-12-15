<?php

declare(strict_types=1);

namespace App\Support\Programs;

/**
 * A link of a program as a caller sent it and it is kept (docs/design.md EVT-11): its title, its description, and its web address
 * as the browsers' parser writes it in ASCII.
 */
final readonly class ProgramLinkInput
{
    /**
     * @param  string  $title  What it is called, one line.
     * @param  string  $description  What it is, one line without the spaces at its ends; empty for none.
     * @param  string  $url  The web address, read already as it is kept.
     */
    public function __construct(
        public string $title,
        public string $description,
        public string $url,
    ) {}
}
