<?php

declare(strict_types=1);

namespace App\Http\Resources\DirectorySyncs;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Resources\PeopleSets\PeopleSetRecord;

/**
 * The set of people a directory sync follows (docs/design.md SLK-4, MSG-3): the set and the record it
 * names.
 */
final readonly class DirectorySyncPeopleSet
{
    /**
     * @param  PeopleSetKey  $set  The set.
     * @param  ?PeopleSetRecord  $record  The plan, role, certification or session it names; null for a set that names none, or one no longer on record.
     */
    public function __construct(
        public PeopleSetKey $set,
        public ?PeopleSetRecord $record,
    ) {}
}
