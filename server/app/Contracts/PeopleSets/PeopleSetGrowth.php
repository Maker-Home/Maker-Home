<?php

declare(strict_types=1);

namespace App\Contracts\PeopleSets;

use App\Enums\PeopleSets\PeopleSetKey;

/**
 * A set of people whose record says whether it only grows (docs/design.md SLK-4, SLK-12): a directory
 * sync that follows a set that only grows adds people and removes nobody. A set without this reading is
 * answered by its key alone ({@see PeopleSetKey::isGrowOnly()}). A set that reads so that loses people names
 * who left it, and only they are removed.
 */
interface PeopleSetGrowth extends PeopleSet
{
    /**
     * Whether the set of each of some records only grows, read for them all in a fixed number of statements.
     *
     * @param  list<string>  $recordIds  The public ids of the records the set names.
     * @return array<string, bool> By the record's public id, each of those asked.
     */
    public function listGrowOnlyRecords(array $recordIds): array;

    /**
     * The people who were in the set of a record and have left it now. A channel that follows the set
     * removes these alone, and leaves every other account in it as it is.
     *
     * @param  ?string  $recordId  The public id of the record the set names.
     * @return list<int> Their row keys.
     */
    public function listPeopleLeft(?string $recordId): array;
}
