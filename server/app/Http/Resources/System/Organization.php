<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

/**
 * What the organization calls itself and how it counts time and money (docs/design.md OPS-9): all of it
 * settings, which a frontend needs before anyone signs in.
 */
final readonly class Organization
{
    /**
     * @param  string  $name  What the organization calls itself.
     * @param  string  $timeZone  An IANA time zone name. Times are shown in it.
     * @param  string  $currency  The ISO 4217 code money is counted in.
     */
    public function __construct(
        public string $name,
        public string $timeZone,
        public string $currency,
    ) {}
}
