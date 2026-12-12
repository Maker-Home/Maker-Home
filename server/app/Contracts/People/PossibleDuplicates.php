<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Support\People\PossibleDuplicate;

/**
 * Likely duplicates of a person (docs/design.md MEM-14): people who stand and share the same name and
 * date of birth, an email address, a phone number or a postal address. It answers candidates and
 * decides nothing; merging is an admin's choice.
 */
interface PossibleDuplicates
{
    /**
     * The people another looks like, each with every reason, by name; at most the given number.
     *
     * @param  Person  $person  The person to compare.
     * @param  int  $limit  The most candidates, 1 to 200.
     * @return list<PossibleDuplicate>
     */
    public function list(Person $person, int $limit = 50): array;
}
