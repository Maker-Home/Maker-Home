<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Models\People\Person;
use Illuminate\Database\Eloquent\Model;

/**
 * The record a single-purpose link is for, as the part that owns it answers it (docs/design.md SEC-32,
 * API-19, R56): the record, and whom a link for it goes to, the person, or an address that belongs to no
 * person on record.
 */
final readonly class LinkSubject
{
    /**
     * @param  Model  $record  The record: a recovery case, a subscription request, an address, a donation.
     * @param  ?Person  $person  The person a link for it is sent to; null where it goes to an address alone.
     * @param  ?string  $address  The address a link for it is sent to, where that is no person's on record.
     *
     * @throws \InvalidArgumentException Unless exactly one of the person and the address is given.
     */
    public function __construct(
        public Model $record,
        public ?Person $person,
        public ?string $address = null,
    ) {
        if (($person === null) === ($address === null || $address === '')) {
            throw new \InvalidArgumentException('A link goes to a person or to an address that is no person\'s, and never to both.');
        }
    }
}
