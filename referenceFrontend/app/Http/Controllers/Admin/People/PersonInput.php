<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\EmergencyContact;
use App\ApiClient\Omitted;
use App\ApiClient\PostalAddress;
use Illuminate\Http\Request;

/**
 * A person form's fields as the people operations take them (createPerson, updatePersonDetails). The
 * inputs are named as the operations name their fields (`postalAddress[city]`), so a field the API
 * finds at fault is marked on its input. A field left empty is sent as none; nothing is checked here
 * that the API checks, so a value at fault is answered in the API's words. A field the form did not
 * carry at all, such as an email address the import source is in charge of, is left out of the change.
 */
final readonly class PersonInput
{
    /** How many lines a postal address takes at most, as the contract allows. */
    public const int ADDRESS_LINES = 3;

    /**
     * @param  Request  $request  The form's request.
     */
    public function __construct(private Request $request) {}

    /**
     * A text field as it was typed.
     *
     * @param  string  $field  The field, in dot notation (`postalAddress.city`).
     * @return string Empty when it was not sent or is not text.
     */
    public function text(string $field): string
    {
        $value = $this->request->input($field);

        return is_string($value) ? $value : '';
    }

    /**
     * A text field that may be none.
     *
     * @param  string  $field  The field, in dot notation.
     * @return ?string Null when it was left empty.
     */
    public function textOrNone(string $field): ?string
    {
        $text = $this->text($field);

        return $text === '' ? null : $text;
    }

    /**
     * A text field that may be none, or that the form did not carry.
     *
     * @param  string  $field  The field's name.
     * @return string|null|Omitted Omitted when the form had no such field, null when it was left empty.
     */
    public function textOrNoneIfSent(string $field): string|null|Omitted
    {
        return array_key_exists($field, $this->request->request->all()) ? $this->textOrNone($field) : Omitted::Field;
    }

    /**
     * The postal address.
     *
     * @return ?PostalAddress Null when every part of it was left empty.
     */
    public function postalAddress(): ?PostalAddress
    {
        $lines = [];
        for ($line = 0; $line < self::ADDRESS_LINES; $line++) {
            $text = $this->text('postalAddress.lines.'.$line);
            if ($text !== '') {
                $lines[] = $text;
            }
        }
        $parts = [$this->text('postalAddress.city'), $this->text('postalAddress.region'), $this->text('postalAddress.postalCode'), $this->text('postalAddress.country')];
        if ($lines === [] && implode('', $parts) === '') {
            return null;
        }

        return new PostalAddress($lines, ...$parts);
    }

    /**
     * The emergency contact.
     *
     * @return ?EmergencyContact Null when every part of it was left empty.
     */
    public function emergencyContact(): ?EmergencyContact
    {
        $name = $this->text('emergencyContact.name');
        $phone = $this->text('emergencyContact.phone');
        $relationship = $this->text('emergencyContact.relationship');
        if ($name === '' && $phone === '' && $relationship === '') {
            return null;
        }

        return new EmergencyContact($name, $phone, $relationship === '' ? Omitted::Field : $relationship);
    }
}
