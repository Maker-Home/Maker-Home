<?php

declare(strict_types=1);

namespace App\Support\MailingLists;

use App\Models\People\Person;

/**
 * One address a message to mailing lists goes to (docs/design.md MSG-3, MSG-4): the address, in lower
 * case, and the person on record it is for where a computed list gave it; null where a subscription gave
 * it, since a subscription is kept by its address alone.
 */
final readonly class ListRecipient
{
    /**
     * @param  string  $address  The email address, in lower case.
     * @param  ?Person  $person  The person a computed list gave it for; null for a subscription's.
     */
    public function __construct(
        public string $address,
        public ?Person $person,
    ) {}
}
