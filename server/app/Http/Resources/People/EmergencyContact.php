<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\People\EmergencyContact as EmergencyContactValue;

/**
 * Who to call for a person in an emergency, as the API gives it (MEM-13).
 */
#[Example(['name' => 'Sample Contact', 'phone' => '+1 813 555 0142', 'relationship' => 'Parent'])]
final readonly class EmergencyContact
{
    /**
     * @param  string  $name  The contact's name.
     * @param  string  $phone  Their phone number.
     * @param  ?string  $relationship  What this contact is to the person, in their own words.
     */
    public function __construct(
        public string $name,
        public string $phone,
        #[MayBeLeftOut] public ?string $relationship,
    ) {}

    /**
     * The answer for a contact, or null for none.
     *
     * @param  ?EmergencyContactValue  $contact  The contact.
     */
    public static function of(?EmergencyContactValue $contact): ?self
    {
        return $contact === null ? null : new self($contact->name, $contact->phone, $contact->relationship);
    }
}
