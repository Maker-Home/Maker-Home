<?php

declare(strict_types=1);

namespace App\Support\PeopleSets;

use App\Enums\PeopleSets\PeopleSetKey;

/**
 * One set of people as a record names it (docs/design.md MSG-3, CNT-1): the set and, for a set that
 * names a record, that record's public id (a plan, a role, a certification, a session).
 */
final readonly class PeopleSetChoice
{
    /**
     * @param  PeopleSetKey  $key  The set.
     * @param  ?string  $recordId  The record it names; null for a set that names none.
     *
     * @throws \InvalidArgumentException When a record is named for a set that names none, or none for one that does.
     */
    public function __construct(
        public PeopleSetKey $key,
        public ?string $recordId = null,
    ) {
        if ($key->namesRecord() !== ($recordId !== null)) {
            throw new \InvalidArgumentException("The set {$key->value} is chosen ".($key->namesRecord() ? 'with' : 'without').' a record.');
        }
    }
}
