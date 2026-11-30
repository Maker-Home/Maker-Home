<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * One address a mailing list is sent to now (docs/design.md MSG-3): the address, and the person on record
 * it is for where the list's set gave it and the caller may see that person's name.
 */
final readonly class MailingListMember
{
    /**
     * @param  string  $address  The email address, in lower case.
     * @param  ?Reference  $person  The person a computed list gave it for; null for a subscription, which is kept by its address alone. A member whose name the caller may not see is left out of the list.
     */
    public function __construct(
        public string $address,
        #[References('person')] public ?Reference $person,
    ) {}
}
