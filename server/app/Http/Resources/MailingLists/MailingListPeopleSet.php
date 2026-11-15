<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Enums\PeopleSets\PeopleSetKey;

/**
 * A set of people a computed mailing list may be (docs/design.md MSG-3): its key, whether it is chosen with
 * a plan or a role, and what it is in words.
 */
final readonly class MailingListPeopleSet
{
    /**
     * @param  PeopleSetKey  $set  The set.
     * @param  bool  $namesRecord  Whether it is chosen with the id of a plan or a role.
     * @param  string  $words  The set in words, for a person choosing it.
     */
    public function __construct(
        public PeopleSetKey $set,
        public bool $namesRecord,
        public string $words,
    ) {}
}
