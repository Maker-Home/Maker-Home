<?php

declare(strict_types=1);

namespace App\Support\People;

/**
 * What a new person's record starts with (docs/design.md MEM-1, MEM-13). Only the legal name is required;
 * the display name starts as a copy of it where none is given. The email here is the address messages go to; a sign-in address is given apart (MEM-20, MEM-21).
 */
final readonly class NewPerson
{
    /**
     * @param  string  $legalName  The name as the person's government ID shows it, as one text.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The day of birth; its time and zone are ignored.
     * @param  ?string  $email  The address messages go to.
     * @param  ?string  $phone  A phone number, as written.
     * @param  ?PostalAddress  $postalAddress  Where they live.
     * @param  ?EmergencyContact  $emergencyContact  Who to call in an emergency.
     * @param  bool  $emailConfirmed  Whether the address counts as confirmed, as one an import brought
     *                                does; one typed here is confirmed by a link sent to it.
     * @param  ?string  $displayName  The name other people see; null for a copy of the legal name.
     */
    public function __construct(
        public string $legalName,
        public ?\DateTimeImmutable $dateOfBirth = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?PostalAddress $postalAddress = null,
        public ?EmergencyContact $emergencyContact = null,
        public bool $emailConfirmed = false,
        public ?string $displayName = null,
    ) {}
}
