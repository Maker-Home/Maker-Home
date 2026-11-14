<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\EmergencyContactInput;
use App\ApiClient\Omitted;
use App\ApiClient\PostalAddressInput;
use App\ApiClient\UpdatePersonDetailsRequest;
use Illuminate\Http\Request;

/**
 * The portal's contact details form as `updatePersonDetails` takes it (docs/design.md POR-9): the email
 * address messages go to, the phone, the postal address and the emergency contact. The inputs are named
 * as the operation names its fields (`postalAddress[city]`), so a field the API finds at fault is marked
 * on its input. A part left empty is sent as none; nothing is checked here that the API checks, so a
 * value at fault is answered in the API's words.
 */
final readonly class DetailsInput
{
    /** How many lines a postal address takes at most, as the contract allows. */
    public const int ADDRESS_LINES = 3;

    /**
     * @param  Request  $request  The form's request.
     */
    public function __construct(private Request $request) {}

    /**
     * The change the form asks for: every part, as typed.
     */
    public function change(): UpdatePersonDetailsRequest
    {
        return new UpdatePersonDetailsRequest(
            $this->textOrNone('email'),
            $this->textOrNone('phone'),
            $this->postalAddress(),
            $this->emergencyContact(),
        );
    }

    /**
     * A text field as it was typed.
     *
     * @param  string  $field  The field, in dot notation (`postalAddress.city`).
     * @return string Empty when it was not sent or is not text.
     */
    private function text(string $field): string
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
    private function textOrNone(string $field): ?string
    {
        $text = $this->text($field);

        return $text === '' ? null : $text;
    }

    /**
     * The postal address.
     *
     * @return ?PostalAddressInput Null when every part of it was left empty.
     */
    private function postalAddress(): ?PostalAddressInput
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

        return new PostalAddressInput($lines, ...$parts);
    }

    /**
     * The emergency contact.
     *
     * @return ?EmergencyContactInput Null when every part of it was left empty.
     */
    private function emergencyContact(): ?EmergencyContactInput
    {
        $name = $this->text('emergencyContact.name');
        $phone = $this->text('emergencyContact.phone');
        $relationship = $this->text('emergencyContact.relationship');
        if ($name === '' && $phone === '' && $relationship === '') {
            return null;
        }

        return new EmergencyContactInput($name, $phone, $relationship === '' ? Omitted::Field : $relationship);
    }
}
