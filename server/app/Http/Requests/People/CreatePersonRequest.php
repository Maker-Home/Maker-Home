<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\People\StatedAge;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NamedInput;
use App\Support\People\NewPerson;
use Illuminate\Validation\Rule;

/**
 * The input of starting a new person's record (MEM-1, MEM-13, ADM-2): the legal name, the display
 * name where it differs, and each of the details and the date of birth where they are known, which is
 * never after today; and, as a change of the person and the setting of their note take them, the age saved
 * where no date of birth is known, the switch of their Gravatar and an admin's note on them.
 */
#[NamedInput('postalAddress', 'postalAddressInput')]
#[NamedInput('emergencyContact', 'emergencyContactInput')]
#[Describes('An ISO 3166 two-letter country code.', field: 'postalAddress.country')]
#[Describes('The name as the person\'s government ID shows it, used on agreements, invoices and receipts. One line.', field: 'legalName')]
#[Describes('The name other people see. Left out, it is a copy of the legal name.', field: 'displayName')]
#[Describes('The day the person was born: a day no later than today.', field: 'dateOfBirth', checkedBeyondRules: true)]
#[Describes(ChangePersonRequest::STATED_AGE_WORDS.' Left out, none is saved. Refused dateOfBirthOnRecord beside a date of birth.', field: 'statedAge')]
#[Describes(ChangePersonRequest::GRAVATAR_WORDS.' Left out, it is on.', field: 'useGravatar')]
#[InputDefault('useGravatar', true)]
#[Describes(SetPersonNoteRequest::TEXT_WORDS.' Set only by a caller who holds members.personNote.edit for the person, or refused with permissionMissing. Left out or null, there is none.', field: 'note')]
#[Example(['legalName' => 'Example Person', 'email' => 'person@example.org'])]
#[Describes('The email address for the person\'s messages. Left out for none.', field: 'email')]
#[Describes('Their phone number. Left out for none.', field: 'phone')]
#[Describes('Their postal address. Left out for none.', field: 'postalAddress')]
#[Describes('Who to call for them in an emergency. Left out for none.', field: 'emergencyContact')]
#[Describes('One to three lines.', field: 'postalAddress.lines')]
#[Describes('The city or town.', field: 'postalAddress.city')]
#[Describes('The state, county or province.', field: 'postalAddress.region')]
#[Describes('The postal code.', field: 'postalAddress.postalCode')]
#[Describes('The contact\'s name.', field: 'emergencyContact.name')]
#[Describes('Their phone number.', field: 'emergencyContact.phone')]
#[Describes('What this contact is to the person, in their own words.', field: 'emergencyContact.relationship')]
final class CreatePersonRequest extends ApiRequest
{
    use PersonFields;
    use ReadsDateOfBirth;

    /**
     * The two names, the details and the date of birth.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'legalName' => $this->nameRules('required'),
            'displayName' => $this->nameRules('sometimes'),
            ...$this->detailRules(),
            'dateOfBirth' => $this->dateOfBirthRules('sometimes'),
            'statedAge' => ['sometimes', 'nullable', 'string', Rule::enum(StatedAge::class)],
            'useGravatar' => ['sometimes', 'boolean:strict'],
            'note' => ['sometimes', ...SetPersonNoteRequest::textRules()],
        ];
    }

    /**
     * What the record starts with.
     */
    public function newPerson(): NewPerson
    {
        return new NewPerson(
            (string) $this->validated('legalName'),
            $this->sentDateOfBirth(),
            $this->sentEmail(),
            $this->sentPhone(),
            $this->sentPostalAddress(),
            $this->sentEmergencyContact(),
            displayName: $this->sentName('displayName'),
            statedAge: is_string($this->validated('statedAge')) ? StatedAge::from((string) $this->validated('statedAge')) : null,
            useGravatar: (bool) $this->validated('useGravatar', InputDefault::of(self::class, 'useGravatar')),
        );
    }

    /**
     * The note on the person, as sent; null where none is sent.
     */
    public function note(): ?string
    {
        $note = $this->validated('note');

        return is_string($note) ? $note : null;
    }
}
