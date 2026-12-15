<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\VisibilityClass;
use App\Support\PublicId;

/**
 * A record that tells something of one person (docs/design.md SEC-10, R106): a task of a task list about a
 * person tells of them the classes its task list declares. The permission function reaches such a record
 * only for a caller who may see every one of those classes on that person, and refuses any other caller
 * at the records, naming the key that shows the first session they do not see of every person, so nobody
 * learns from the answers what the record would have told.
 */
interface PersonDisclosure
{
    /**
     * The person the record tells of.
     *
     * @return ?PublicId Null where it tells of nobody.
     */
    public function subjectId(): ?PublicId;

    /**
     * What it tells of that person.
     *
     * @return list<VisibilityClass>
     */
    public function disclosures(): array;
}
