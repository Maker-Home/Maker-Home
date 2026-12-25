<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ChangePersonRequest;
use App\ApiClient\EmergencyContactInput;
use App\ApiClient\Omitted;
use App\ApiClient\PostalAddressInput;
use App\ApiClient\SetPersonProfileFieldsRequestValues;
use App\Support\Admin\ProfileFieldInput;
use Illuminate\Http\Request;

/**
 * A person form's fields as the people operations take them (createPerson, setPersonLegalName, changePerson,
 * setPersonProfileFields). The
 * inputs are named as the operations name their fields (`postalAddress[city]`), so a field the API
 * finds at fault is marked on its input. A field left empty is sent as none; nothing is checked here
 * that the API checks, so a value at fault is answered in the API's words. A field the form did not
 * carry at all, such as an email address the import source is in charge of, is left out of the change.
 *
 * A form that changes a record carries, beside each part, the value the page was drawn with, under
 * {@see DRAWN} (`drawn[postalAddress][city]`). A part typed as it was drawn is left out of the change, so
 * a save from a page drawn before someone else's change does not put the other change back. A form that
 * carries no drawn values cannot show what is unchanged, and sends every part it carries.
 */
final readonly class PersonInput
{
    /** How many lines a postal address takes at most, as the contract allows. */
    public const int ADDRESS_LINES = 3;

    /** The field under which a form carries the values its page was drawn with. */
    public const string DRAWN = 'drawn';

    /** The group of the values of the fields the organization defines, each under its field's key. */
    public const string PROFILE_FIELDS = 'profileFields';

    /** How many characters a value of a field the organization defines takes at most, as the contract allows. */
    public const int PROFILE_FIELD_MAX_LENGTH = 1000;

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
     * Whether a field of the record's own, such as the name, was sent and typed otherwise than the page was
     * drawn with. A field the form did not send, one drawn disabled among them, is not changed; one sent
     * by a form that carries no drawn value for it is.
     *
     * @param  string  $field  The field's name.
     */
    public function changed(string $field): bool
    {
        $sent = $this->request->request->all();
        if (! array_key_exists($field, $sent)) {
            return false;
        }
        $drawn = $sent[self::DRAWN] ?? null;
        if (! is_array($drawn) || ! array_key_exists($field, $drawn)) {
            return true;
        }

        return $this->textOrNone($field) !== $this->textOrNone(self::DRAWN.'.'.$field);
    }

    /**
     * The details to change: the display name and the date of birth where typed otherwise than the page
     * was drawn with, the date left empty as none on record, and each part of the contact details the form
     * carries that was (changePerson). The legal name is not among them: an admin sets it apart
     * (setPersonLegalName).
     *
     * @return ?ChangePersonRequest Null when no part was changed.
     */
    public function detailsChange(): ?ChangePersonRequest
    {
        $displayName = $this->changed('displayName') ? $this->text('displayName') : Omitted::Field;
        $dateOfBirth = $this->changed('dateOfBirth') ? $this->textOrNone('dateOfBirth') : Omitted::Field;
        $email = $this->textOrNoneIfSent('email');
        $phone = $this->textOrNoneIfSent('phone');
        $postalAddress = $this->postalAddress();
        $emergencyContact = $this->emergencyContact();
        if ($this->drawn()) {
            $drawn = self::DRAWN.'.';
            $email = $email === $this->textOrNone($drawn.'email') ? Omitted::Field : $email;
            $phone = $phone === $this->textOrNone($drawn.'phone') ? Omitted::Field : $phone;
            $postalAddress = $postalAddress?->toArray() === $this->postalAddress($drawn)?->toArray() ? Omitted::Field : $postalAddress;
            $emergencyContact = $emergencyContact?->toArray() === $this->emergencyContact($drawn)?->toArray() ? Omitted::Field : $emergencyContact;
        }
        $change = new ChangePersonRequest(displayName: $displayName, email: $email, phone: $phone, postalAddress: $postalAddress, emergencyContact: $emergencyContact, dateOfBirth: $dateOfBirth);

        return $change->toArray() === [] ? null : $change;
    }

    /**
     * The postal address.
     *
     * @param  string  $prefix  Where its fields are: empty for what was typed, the drawn field's name and a dot for what the page was drawn with.
     * @return ?PostalAddressInput Null when every part of it was left empty.
     */
    public function postalAddress(string $prefix = ''): ?PostalAddressInput
    {
        $lines = [];
        for ($line = 0; $line < self::ADDRESS_LINES; $line++) {
            $text = $this->text($prefix.'postalAddress.lines.'.$line);
            if ($text !== '') {
                $lines[] = $text;
            }
        }
        $parts = [$this->text($prefix.'postalAddress.city'), $this->text($prefix.'postalAddress.region'), $this->text($prefix.'postalAddress.postalCode'), $this->text($prefix.'postalAddress.country')];
        if ($lines === [] && implode('', $parts) === '') {
            return null;
        }

        return new PostalAddressInput($lines, ...$parts);
    }

    /**
     * The emergency contact.
     *
     * @param  string  $prefix  Where its fields are: empty for what was typed, the drawn field's name and a dot for what the page was drawn with.
     * @return ?EmergencyContactInput Null when every part of it was left empty.
     */
    public function emergencyContact(string $prefix = ''): ?EmergencyContactInput
    {
        $name = $this->text($prefix.'emergencyContact.name');
        $phone = $this->text($prefix.'emergencyContact.phone');
        $relationship = $this->text($prefix.'emergencyContact.relationship');
        if ($name === '' && $phone === '' && $relationship === '') {
            return null;
        }

        return new EmergencyContactInput($name, $phone, $relationship === '' ? Omitted::Field : $relationship);
    }

    /**
     * The values of the fields the organization defines that were sent otherwise than the page was drawn
     * with, each by its field's key in its type's form ({@see ProfileFieldInput::fromForm()}), in the
     * form's order; one emptied is sent as none (setPersonProfileFields). The value sent and the value
     * drawn are compared once both are read so, the choices of a list whatever their order. A field the
     * form did not send, one drawn disabled among them, is left out.
     *
     * @return list<SetPersonProfileFieldsRequestValues> Empty when none changed.
     */
    public function profileFieldsChange(): array
    {
        $sent = $this->request->request->all();
        $typed = $sent[self::PROFILE_FIELDS] ?? null;
        $drawn = is_array($sent[self::DRAWN] ?? null) ? ($sent[self::DRAWN][self::PROFILE_FIELDS] ?? null) : null;
        if (! is_array($typed)) {
            return [];
        }
        $values = [];
        foreach ($typed as $key => $field) {
            if (! is_array($field)) {
                continue;
            }
            $now = ProfileFieldInput::fromForm($field);
            $before = is_array($drawn) && is_array($drawn[$key] ?? null) ? ProfileFieldInput::fromForm($drawn[$key]) : null;
            if (! is_array($drawn) || self::compared($now) !== self::compared($before)) {
                $values[] = new SetPersonProfileFieldsRequestValues((string) $key, $now);
            }
        }

        return $values;
    }

    /**
     * A value as it is compared with the one drawn: a list of choices in one order.
     *
     * @param  string|int|float|bool|list<string>|null  $value  The value, in its type's form.
     * @return string|int|float|bool|list<string>|null
     */
    private static function compared(string|int|float|bool|array|null $value): string|int|float|bool|array|null
    {
        if (is_array($value)) {
            sort($value);
        }

        return $value;
    }

    /**
     * Whether the form carried the values its page was drawn with.
     */
    private function drawn(): bool
    {
        return is_array($this->request->request->all()[self::DRAWN] ?? null);
    }
}
