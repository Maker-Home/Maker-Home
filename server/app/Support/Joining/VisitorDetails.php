<?php

declare(strict_types=1);

namespace App\Support\Joining;

use App\Support\People\EmergencyContact;
use App\Support\People\PostalAddress;

/**
 * What a visitor with no record typed to join online (docs/design.md MEM-4, MEM-13): their legal name,
 * email and date of birth, and where given a display name, a phone, a postal address and an emergency
 * contact, as a new person's record takes them. It is kept with the purchase as working state until the payment makes the person.
 */
final readonly class VisitorDetails
{
    /**
     * @param  string  $name  The legal name, as one text.
     * @param  string  $email  The email, for messages and for signing in.
     * @param  \DateTimeImmutable  $dateOfBirth  The day of birth; its time and zone are ignored.
     * @param  ?string  $phone  A phone number, as written.
     * @param  ?PostalAddress  $postalAddress  Where they live.
     * @param  ?EmergencyContact  $emergencyContact  Who to call in an emergency.
     * @param  ?string  $displayName  The name other people see; null for a copy of the legal name.
     */
    public function __construct(
        public string $name,
        public string $email,
        public \DateTimeImmutable $dateOfBirth,
        public ?string $phone = null,
        public ?PostalAddress $postalAddress = null,
        public ?EmergencyContact $emergencyContact = null,
        public ?string $displayName = null,
    ) {}

    /**
     * The details beside the legal name and the email, as the purchase keeps them.
     *
     * @return array<string, mixed>
     */
    public function typed(): array
    {
        return [
            'dateOfBirth' => $this->dateOfBirth->format('Y-m-d'),
            'displayName' => $this->displayName,
            'phone' => $this->phone,
            'postalAddress' => $this->postalAddress === null ? null : [
                'lines' => $this->postalAddress->lines,
                'city' => $this->postalAddress->city,
                'region' => $this->postalAddress->region,
                'postalCode' => $this->postalAddress->postalCode,
                'country' => $this->postalAddress->country,
            ],
            'emergencyContact' => $this->emergencyContact === null ? null : [
                'name' => $this->emergencyContact->name,
                'phone' => $this->emergencyContact->phone,
                'relationship' => $this->emergencyContact->relationship,
            ],
        ];
    }
}
