<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Http\Resources\Roles\PersonSummary;

/**
 * A new person's record and the people already on record whom they look like (docs/design.md MEM-14):
 * a warning, not a refusal.
 */
final readonly class CreatedPerson
{
    /**
     * @param  Person  $person  The record made.
     * @param  list<PersonSummary>  $possibleDuplicates  People already on record whom the new person looks like (MEM-14). A warning, not a refusal.
     */
    public function __construct(
        public Person $person,
        public array $possibleDuplicates,
    ) {}
}
