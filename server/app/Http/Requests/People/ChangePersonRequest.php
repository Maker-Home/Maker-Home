<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\People\StatedAge;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\People\UpdateDetailsRequest;
use Illuminate\Validation\Rule;

/**
 * The input of changing a person's names, contact details and emergency contact (docs/design.md MEM-13),
 * the age saved where no date of birth is known (AGR-8, MEM-22), and the person's switch of their Gravatar: only the fields sent are changed, a
 * detail sent as null is removed, and at least one field is sent. A name is never removed.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[NamedInput('postalAddress', 'postalAddressInput')]
#[NamedInput('emergencyContact', 'emergencyContactInput')]
#[Describes('The name other people see.', field: 'displayName')]
#[Describes('The name as the person\'s government ID shows it. The display name changes with it while the two are the same. Changed here by the person, a guardian, or a caller who holds members.legalName.edit for the person; anyone else is refused permissionMissing. Refused while the import source is in charge of the person\'s details. Once an ID check has accepted it (legalNameLocked on the person), a name other than the one stored is refused legalNameLocked, and only an admin changes it, by setPersonLegalName.', field: 'legalName')]
#[Describes('The email address for the person\'s messages. For a person who signs in it is a separate address for messages: it takes their messages once the link sent to it is pressed, and until then they go to the address the person signs in with. Null, or the sign-in address itself in any case of letters, sends their messages to the sign-in address again and removes the separate one. It never changes the address the person signs in with. For a person with no sign-in it is the address messages go to, and null removes it. Refused while the import source is in charge of the person\'s details.', field: 'email')]
#[Describes('An ISO 3166 two-letter country code.', field: 'postalAddress.country')]
#[Describes(self::STATED_AGE_WORDS, field: 'statedAge')]
#[Describes(self::GRAVATAR_WORDS, field: 'useGravatar')]
final class ChangePersonRequest extends ApiRequest
{
    use PersonFields;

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
