<?php

declare(strict_types=1);

namespace App\Http\Requests\Access;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of reading who is in the building (docs/design.md HW-10, SEC-67): only the people in one area
 * at the top, if wanted, and the page.
 */
#[Describes('Only the people in this area at the top, by its id. An area inside another is refused.', field: 'areaId')]
#[Filter('areaId', reads: 'area')]
final class ListPresencesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'areaId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * The area at the top asked for, by public id; null for the whole building.
     */
    public function areaId(): ?string
    {
        $value = $this->validated('areaId');

        return is_string($value) ? $value : null;
    }
}
