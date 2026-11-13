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
 * carry no field that names the person.
 */
interface PersonRecordAnswer
{
    /**
     * The person whose fields these are.
     */
    public function belongsTo(): PublicId;
}
