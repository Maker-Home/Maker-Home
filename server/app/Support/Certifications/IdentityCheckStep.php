<?php

declare(strict_types=1);

namespace App\Support\Certifications;

use Carbon\CarbonImmutable;

/**
 * A person's identity check step on the roster of a class whose course grants a certification that
 * requires one (docs/design.md CERT-15, MEM-18): whether their check is still needed before the class's
 * grant, and when their latest was made.
 */
final readonly class IdentityCheckStep
{
    /**
     * @param  bool  $needed  Whether a check must be recorded before they are granted what the class grants: none is on record, and they do not hold it already to renew.
     * @param  ?CarbonImmutable  $checkedAt  When their latest check was made; null for none.
     */
    public function __construct(
        public bool $needed,
        public ?CarbonImmutable $checkedAt,
    ) {}
}
