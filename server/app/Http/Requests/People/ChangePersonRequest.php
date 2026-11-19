<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\People\DetailsChange;

/**
 * The input of changing a person's names, contact details and emergency contact (docs/design.md MEM-13):
 * only the fields sent are changed, a detail sent as null is removed, and at least one field is sent. A
 * name is never removed.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[NamedInput('postalAddress', 'postalAddressInput')]
#[NamedInput('emergencyContact', 'emergencyContactInput')]
#[Describes('The name other people see.', field: 'displayName')]
#[Describes('The name as the person\'s government ID shows it. The display name changes with it while the two are the same. Changed here by the person, a guardian, or a caller who holds members.person.correct for the person; anyone else is refused permissionMissing. Refused while the import source is in charge of the person\'s details. Once an ID check has accepted it (legalNameLocked on the person), a name other than the one stored is refused legalNameLocked, and only an admin changes it, by setPersonLegalName.', field: 'legalName')]
#[Describes('An ISO 3166 two-letter country code.', field: 'postalAddress.country')]
final class ChangePersonRequest extends ApiRequest
{
    use PersonFields;

    /**
     * The names and the details, each optional.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['displayName' => $this->nameRules('sometimes'), 'legalName' => $this->nameRules('sometimes'), ...$this->detailRules()];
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
    public function change(): DetailsChange
    {
        return new DetailsChange(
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
        );
    }
}
