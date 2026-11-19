<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\PeopleSets\PeopleSetRecordType;

/**
 * A set of people a computed mailing list may be (docs/design.md MSG-3): its key, the type of record it is
 * chosen with, and what it is in words.
 */
final readonly class MailingListPeopleSet
{
    /**
     * @param  PeopleSetKey  $set  The set.
     * @param  ?PeopleSetRecordType  $recordType  The type of record it is chosen with, by that record's id; null for a set chosen with none.
     * @param  string  $words  The set in words, for a person choosing it.
     */
    public function __construct(
        public PeopleSetKey $set,
        public ?PeopleSetRecordType $recordType,
        public string $words,
    ) {}
}
