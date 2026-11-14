<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\People\DetailsChange;

/**
 * The input of changing a person's contact details and emergency contact (docs/design.md MEM-13): only
 * the fields sent are changed, a field sent as null is removed, and at least one is sent.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[NamedInput('postalAddress', 'postalAddressInput')]
#[NamedInput('emergencyContact', 'emergencyContactInput')]
#[Describes('An ISO 3166 two-letter country code.', field: 'postalAddress.country')]
final class UpdatePersonDetailsRequest extends ApiRequest
{
    use PersonFields;

    /**
     * The details, each optional.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->detailRules();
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
        );
    }
}
