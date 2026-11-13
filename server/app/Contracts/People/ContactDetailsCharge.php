<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;

/**
 * Whether the import source is still in charge of a person's details (docs/design.md MIG-25): while it
 * is, the fields the import brings, their name, date of birth, email address and phone number, are
 * read-only here. A postal address and an emergency contact, which it never brings, are not. The imports part knows which
 * people the source still keeps and binds this; until it does, none is.
 */
interface ContactDetailsCharge
{
    /**
     * Whether the import source is in charge of the person's details.
     *
     * @param  Person  $person  The person.
     */
    public function isInChargeElsewhere(Person $person): bool;
}
