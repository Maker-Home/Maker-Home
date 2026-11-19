<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\OneLine;
use App\Support\People\EmergencyContact;
use App\Support\People\PostalAddress;

/**
 * The fields of a person's details that the input of making a person and of changing their details share
 * (docs/design.md MEM-13): the two names, the address messages go to, a phone number, a postal address and
 * an emergency contact, each detail of which may be sent as null to say there is none. A name is one line
 * of free text, never split into parts. A form request that uses it reads each with the methods here.
 */
trait PersonFields
{
    /**
     * The rules of one of the two names: one line of free text, 1 to 200 characters, not of spaces alone.
     *
     * @param  string  $presence  `required` or `sometimes`.
     * @return list<string>
     */
    protected function nameRules(string $presence): array
    {
        return [$presence, 'string', 'min:1', 'max:200', OneLine::PATTERN];
    }

    /**
     * A name, as sent; null when not sent.
     *
     * @param  string  $field  `legalName` or `displayName`.
     */
    protected function sentName(string $field): ?string
    {
        $name = $this->validated($field);

        return is_string($name) ? $name : null;
    }

    /**
     * The rules of the detail fields, each optional.
     *
     * @return array<string, list<string>>
     */
    protected function detailRules(): array
    {
        return [
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:254'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'postalAddress' => ['sometimes', 'nullable', 'array', 'min:1'],
            'postalAddress.lines' => ['required_with:postalAddress', 'list', 'min:1', 'max:3'],
            'postalAddress.lines.*' => ['string', 'max:200'],
            'postalAddress.city' => ['required_with:postalAddress', 'string', 'max:100'],
            'postalAddress.region' => ['required_with:postalAddress', 'string', 'max:100'],
            'postalAddress.postalCode' => ['required_with:postalAddress', 'string', 'max:20'],
            'postalAddress.country' => ['required_with:postalAddress', 'string', 'regex:/^[A-Z]{2}$/'],
            'emergencyContact' => ['sometimes', 'nullable', 'array', 'min:1'],
            'emergencyContact.name' => ['required_with:emergencyContact', 'string', 'min:1', 'max:200'],
            'emergencyContact.phone' => ['required_with:emergencyContact', 'string', 'min:3', 'max:40'],
            'emergencyContact.relationship' => ['sometimes', 'string', 'max:100'],
        ];
    }

    /**
     * The address messages go to, as sent; null when sent as null or not sent.
     */
    protected function sentEmail(): ?string
    {
        $email = $this->validated('email');

        return is_string($email) ? $email : null;
    }

    /**
     * The phone number, as sent; null when sent as null or not sent.
     */
    protected function sentPhone(): ?string
    {
        $phone = $this->validated('phone');

        return is_string($phone) ? $phone : null;
    }

    /**
     * The postal address, as sent; null when sent as null or not sent.
     */
    protected function sentPostalAddress(): ?PostalAddress
    {
        if ($this->validated('postalAddress') === null) {
            return null;
        }
        /** @var list<string> $lines */
        $lines = array_values((array) $this->validated('postalAddress.lines'));

        return new PostalAddress(
            $lines,
            (string) $this->validated('postalAddress.city'),
            (string) $this->validated('postalAddress.region'),
            (string) $this->validated('postalAddress.postalCode'),
            (string) $this->validated('postalAddress.country'),
        );
    }

    /**
     * The emergency contact, as sent; null when sent as null or not sent.
     */
    protected function sentEmergencyContact(): ?EmergencyContact
    {
        if ($this->validated('emergencyContact') === null) {
            return null;
        }
        $relationship = $this->validated('emergencyContact.relationship');

        return new EmergencyContact(
            (string) $this->validated('emergencyContact.name'),
            (string) $this->validated('emergencyContact.phone'),
            is_string($relationship) ? $relationship : null,
        );
    }

    /**
     * Whether a field was sent at all, null included.
     *
     * @param  string  $field  The field.
     */
    protected function sent(string $field): bool
    {
        return array_key_exists($field, $this->validated());
    }
}
