<?php

declare(strict_types=1);

namespace App\Http\Resources\Channels;

use App\Enums\PeopleSets\PeopleSetKey;

/**
 * The set of people an automatic channel follows (docs/design.md SLK-4, MSG-3): the set and the plan or
 * role it names.
 */
final readonly class AutomaticChannelPeopleSet
{
    /**
     * @param  PeopleSetKey  $set  The set.
     * @param  ?ChannelPeopleSetRecord  $record  The plan or role it names; null for a set that names none, or one no longer on record.
     */
    public function __construct(
        public PeopleSetKey $set,
        public ?ChannelPeopleSetRecord $record,
    ) {}
}
