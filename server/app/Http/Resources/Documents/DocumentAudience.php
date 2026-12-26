<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Resources\PeopleSets\PeopleSetRecord;
use App\Support\Contract\Example;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;

/**
 * Who a document is for, as the API gives it (CNT-1, CNT-2): a set of people and, for a set
 * that names one, the plan, role or certification it names, by its id and its name. A document for everyone
 * has no audience.
 */
#[Example(['set' => 'goodStanding'])]
final readonly class DocumentAudience
{
    /**
     * @param  PeopleSetKey  $set  The set of people the document is shown to.
     * @param  ?PeopleSetRecord  $record  The plan, role or certification the set names; null for a set that names none, or one not on record.
     */
    public function __construct(
        public PeopleSetKey $set,
        public ?PeopleSetRecord $record,
    ) {}

    /**
     * The answer for an audience; null for everyone.
     *
     * @param  ?PeopleSetChoice  $audience  The audience.
     * @param  array<string, string>  $names  The names of the records sets name, as {@see PeopleSets::recordNames()} answers them.
     */
    public static function of(?PeopleSetChoice $audience, array $names): ?self
    {
        return $audience === null ? null : new self($audience->key, PeopleSetRecord::of($audience, $names));
    }
}
