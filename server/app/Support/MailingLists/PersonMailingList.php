<?php

declare(strict_types=1);

namespace App\Support\MailingLists;

use App\Contracts\Permissions\RecordOfPerson;
use App\Models\MailingLists\MailingList;
use App\Models\People\Person;

/**
 * A mailing list as one person has it (docs/design.md MSG-5): what a path that names a person and then a
 * list resolves the list to, so the permission function finds the caller's relationship to the person
 * whose choice of it this is, as it does for any record of a person.
 */
final readonly class PersonMailingList implements RecordOfPerson
{
    /**
     * @param  Person  $person  The person whose choice it is.
     * @param  MailingList  $list  The list.
     */
    public function __construct(
        public Person $person,
        public MailingList $list,
    ) {}

    /**
     * The row key of the person whose choice it is.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person->id;
    }
}
