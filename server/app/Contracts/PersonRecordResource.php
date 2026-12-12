<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\PublicId;

/**
 * An answer whose fields belong to one person (the contract's `x-personRecord`): each of its fields
 * carries a visibility class, and the answer writer leaves out the fields whose class the caller may not
 * see for that person (docs/design.md SEC-10).
 *
 * The person is named here and not by a field, because some such answers, a sign-in session for one,
 * carry no field that names the person. A record that belongs to nobody yet, as a purchase's charge before
 * its buyer is on record, names no person: the writer then leaves in only the fields whose class the
 * caller sees of every person.
 */
interface PersonRecordResource
{
    /**
     * The person whose fields these are; null for a record that belongs to nobody yet.
     */
    public function personId(): ?PublicId;
}
