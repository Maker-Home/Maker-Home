<?php

declare(strict_types=1);

namespace App\Http\Requests\Tools;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Services\Access\PlaceRequirements;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of setting what a tool requires (docs/design.md CERT-2): the certifications it lists, whole.
 */
#[Describes('The ids of the certifications a person must hold to use the tool, each once, ten at most; the list sent replaces the one before, and an empty list requires none of its own. A certification not found or deleted is refused with unknownReference.', field: 'certificationIds')]
#[Example(['certificationIds' => ['Sample0Certification00']])]
final class SetToolRequirementsRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'certificationIds' => ['present', 'list', 'max:'.PlaceRequirements::MOST],
            'certificationIds.*' => ['string', 'distinct', PlaceFields::ID_PATTERN],
        ];
    }

    /**
     * The certifications' ids, in the order sent.
     *
     * @return list<string>
     */
    public function certificationIds(): array
    {
        $ids = $this->validated('certificationIds');

        return array_values(array_map('strval', is_array($ids) ? $ids : []));
    }
}
