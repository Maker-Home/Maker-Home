<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ChangePersonRequest;
use App\ApiClient\EmergencyContactInput;
use App\ApiClient\Omitted;
use App\ApiClient\PostalAddressInput;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;

/**
 * The portal's details form as `changePerson` takes it (docs/design.md POR-9, MEM-13): the legal name,
 * the display name, the email address of a person with no sign-in, as a child's is, the phone, the postal
 * address and the emergency contact. One's own form, for a person who signs in, carries no email: it is
 * changed on its own page, and a separate address for messages on its own form ({@see SetMessageEmail}). The inputs are named as the operation names its fields (`postalAddress[city]`), so a field the
 * API finds at fault is marked on its input. Each name is sent only where it was typed otherwise than the
 * page was drawn with, which the form carries under {@see DRAWN}, so an unchanged legal name is never
 * sent where the API would refuse a change of it. The email address and the phone are sent only where the
 * form carried them, so a field drawn disabled while the old member system keeps it (MIG-25) is left out
 * of the change. A part of the contact details left empty is sent as none; nothing is checked here that the API checks, so a value at fault is answered in the API's words.
 * Use my Gravatar is sent, ticked or clear, only where the form drew it, which it marks under
 * {@see DRAWN}, so a form that offers no such box changes nothing of it.
 */
final readonly class DetailsInput
{
    /** How many lines a postal address takes at most, as the contract allows. */
    public const int ADDRESS_LINES = 3;

    /** The field under which the form carries the names its page was drawn with. */
    public const string DRAWN = 'drawn';

    /** The box Use my Gravatar: `1` where it is ticked; a box left clear sends nothing. */
    public const string USE_GRAVATAR = 'useGravatar';

    /**
     * @param  Request  $request  The form's request.
     */
    public function __construct(private Request $request) {}

    /**
     * The change the form asks for: each name that changed, every part of the contact details, as
     * typed, and Use my Gravatar where the form drew it.
     */
    public function change(): ChangePersonRequest
    {
        return new ChangePersonRequest(
            displayName: $this->changedName('displayName'),
            legalName: $this->changedName('legalName'),
            email: $this->textOrNoneIfSent('email'),
            phone: $this->textOrNoneIfSent('phone'),
            postalAddress: $this->postalAddress(),
            emergencyContact: $this->emergencyContact(),
            useGravatar: $this->useGravatar(),
        );
    }

    /**
     * Use my Gravatar, ticked or clear, where the form drew the box.
     *
     * @return bool|Omitted Omitted when the form had no such box.
     */
    private function useGravatar(): bool|Omitted
    {
        $drawn = $this->request->request->all()[self::DRAWN] ?? null;

        return is_array($drawn) && array_key_exists(self::USE_GRAVATAR, $drawn) ? FormInput::ticked($this->request, self::USE_GRAVATAR) : Omitted::Field;
    }

    /**
     * A name as typed, where the form sent it and it differs from the name the page was drawn with.
     *
     * @param  string  $field  The name's field, `legalName` or `displayName`.
     * @return string|Omitted Omitted when it was not sent or is unchanged.
     */
    private function changedName(string $field): string|Omitted
    {
        $sent = $this->request->request->all();
        if (! array_key_exists($field, $sent)) {
            return Omitted::Field;
        }
        $typed = $this->text($field);
        $drawn = $sent[self::DRAWN] ?? null;
        if (is_array($drawn) && array_key_exists($field, $drawn) && $drawn[$field] === $typed) {
            return Omitted::Field;
        }

        return $typed;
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
     * A text field that may be none, where the form carried it.
     *
     * @param  string  $field  The field.
     * @return string|null|Omitted Omitted when the form had no such field, null when it was left empty.
     */
    private function textOrNoneIfSent(string $field): string|null|Omitted
    {
        return array_key_exists($field, $this->request->request->all()) ? $this->textOrNone($field) : Omitted::Field;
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
