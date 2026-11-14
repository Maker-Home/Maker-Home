<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

use Carbon\CarbonImmutable;

/**
 * A key's health at one moment (docs/design.md INT-14): when it last called, and whether it has gone
 * quiet, both derived from the stamps when asked, and what the program that last called with it said of
 * itself ({@see StatedClient}), kept with the stamp.
 */
final readonly class KeyHealthFacts
{
    /**
     * @param  ?CarbonImmutable  $lastCalledAt  When it last called; null when it never has.
     * @param  bool  $quiet  Whether it is expected to call and has not.
     * @param  ?string  $clientName  The name the last stamped call stated; null for none.
     * @param  ?string  $clientVersion  The version it stated beside the name; null for none.
     */
    public function __construct(
        public ?CarbonImmutable $lastCalledAt,
        public bool $quiet,
        public ?string $clientName = null,
        public ?string $clientVersion = null,
    ) {}
}
