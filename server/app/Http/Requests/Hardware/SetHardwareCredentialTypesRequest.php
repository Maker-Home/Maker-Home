<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Enums\Access\AccessCredentialType;
use App\Http\Requests\ApiRequest;
use App\Models\Hardware\Hardware;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Hardware\HardwareFields;
use Illuminate\Validation\Validator;

/**
 * The input of setting the types of credential a piece of hardware reads (docs/design.md ACC-24): the
 * whole list, which replaces what it read, each type one its hardware's type may read (HW-2).
 */
#[Describes('The types of credential it reads, one or more, each once, sent whole: what its maker says it reads, each one its type may read (x-catalogues.hardwareTypes, credentialTypes). A credential of another type shown to it is answered as one that belongs to nobody, so a reader that has no card reader never reads an access card\'s number.', field: 'credentialTypes', checkedBeyondRules: true)]
#[Example(['credentialTypes' => ['badge', 'sessionPass', 'accessCard']])]
final class SetHardwareCredentialTypesRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return HardwareFields::credentialTypesRules('required');
    }

    /**
     * The check that each type sent is one the type of the piece the path named may read (ACC-24, HW-2).
     *
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(): array
    {
        return [
            HardwareFields::CREDENTIAL_TYPES => function (Validator $validator): void {
                $hardware = $this->route('hardwareId');
                $fault = $hardware instanceof Hardware ? HardwareFields::credentialTypesFault($this->input(HardwareFields::CREDENTIAL_TYPES), $hardware->typeOf()) : null;
                if ($fault !== null) {
                    $validator->errors()->add(HardwareFields::CREDENTIAL_TYPES, $fault);
                }
            },
        ];
    }

    /**
     * The types, as sent.
     *
     * @return list<AccessCredentialType>
     */
    public function credentialTypes(): array
    {
        $types = $this->validated(HardwareFields::CREDENTIAL_TYPES);

        return HardwareFields::credentialTypes(is_array($types) ? $types : null) ?? [];
    }
}
