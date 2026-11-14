<?php

declare(strict_types=1);

namespace App\Support\Access;

/**
 * The two lines a reader shows for an answer (docs/design.md ACC-8): each never empty here, and at most
 * {@see AccessWords::LONGEST} characters, sized for a two-line display.
 */
final readonly class AccessLines
{
    /**
     * @param  string  $line1  The first line.
     * @param  string  $line2  The second line.
     */
    public function __construct(
        public string $line1,
        public string $line2,
    ) {}
}
