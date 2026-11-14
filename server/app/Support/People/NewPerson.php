<?php

declare(strict_types=1);

namespace App\Support\People;

/**
 * What a new person's record starts with (docs/design.md MEM-1, MEM-13). Only the name is required. The
 * email here is the address messages go to; a sign-in address is given apart (MEM-20, MEM-21).
 */
final readonly class NewPerson
{
    /**
     * @param  string  $name  The person's name, as one text.
     * @param  ?\DateTimeImmutable  $dateOfBirth  The day of birth; its time and zone are ignored.
     * @param  ?string  $email  The address messages go to.
     * @param  ?string  $phone  A phone number, as written.
     * @param  ?PostalAddress  $postalAddress  Where they live.
     * @param  ?EmergencyContact  $emergencyContact  Who to call in an emergency.
     * @param  bool  $emailConfirmed  Whether the address counts as confirmed, as one an import brought
     *                                does; one typed here is confirmed by a link sent to it.
     */
    public function __construct(
        public string $name,
        public ?\DateTimeImmutable $dateOfBirth = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?PostalAddress $postalAddress = null,
        public ?EmergencyContact $emergencyContact = null,
        public bool $emailConfirmed = false,
    ) {}
}
