<?php

declare(strict_types=1);

namespace App\Http\Resources\PeopleSets;

use App\Support\Contract\Example;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\PublicId;

/**
 * The record a set of people names, by its id and its name (MSG-3, SLK-4): a plan, a role or
 * a certification by its name, a session by its title.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Individual'])]
final readonly class PeopleSetRecord
{
    /**
     * @param  PublicId  $id  The record's id.
     * @param  string  $name  Its name now, or a session's title.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The record a set names, from the names its part gave ({@see PeopleSets::recordNames()}); null for a
     * set that names none, or one whose record is gone.
     *
     * @param  PeopleSetChoice  $set  The set.
     * @param  array<string, string>  $names  The names, as {@see PeopleSets::recordNames()} answers them.
     */
    public static function of(PeopleSetChoice $set, array $names): ?self
    {
        $name = $names[PeopleSets::recordKey($set)] ?? null;
        $id = $set->recordId === null ? null : PublicId::fromText($set->recordId);

        return $name === null || ! $id instanceof PublicId ? null : new self($id, $name);
    }
}
