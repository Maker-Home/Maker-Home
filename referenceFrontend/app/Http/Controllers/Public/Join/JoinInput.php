<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\EmergencyContactInput;
use App\ApiClient\Omitted;
use App\ApiClient\PostalAddressInput;
use App\ApiClient\ReplacementForInput;
use App\ApiClient\StartMembershipPurchaseRequest;
use Illuminate\Http\Request;

/**
 * A visitor's joining form as `startMembershipPurchase` takes it (docs/design.md MEM-4, MEM-13): the
 * legal name, the email address and the date of birth, which it asks, and the display name, the phone,
 * the postal address and the emergency contact, which it takes when given. The inputs are named as the
 * operation names its fields (`postalAddress[city]`), so a field the API finds at fault is marked on its
 * input. The three asked are sent as typed, empty or not, so the API says what is missing; a part it only
 * takes is left out when left empty, and an empty display name is then the legal name. A referral code is
 * sent where one is given ({@see JoinReferral}), and left out otherwise. Nothing is checked here that the
 * API checks.
 */
final readonly class JoinInput
{
    /** How many lines a postal address takes at most, as the contract allows. */
    public const int ADDRESS_LINES = 3;

    /**
     * @param  Request  $request  The form's request.
     * @param  ?string  $referralCode  The referral code to send; null for none.
     */
    public function __construct(private Request $request, private ?string $referralCode = null) {}

    /**
     * What the form asks the API for: every part, as typed, and the earlier joining it replaces.
     *
     * @param  ?ReplacementForInput  $replacing  The earlier joining of the plan this browser keeps; null for none.
     */
    public function start(?ReplacementForInput $replacing = null): StartMembershipPurchaseRequest
    {
        $phone = $this->text('phone');
        $displayName = $this->text('displayName');

        return new StartMembershipPurchaseRequest(
            legalName: $this->text('legalName'),
            displayName: $displayName === '' ? Omitted::Field : $displayName,
            email: $this->text('email'),
            phone: $phone === '' ? Omitted::Field : $phone,
            postalAddress: $this->postalAddress() ?? Omitted::Field,
            emergencyContact: $this->emergencyContact() ?? Omitted::Field,
            dateOfBirth: $this->text('dateOfBirth'),
            replacementFor: $replacing ?? Omitted::Field,
            referralCode: $this->referralCode ?? Omitted::Field,
        );
    }

    /**
     * What a person signed in sends: nothing, but a date of birth where the form asked it and one was typed,
     * and a referral code where one was given.
     */
    public function asYourself(): StartMembershipPurchaseRequest
    {
        $dateOfBirth = $this->text('dateOfBirth');

        return new StartMembershipPurchaseRequest(dateOfBirth: $dateOfBirth === '' ? Omitted::Field : $dateOfBirth, referralCode: $this->referralCode ?? Omitted::Field);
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
