<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Checkouts\StartCheckoutRequest;
use App\Http\Requests\People\PersonFields;
use App\Http\Requests\People\ReadsDateOfBirth;
use App\Http\Requests\Purchases\PurchaseSecretRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Contract\NotARecord;
use App\Support\Joining\VisitorDetails;
use App\Support\Purchases\PurchaseReplacement;

/**
 * The input of starting to join online (MEM-4): what a visitor with no record types, as a
 * new person's record takes it, and the earlier purchase of the plan this one replaces, by its id and its
 * secret. A person on record, signed in or on a screen handed over to them, sends nothing and joins as
 * themselves, but for a date of birth where their record holds none.
 */
#[NamedInput('postalAddress', 'postalAddressInput')]
#[NamedInput('emergencyContact', 'emergencyContactInput')]
#[Describes('The visitor\'s name as their government ID shows it, as one line. Asked of a visitor, and sent by nobody on record.', field: 'legalName')]
#[Describes('The name other people see, where the visitor gives one; left out, it is a copy of the legal name. Sent by nobody on record.', field: 'displayName')]
#[Describes('The visitor\'s email address, where their messages go and with which they will sign in. Asked of a visitor, and sent by nobody on record. One on file is refused, and the person signs in and joins as themselves.', field: 'email')]
#[Describes('The day the person who joins was born: a day no later than today. Asked of a visitor, and of a person on record whose record holds no date of birth, which it is then written to once paid; sent by nobody else. A person under 18 is refused.', field: 'dateOfBirth', checkedBeyondRules: true)]
#[Describes('A phone number, where the visitor gives one.', field: 'phone')]
#[Describes('An ISO 3166 two-letter country code.', field: 'postalAddress.country')]
#[NamedInput('replacementFor', 'replacementForInput')]
#[Describes('The earlier purchase this one replaces, sent by a caller not signed in who started it: its id and the secret it was made with. It is canceled before this one is opened, and stays open where this one is refused. Another plan\'s purchase is refused, and a wrong secret is answered as a purchase that does not exist. Left out, no other purchase is touched.', field: 'replacementFor')]
#[Describes('The earlier purchase\'s id.', field: 'replacementFor.purchaseId')]
#[Describes('The secret the earlier purchase was made with.', field: 'replacementFor.secret')]
#[Describes('A referral code the person was given, as typed or carried by a link, sent by anyone who joins, a person on record among them. It is kept with the purchase and never answered. It is never refused for its value, nothing says whether it belongs to anyone, and no join is blocked by it: once the join is paid, it is recorded as a referral of the member who holds it where every rule of a referral holds.', field: 'referralCode')]
#[Example(['legalName' => 'Example Person', 'email' => 'person@example.org', 'dateOfBirth' => '1990-01-01'])]
#[NotARecord('replacementFor.purchaseId', 'The earlier purchase of a caller not signed in, which the operation finds by its id and its secret together, so that a wrong secret and an id of none are answered alike.')]
#[Describes('The postal address of the person who joins, where they give one.', field: 'postalAddress')]
#[Describes('Who to call for the person who joins in an emergency, where they give one.', field: 'emergencyContact')]
#[Describes('One to three lines.', field: 'postalAddress.lines')]
#[Describes('The city or town.', field: 'postalAddress.city')]
#[Describes('The state, county or province.', field: 'postalAddress.region')]
#[Describes('The postal code.', field: 'postalAddress.postalCode')]
#[Describes('The contact\'s name.', field: 'emergencyContact.name')]
#[Describes('Their phone number.', field: 'emergencyContact.phone')]
#[Describes('What this contact is to the person, in their own words.', field: 'emergencyContact.relationship')]
final class StartMembershipPurchaseRequest extends ApiRequest
{
    /** The fields only a visitor sends, each asked of them. */
    private const array ASKED = ['legalName', 'email', 'dateOfBirth'];

    /** The longest referral code taken as typed. */
    private const int REFERRAL_CODE_MAX_LENGTH = 20;

    /** The fields a visitor may send besides. */
    private const array MAY_SEND = ['displayName', 'phone', 'postalAddress', 'emergencyContact', 'replacementFor'];

    use PersonFields;
    use ReadsDateOfBirth;

    /**
     * The visitor's details, each to be checked for presence by who calls.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'legalName' => $this->nameRules('sometimes'),
            'displayName' => $this->nameRules('sometimes'),
            ...$this->detailRules(),
            'email' => ['sometimes', 'string', 'email', 'max:254'],
            'dateOfBirth' => $this->dateOfBirthRules('sometimes'),
            'replacementFor' => ['sometimes', 'array', 'min:1'],
            'replacementFor.purchaseId' => ['required_with:replacementFor', 'string', StartCheckoutRequest::ID_PATTERN],
            'replacementFor.secret' => ['required_with:replacementFor', 'string', 'max:'.PurchaseSecretRequest::SECRET_MAX_LENGTH],
            'referralCode' => ['sometimes', 'string', 'max:'.self::REFERRAL_CODE_MAX_LENGTH],
        ];
    }

    /**
     * The fields sent that a person on record never sends: every one but the date of birth, which one
     * whose record holds none sends.
     *
     * @return list<string>
     */
    public function sentByVisitorAlone(): array
    {
        return array_values(array_filter([...self::ASKED, ...self::MAY_SEND], fn (string $field): bool => $field !== 'dateOfBirth' && $this->sent($field)));
    }

    /**
     * The date of birth sent; null where none was.
     */
    public function dateOfBirth(): ?\DateTimeImmutable
    {
        return $this->sentDateOfBirth();
    }

    /**
     * The earlier purchase this one replaces, as sent; null where none was.
     */
    public function replacementFor(): ?PurchaseReplacement
    {
        $id = $this->validated('replacementFor.purchaseId');
        $secret = $this->validated('replacementFor.secret');

        return is_string($id) && is_string($secret) ? new PurchaseReplacement($id, $secret) : null;
    }

    /**
     * The referral code sent, as typed; null where none was.
     */
    public function referralCode(): ?string
    {
        $code = $this->validated('referralCode');

        return is_string($code) ? $code : null;
    }

    /**
     * The fields asked of a visitor that were not sent, each with what to do.
     *
     * @return array<string, string>
     */
    public function missingFields(): array
    {
        $missing = [];
        foreach (self::ASKED as $field) {
            if ($this->validated($field) === null) {
                $missing[$field] = 'This is asked of a person who is not on record.';
            }
        }

        return $missing;
    }

    /**
     * What the visitor typed; null while a field asked of them is missing.
     */
    public function visitor(): ?VisitorDetails
    {
        $email = $this->sentEmail();
        $dateOfBirth = $this->sentDateOfBirth();
        $name = $this->sentName('legalName');
        if ($name === null || $email === null || $dateOfBirth === null) {
            return null;
        }

        return new VisitorDetails($name, $email, $dateOfBirth, $this->sentPhone(), $this->sentPostalAddress(), $this->sentEmergencyContact(), $this->sentName('displayName'));
    }
}
