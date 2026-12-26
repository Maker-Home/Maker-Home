<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\People\StatedAge;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\People\UpdateDetailsRequest;
use Illuminate\Validation\Rule;

/**
 * The input of changing a person's names, contact details and emergency contact (MEM-13), the date of birth
 * (AGE-1, PRM-10), the age saved where no date of birth is known (AGR-8, MEM-22), and the person's switch of their Gravatar: only the fields sent are changed, a
 * detail sent as null is removed, and at least one field is sent. A name is never removed.
 */
#[Example(['displayName' => 'Sam Member', 'legalName' => 'Sample Q. Member', 'email' => 'member@example.org', 'phone' => '+1 813 555 0142', 'dateOfBirth' => '1988-06-14', 'statedAge' => null, 'useGravatar' => true])]
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[NamedInput('postalAddress', 'postalAddressInput')]
#[NamedInput('emergencyContact', 'emergencyContactInput')]
#[Describes('The name other people see.', field: 'displayName')]
#[Describes('The name as the person\'s government ID shows it. The display name changes with it while the two are the same. Changed here by the person, a guardian, or a caller who holds members.legalName.edit for the person; anyone else is refused permissionMissing. Refused while the import source is in charge of the person\'s details. Once an ID check has accepted it (legalNameLocked on the person), a name other than the one stored is refused legalNameLocked, and only an admin changes it, by setPersonLegalName.', field: 'legalName')]
#[Describes('The email address for the person\'s messages. For a person who signs in it is a separate address for messages: it takes their messages once the link sent to it is pressed, and until then they go to the address the person signs in with. Null, or the sign-in address itself in any case of letters, sends their messages to the sign-in address again and removes the separate one. It never changes the address the person signs in with. For a person with no sign-in it is the address messages go to, and null removes it. Refused while the import source is in charge of the person\'s details.', field: 'email')]
#[Describes('An ISO 3166 two-letter country code.', field: 'postalAddress.country')]
#[Describes(self::DATE_OF_BIRTH_WORDS, field: 'dateOfBirth', checkedBeyondRules: true)]
#[Describes(self::STATED_AGE_WORDS, field: 'statedAge')]
#[Describes(self::GRAVATAR_WORDS, field: 'useGravatar')]
#[Describes('Their phone number; null removes it.', field: 'phone')]
#[Describes('Their postal address, sent whole; null removes it.', field: 'postalAddress')]
#[Describes('Who to call for them in an emergency, sent whole; null removes it.', field: 'emergencyContact')]
#[Describes('One to three lines.', field: 'postalAddress.lines')]
#[Describes('The city or town.', field: 'postalAddress.city')]
#[Describes('The state, county or province.', field: 'postalAddress.region')]
#[Describes('The postal code.', field: 'postalAddress.postalCode')]
#[Describes('The contact\'s name.', field: 'emergencyContact.name')]
#[Describes('Their phone number.', field: 'emergencyContact.phone')]
#[Describes('What this contact is to the person, in their own words.', field: 'emergencyContact.relationship')]
final class ChangePersonRequest extends ApiRequest
{
    use PersonFields;
    use ReadsDateOfBirth;

    /** What the date of birth means on a change: in the contract. */
    public const string DATE_OF_BIRTH_WORDS = 'The day the person was born: a day no later than today; null removes it. Set before the other fields, so an age saved beside it is held to it. Another person\'s is changed only by a caller who holds members.dateOfBirth.edit for them. The person gives their own once, where none is on record, and nobody gives it for them: on their own record a removal or another day is refused ownRecord, a day outside the age band their plan added them in, or one that makes them an adult where the record holds them a child, ageBandMismatch, and one on the other side of 18 from a saved age dateOfBirthConflict. Refused while the import source is in charge of the person\'s details.';

    /** What the age saved means, on a change and on making a person alike: in the contract. */
    public const string STATED_AGE_WORDS = 'The age saved where no date of birth is known: `adult`, 18 or older, or `under18`; null removes it. It decides whether a parent or guardian signs an agreement with the person. Changed only by a caller who holds members.dateOfBirth.edit for the person, never on their own record (ownRecord), and refused while the import source is in charge of the person\'s details. Refused dateOfBirthOnRecord where a date of birth is on record, from which the age is worked out.';

    /** What the switch of the Gravatar means, on a change and on making a person alike: in the contract. */
    public const string GRAVATAR_WORDS = 'Whether the person\'s Gravatar is looked up and shown where they gave no photo. Off removes what was kept at the next lookup run, and the picture stops being given at once; on again looks it up anew.';

    /**
     * The names and the details, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'displayName' => $this->nameRules('sometimes'),
            'legalName' => $this->nameRules('sometimes'),
            ...$this->detailRules(),
            'dateOfBirth' => $this->dateOfBirthRules('sometimes'),
            'statedAge' => ['sometimes', 'nullable', 'string', Rule::enum(StatedAge::class)],
            'useGravatar' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * Whether the age saved is sent, which only a caller who may correct the record changes.
     */
    public function changesStatedAge(): bool
    {
        return $this->sent('statedAge');
    }

    /**
     * Whether the date of birth is sent, which has rules of its own.
     */
    public function changesDateOfBirth(): bool
    {
        return $this->sent('dateOfBirth');
    }

    /**
     * The day of birth sent; null removes it.
     */
    public function dateOfBirth(): ?\DateTimeImmutable
    {
        return $this->sentDateOfBirth();
    }

    /**
     * Whether the legal name is sent, which the import source may be in charge of.
     */
    public function changesLegalName(): bool
    {
        return $this->sent('legalName');
    }

    /**
     * The change asked for.
     */
    public function change(): UpdateDetailsRequest
    {
        return new UpdateDetailsRequest(
            changesEmail: $this->sent('email'),
            email: $this->sentEmail(),
            changesPhone: $this->sent('phone'),
            phone: $this->sentPhone(),
            changesPostalAddress: $this->sent('postalAddress'),
            postalAddress: $this->sentPostalAddress(),
            changesEmergencyContact: $this->sent('emergencyContact'),
            emergencyContact: $this->sentEmergencyContact(),
            displayName: $this->sentName('displayName'),
            legalName: $this->sentName('legalName'),
            changesStatedAge: $this->changesStatedAge(),
            statedAge: is_string($this->validated('statedAge')) ? StatedAge::from((string) $this->validated('statedAge')) : null,
            useGravatar: $this->sent('useGravatar') ? (bool) $this->validated('useGravatar') : null,
        );
    }
}
