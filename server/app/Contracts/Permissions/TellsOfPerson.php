<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\VisibilityClass;
use App\Support\PublicId;

/**
 * A record that tells something of one person (docs/design.md SEC-10, R106): an item of a queue about a
 * person tells of them the classes its queue declares. The permission function reaches such a record
 * only for a caller who may see every one of those classes on that person, and refuses any other caller
 * at the records, naming the key that shows the first class they do not see of every person, so nobody
 * learns from the answers what the record would have told.
 */
interface TellsOfPerson
{
    /**
     * The person the record tells of.
     *
     * @return ?PublicId Null where it tells of nobody.
     */
    public function toldOf(): ?PublicId;

    /**
     * What it tells of that person.
     *
     * @return list<VisibilityClass>
     */
    public function tells(): array;
}
