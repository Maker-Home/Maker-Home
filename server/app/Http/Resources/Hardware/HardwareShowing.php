<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Support\Hardware\Showing;

/**
 * What a piece of hardware said it shows in its last report of its health (docs/design.md HW-14, HW-15), as it
 * sent it: text the hardware chose, to be shown as text and never followed as a link.
 */
final readonly class HardwareShowing
{
    /**
     * @param  string  $url  The address its browser was started on, at most 2,048 characters: the web page or the site's hardware page its screen names, or its own page for a screen its program draws.
     * @param  \DateTimeInterface  $since  When it began to show it, as the hardware said.
     */
    public function __construct(
        public string $url,
        public \DateTimeInterface $since,
    ) {}

    /**
     * The answer for what a piece shows.
     *
     * @param  Showing  $showing  What it said.
     */
    public static function of(Showing $showing): self
    {
        return new self($showing->url, $showing->since);
    }
}
