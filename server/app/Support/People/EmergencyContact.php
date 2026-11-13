<?php

declare(strict_types=1);

namespace App\Support\People;

/**
 * Who to call for a person in an emergency (docs/design.md MEM-13): a name, a phone number and, if the
 * person gave it, what the contact is to them, in their own words. A value object.
 */
final readonly class EmergencyContact
{
    /**
     * @param  string  $name  The contact's name.
     * @param  string  $phone  Their phone number, as written.
     * @param  ?string  $relationship  What they are to the person; null when not given.
     */
    public function __construct(
        public string $name,
        public string $phone,
        public ?string $relationship = null,
    ) {}
}
