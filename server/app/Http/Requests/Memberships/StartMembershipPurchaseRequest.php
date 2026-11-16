<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\People\PersonFields;
use App\Http\Requests\People\ReadsDateOfBirth;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Joining\VisitorDetails;

/**
 * The input of starting to join online (docs/design.md MEM-4): what a visitor with no record types, as a
 * new person's record takes it. A person on record, signed in or on a screen handed over to them, sends
 * nothing and joins as themselves.
 */
#[NamedInput('postalAddress', 'postalAddressInput')]
#[NamedInput('emergencyContact', 'emergencyContactInput')]
#[Describes('The visitor\'s name, as one text. Asked of a visitor, and sent by nobody on record.', field: 'name')]
#[Describes('The visitor\'s email address, where their messages go and with which they will sign in. Asked of a visitor, and sent by nobody on record. One on file is refused, and the person signs in and joins as themselves.', field: 'email')]
#[Describes('The day the visitor was born: a day no later than today. Asked of a visitor, and sent by nobody on record. A visitor under 18 is refused.', field: 'dateOfBirth', checkedBeyondRules: true)]
#[Describes('A phone number, where the visitor gives one.', field: 'phone')]
#[Describes('An ISO 3166 two-letter country code.', field: 'postalAddress.country')]
#[Example(['name' => 'Example Person', 'email' => 'person@example.org', 'dateOfBirth' => '1990-01-01'])]
final class StartMembershipPurchaseRequest extends ApiRequest
{
    /** The fields only a visitor sends, each asked of them. */
    private const array ASKED = ['name', 'email', 'dateOfBirth'];

    /** The fields a visitor may send besides. */
    private const array MAY_SEND = ['phone', 'postalAddress', 'emergencyContact'];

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
            'name' => ['sometimes', 'string', 'min:1', 'max:200'],
            ...$this->detailRules(),
            'email' => ['sometimes', 'string', 'email', 'max:254'],
            'dateOfBirth' => $this->dateOfBirthRules('sometimes'),
        ];
    }

    /**
     * Whether any field was sent, which a person on record never sends.
     */
    public function sentAny(): bool
    {
        foreach ([...self::ASKED, ...self::MAY_SEND] as $field) {
            if ($this->sent($field)) {
                return true;
            }
        }

        return false;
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
        $name = $this->validated('name');
        if (! is_string($name) || $email === null || $dateOfBirth === null) {
            return null;
        }

        return new VisitorDetails($name, $email, $dateOfBirth, $this->sentPhone(), $this->sentPostalAddress(), $this->sentEmergencyContact());
    }
}
