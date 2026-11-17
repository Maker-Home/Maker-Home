<?php

declare(strict_types=1);

namespace App\Support\Memberships;

/**
 * What the payer of a plan gives to add a person to it (docs/design.md MEM-2, D271): a first name, a last
 * name, an email address, which a child may be added without, and the age band they are added in, named by
 * the age it starts at.
 */
final readonly class PlanPersonAsk
{
    /**
     * @param  string  $firstName  The first name.
     * @param  string  $lastName  The last name.
     * @param  ?string  $email  The email address; null for a child given none.
     * @param  int  $ageBand  The age the band starts at.
     */
    public function __construct(
        public string $firstName,
        public string $lastName,
        public ?string $email,
        public int $ageBand,
    ) {}

    /**
     * The person's name as one text: the two joined.
     */
    public function name(): string
    {
        return trim($this->firstName).' '.trim($this->lastName);
    }
}
