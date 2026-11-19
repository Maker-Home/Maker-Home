<?php

declare(strict_types=1);

namespace App\Support\Memberships;

/**
 * What the payer of a plan gives to add a person to it (docs/design.md MEM-2, MEM-13, D271): the person's
 * legal name in one line, an email address, which a child may be added without, and the age band they are
 * added in, named by the age it starts at.
 */
final readonly class PlanPersonAsk
{
    /**
     * @param  string  $legalName  The legal name, one line, its spaces at the ends removed.
     * @param  ?string  $email  The email address; null for a child given none.
     * @param  int  $ageBand  The age the band starts at.
     */
    public function __construct(
        public string $legalName,
        public ?string $email,
        public int $ageBand,
    ) {}
}
