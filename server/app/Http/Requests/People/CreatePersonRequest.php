<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\People\NewPerson;

/**
 * The input of starting a new person's record (docs/design.md MEM-1, MEM-13): the name, and each of the
 * details and the date of birth where they are known, which is never after today.
 */
#[NamedInput('postalAddress', 'postalAddressInput')]
#[NamedInput('emergencyContact', 'emergencyContactInput')]
#[Describes('An ISO 3166 two-letter country code.', field: 'postalAddress.country')]
#[Describes('The day the person was born: a day no later than today.', field: 'dateOfBirth', checkedBeyondRules: true)]
#[Example(['name' => 'Example Person', 'email' => 'person@example.org'])]
final class CreatePersonRequest extends ApiRequest
{
    use PersonFields;
    use ReadsDateOfBirth;

    /**
     * The name, the details and the date of birth.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:200'],
            ...$this->detailRules(),
            'dateOfBirth' => $this->dateOfBirthRules('sometimes'),
        ];
    }

    /**
     * What the record starts with.
     */
    public function newPerson(): NewPerson
    {
        return new NewPerson(
            (string) $this->validated('name'),
            $this->sentDateOfBirth(),
            $this->sentEmail(),
            $this->sentPhone(),
            $this->sentPostalAddress(),
            $this->sentEmergencyContact(),
        );
    }
}
