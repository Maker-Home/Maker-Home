<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\People\DuplicateReason;
use App\Models\People\Person;

/**
 * A person on record whom another looks like, and why (docs/design.md MEM-14). A warning for an admin;
 * nothing is decided by it.
 */
final readonly class PossibleDuplicate
{
    /**
     * @param  Person  $person  The person who looks alike.
     * @param  list<DuplicateReason>  $reasons  Each thing the two have in common, at least one.
     */
    public function __construct(
        public Person $person,
        public array $reasons,
    ) {}
}
