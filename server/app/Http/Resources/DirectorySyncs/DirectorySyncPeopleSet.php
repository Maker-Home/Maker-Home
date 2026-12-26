<?php

declare(strict_types=1);

namespace App\Http\Resources\DirectorySyncs;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Resources\PeopleSets\PeopleSetRecord;
use App\Support\Contract\Example;

/**
 * The set of people a directory sync follows (SLK-4, MSG-3): the set and the record it
 * names.
 */
#[Example(['set' => 'goodStanding'])]
final readonly class DirectorySyncPeopleSet
{
    /**
     * @param  PeopleSetKey  $set  The set.
     * @param  ?PeopleSetRecord  $record  The plan, role, certification or session it names; null for a set that names none, or one not on record now.
     */
    public function __construct(
        public PeopleSetKey $set,
        public ?PeopleSetRecord $record,
    ) {}
}
