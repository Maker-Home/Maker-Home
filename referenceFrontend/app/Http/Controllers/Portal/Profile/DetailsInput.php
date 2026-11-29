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
 * address and the emergency contact. The inputs are named as the operation names its fields
 * (`postalAddress[city]`), so a field the API finds at fault is marked on its input. A part of the contact
 * details left empty is sent as none; nothing is checked here that the API checks, so a value at fault is
 * answered in the API's words.
 *
 * The form carries under {@see DRAWN} the value of each field it offers as its page was drawn with it, and a
 * field is read only where what is sent carries that entry. The page draws none for the legal name where an
 * ID check accepted it or the old member system keeps it (MIG-25), for the email address and the phone where
 * the old member system keeps them, nor for the email address on one's own form for a person who signs in,
 * whose sign-in address and address for messages each save apart ({@see SetMessageEmail}). The entry is what
 * was sent, not what the frontend knows of the person: a post made by hand that carries one is read, and the
 * field is sent on, where the API refuses it (a locked legal name, a detail the old member system keeps). A
 * name is sent only where it was typed otherwise than drawn. Use my Gravatar is sent, ticked or clear, only on
 * one's own form, which the controller says and not the post, and only where the form drew it. A form sent
 * with nothing typed otherwise makes no call ({@see self::change()} answers null); where anything differs,
 * the change holds every part as the form holds it, as it always has.
 */
final readonly class DetailsInput
{
    /** How many lines a postal address takes at most, as the contract allows. */
    public const int ADDRESS_LINES = 3;

    /** The field under which the form carries the names its page was drawn with. */
    public const string DRAWN = 'drawn';

    /** The mark under {@see DRAWN} that the form carries the contact details it was drawn with. */
    public const string CONTACT = 'contact';

    /** The box Use my Gravatar: `1` where it is ticked; a box left clear sends nothing. */
    public const string USE_GRAVATAR = 'useGravatar';

    /**
     * @param  Request  $request  The form's request.
     * @param  bool  $own  Whether it is the person's own form, the one that offers Use my Gravatar; a
     *                     child's form never sends it, whatever is posted.
     */
    public function __construct(private Request $request, private bool $own) {}

    /**
     * The change the form asks for: each name that changed, every part of the contact details, as
     * typed, and Use my Gravatar where the form drew it; null where nothing was typed otherwise than the
     * page was drawn with.
     */
    public function change(): ?ChangePersonRequest
    {
        $displayName = $this->changedName('displayName');
        $legalName = $this->changedName('legalName');
        $email = $this->offered('email') ? $this->textOrNone('email') : Omitted::Field;
        $phone = $this->offered('phone') ? $this->textOrNone('phone') : Omitted::Field;
        $postalAddress = $this->postalAddress();
        $emergencyContact = $this->emergencyContact();
        $useGravatar = $this->useGravatar();
        if (! $this->anyChanged($displayName, $legalName, $email, $phone, $postalAddress, $emergencyContact, $useGravatar)) {
            return null;
        }

        return new ChangePersonRequest(
            displayName: $displayName,
            legalName: $legalName,
            email: $email,
            phone: $phone,
            postalAddress: $postalAddress,
            emergencyContact: $emergencyContact,
            useGravatar: $useGravatar,
        );
    }

    /**
     * Whether the form offered a field: it carries the value the page was drawn with under {@see DRAWN}.
     *
     * @param  string  $field  The field's name.
     */
    private function offered(string $field): bool
    {
        $drawn = $this->request->request->all()[self::DRAWN] ?? null;

        return is_array($drawn) && array_key_exists($field, $drawn);
    }

    /**
     * Whether any part was typed otherwise than the page was drawn with: a name that changed, or a part of
     * the contact details, or Use my Gravatar, that differs from the value the form carries under
     * {@see DRAWN}. A form that carries no drawn contact details cannot show what is unchanged, and counts as changed.
     *
     * @param  string|Omitted  $displayName  The display name, where it changed.
     * @param  string|Omitted  $legalName  The legal name, where it changed.
     * @param  string|null|Omitted  $email  The email address as sent.
     * @param  string|null|Omitted  $phone  The phone as sent.
     * @param  ?PostalAddressInput  $postalAddress  The postal address as sent.
     * @param  ?EmergencyContactInput  $emergencyContact  The emergency contact as sent.
     * @param  bool|Omitted  $useGravatar  Use my Gravatar as sent.
     */
    private function anyChanged(string|Omitted $displayName, string|Omitted $legalName, string|null|Omitted $email, string|null|Omitted $phone, ?PostalAddressInput $postalAddress, ?EmergencyContactInput $emergencyContact, bool|Omitted $useGravatar): bool
    {
        $drawn = $this->request->request->all()[self::DRAWN] ?? null;
        if (! is_array($drawn) || ! array_key_exists(self::CONTACT, $drawn)) {
            return true;
        }
        $before = self::DRAWN.'.';

        return ! $displayName instanceof Omitted
            || ! $legalName instanceof Omitted
            || (! $email instanceof Omitted && $email !== $this->textOrNone($before.'email'))
            || (! $phone instanceof Omitted && $phone !== $this->textOrNone($before.'phone'))
            || $postalAddress?->toArray() !== $this->postalAddress($before)?->toArray()
            || $emergencyContact?->toArray() !== $this->emergencyContact($before)?->toArray()
            || (! $useGravatar instanceof Omitted && $useGravatar !== (($drawn[self::USE_GRAVATAR] ?? '') === '1'));
    }

    /**
     * Use my Gravatar, ticked or clear, on one's own form where it drew the box.
     *
     * @return bool|Omitted Omitted when the form had no such box, or is a child's.
     */
    private function useGravatar(): bool|Omitted
    {
        $drawn = $this->request->request->all()[self::DRAWN] ?? null;

        return $this->own && is_array($drawn) && array_key_exists(self::USE_GRAVATAR, $drawn) ? FormInput::ticked($this->request, self::USE_GRAVATAR) : Omitted::Field;
    }

    /**
     * A name as typed, where the form offered it, sent it, and it differs from the name the page was drawn with.
     *
     * @param  string  $field  The name's field, `legalName` or `displayName`.
     * @return string|Omitted Omitted when it was not offered, not sent or is unchanged.
     */
    private function changedName(string $field): string|Omitted
    {
        $sent = $this->request->request->all();
        if (! array_key_exists($field, $sent) || ! $this->offered($field)) {
            return Omitted::Field;
        }
        $typed = $this->text($field);

        return $this->text(self::DRAWN.'.'.$field) === $typed ? Omitted::Field : $typed;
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
     * @param  string  $prefix  Where its fields are: empty for what was typed, the drawn field's name and a dot for what the page was drawn with.
     * @return ?PostalAddressInput Null when every part of it was left empty.
     */
    private function postalAddress(string $prefix = ''): ?PostalAddressInput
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
    private function emergencyContact(string $prefix = ''): ?EmergencyContactInput
    {
        $name = $this->text($prefix.'emergencyContact.name');
        $phone = $this->text($prefix.'emergencyContact.phone');
        $relationship = $this->text($prefix.'emergencyContact.relationship');
        if ($name === '' && $phone === '' && $relationship === '') {
            return null;
        }

        return new EmergencyContactInput($name, $phone, $relationship === '' ? Omitted::Field : $relationship);
    }
}
