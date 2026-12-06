<?php

declare(strict_types=1);

namespace App\Support\Hardware;

/**
 * What a piece of hardware said it shows in its last report of its health (docs/design.md HW-14, HW-15): the
 * address its browser was started on, and since when.
 */
final readonly class Showing
{
    /**
     * @param  string  $url  The address, as the piece sent it.
     * @param  \DateTimeInterface  $since  When it began to show it, as the piece said.
     */
    public function __construct(
        public string $url,
        public \DateTimeInterface $since,
    ) {}
}
