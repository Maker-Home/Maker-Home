<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Enums\Access\AccessCredentialType;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Hardware\HardwareFields;

/**
 * The input of setting the types of credential a piece of hardware reads (docs/design.md ACC-24): the
 * whole list, which replaces what it read.
 */
#[Describes('The types of credential it reads, one or more, each once, sent whole: what its maker says it reads. A credential of another type shown to it is answered as one that belongs to nobody, so a reader that has no card reader never reads an access card\'s number.', field: 'credentialTypes')]
#[Example(['credentialTypes' => ['printedCode', 'badge', 'classPass', 'accessCard']])]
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
