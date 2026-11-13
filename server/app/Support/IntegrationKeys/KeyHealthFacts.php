<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

use Carbon\CarbonImmutable;

/**
 * A key's health at one moment (docs/design.md INT-14): when it last called, and whether it has gone
 * quiet, both derived from the stamps when asked.
 */
final readonly class KeyHealthFacts
{
    /**
     * @param  ?CarbonImmutable  $lastCalledAt  When it last called; null when it never has.
     * @param  bool  $quiet  Whether it is expected to call and has not.
     */
    public function __construct(
        public ?CarbonImmutable $lastCalledAt,
        public bool $quiet,
    ) {}
}
